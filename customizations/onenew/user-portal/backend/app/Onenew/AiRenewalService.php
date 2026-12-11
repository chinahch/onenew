<?php
namespace App\Onenew;

use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class AiRenewalService
{
    private const MAX_IMAGE_BYTES = 5242880;
    private const WINDOW_SECONDS = 1800;
    private const FUTURE_SKEW_SECONDS = 120;

    public function isConfigured(): bool
    {
        $cfg = DB::table('onenew_ai_config')->first();
        return $cfg && (int) ($cfg->enabled ?? 0) === 1 && !empty($cfg->endpoint) && !empty($cfg->model) && !empty($cfg->encrypted_key);
    }

    public function process(User $user, string $dataUrl, ?string $requestedPeriod = null): array
    {
        [$imageSha256, $normalizedUrl] = $this->validateImage($dataUrl);
        $plan = $user->plan;
        abort_unless($plan && $user->expired_at !== null && $plan->renew, 422, '当前套餐不支持续期');

        abort_if(
            DB::table('onenew_ai_renewals')->where('image_sha256', $imageSha256)->exists(),
            409,
            '该付款截图已使用过，请勿重复提交'
        );

        abort_if(
            Order::where('user_id', $user->id)->where('status', Order::STATUS_PROCESSING)->exists(),
            409,
            '当前有正在处理的订单，请稍后再试'
        );

        $extracted = $this->extractReceipt($normalizedUrl);
        abort_unless(($extracted['is_payment_screenshot'] ?? false) === true, 422, '未识别到有效的付款截图，请上传微信或支付宝付款成功页面截图');
        abort_unless(($extracted['paid'] ?? false) === true, 422, '截图显示未完成付款或状态异常，请确认付款成功后重试');
        abort_if(($extracted['is_red_packet_or_income'] ?? false) === true, 422, '检测到这是收款或红包入账截图，请上传向外付款成功的凭证截图');
        abort_if(($extracted['amount_sign'] ?? 'none') === 'plus', 422, '截图金额为收入（+），请上传付款支出（-）或支付成功详情页截图');
        abort_unless(($extracted['direction'] ?? 'unknown') === 'outgoing', 422, '未能确认该截图为付款支出凭证（收款、红包或非付款详情页不支持），请上传付款成功详情页截图');

        $rawTime = trim((string) ($extracted['payment_time_beijing'] ?? ''));
        $paymentTime = $this->parseBeijingTime($rawTime);
        abort_unless($paymentTime !== null, 422, '未能识别截图中的北京时间，请确保截图中包含清晰的付款时间');

        $nowBeijing = CarbonImmutable::now('Asia/Shanghai');
        $age = $nowBeijing->timestamp - $paymentTime->timestamp;
        abort_if($age < -self::FUTURE_SKEW_SECONDS, 422, '识别到的付款时间（' . $paymentTime->format('Y-m-d H:i:s') . '）晚于当前北京时间，请核对后重试');
        abort_if($age > self::WINDOW_SECONDS, 422, '该笔付款时间（北京时间 ' . $paymentTime->format('Y-m-d H:i:s') . '）已超过 30 分钟有效期，请联系管理员处理');

        $amountYuan = $extracted['amount_yuan'] ?? null;
        abort_unless(is_numeric($amountYuan) && (float) $amountYuan > 0, 422, '未能识别有效的付款金额');
        $amountCents = (int) round((float) $amountYuan * 100);
        abort_unless($amountCents > 0, 422, '付款金额无效');

        $selected = $this->matchPeriod(PortalData::plan($plan)['periods'], $amountCents, $requestedPeriod);
        $channel = $this->normalizeChannel((string) ($extracted['channel'] ?? 'other'));
        $transactionId = $this->normalizeTxId($extracted['transaction_id'] ?? null);
        $paymentFingerprint = $transactionId !== null
            ? hash('sha256', 'tx:' . $transactionId)
            : hash('sha256', 'slot:' . $paymentTime->format('Y-m-d H:i') . '|' . $amountCents . '|' . $channel);

        $summary = mb_substr(trim((string) ($extracted['summary'] ?? '')), 0, 250) ?: null;

        return DB::transaction(function () use ($user, $plan, $selected, $amountCents, $imageSha256, $paymentFingerprint, $paymentTime, $channel, $transactionId, $summary) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            abort_if(
                DB::table('onenew_ai_renewals')->where('image_sha256', $imageSha256)->exists(),
                409,
                '该付款截图已使用过，请勿重复提交'
            );
            abort_if(
                DB::table('onenew_ai_renewals')->where('payment_fingerprint', $paymentFingerprint)->exists(),
                409,
                '该笔付款记录已用于续期，请勿重复提交'
            );

            $pending = Order::where('user_id', $lockedUser->id)->where('status', Order::STATUS_PENDING)->first();
            if ($pending) {
                abort_unless(
                    (int) $pending->plan_id === (int) $plan->id
                        && $pending->period === $selected['period']
                        && (int) $pending->total_amount === $amountCents,
                    409,
                    '已有待支付或金额不一致的订单，请先在套餐续期页面取消后再试'
                );
                $order = $pending;
            } else {
                $hasTg = class_exists(\App\Onenew\TelegramOps\TelegramOpsService::class);
                if ($hasTg) {
                    \App\Onenew\TelegramOps\TelegramOpsService::$suppressOrderCreated = true;
                }
                try {
                    $orderPlan = clone $plan;
                    $orderPlan->show = true;
                    $order = OrderService::createFromRequest($lockedUser, $orderPlan, $selected['period']);
                } finally {
                    if ($hasTg) {
                        \App\Onenew\TelegramOps\TelegramOpsService::$suppressOrderCreated = false;
                    }
                }
            }

            $callbackNo = 'ai-screenshot:' . substr($paymentFingerprint, 0, 16);
            abort_unless((new OrderService($order))->paid($callbackNo), 500, '续期处理失败，请重试');
            $order->refresh();
            abort_unless((int) $order->status === Order::STATUS_COMPLETED, 500, '续期未生效，请重试');

            DB::table('onenew_ai_renewals')->insert([
                'user_id' => $lockedUser->id,
                'trade_no' => $order->trade_no,
                'image_sha256' => $imageSha256,
                'payment_fingerprint' => $paymentFingerprint,
                'payment_time_beijing' => $paymentTime->format('Y-m-d H:i:s'),
                'payment_time_at' => $paymentTime->timestamp,
                'amount_cents' => $amountCents,
                'channel' => $channel,
                'transaction_id' => $transactionId,
                'period' => $selected['period'],
                'status' => 'approved',
                'ai_summary' => $summary,
                'created_at' => time(),
            ]);

            $lockedUser->refresh();
            $loadedOrder = $order->load('plan');

            try {
                if (class_exists(\App\Onenew\TelegramOps\TelegramOpsService::class)) {
                    \App\Onenew\TelegramOps\TelegramOpsService::notifyAiRenewalSucceeded(
                        $lockedUser,
                        $loadedOrder,
                        $paymentTime->format('Y-m-d H:i:s'),
                        $channel,
                        $transactionId
                    );
                }
            } catch (\Throwable) {
            }

            return [
                'order' => PortalData::order($loadedOrder),
                'expires_at' => PortalData::iso($lockedUser->expired_at),
                'recognition' => [
                    'payment_time_beijing' => $paymentTime->format('Y-m-d H:i:s'),
                    'amount_cents' => $amountCents,
                    'channel' => $channel,
                    'transaction_id' => $transactionId,
                    'period' => $selected['period'],
                    'period_label' => $selected['period_label'],
                    'summary' => $summary,
                ],
            ];
        }, 3);
    }

    private function validateImage(string $dataUrl): array
    {
        if (!preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,([A-Za-z0-9+\/=\r\n]+)$/i', trim($dataUrl), $matches)) {
            abort(422, '请上传 PNG、JPG 或 WEBP 格式的图片');
        }
        $mime = strtolower($matches[1]) === 'jpg' ? 'jpeg' : strtolower($matches[1]);
        $raw = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
        abort_unless($raw !== false && $raw !== '' && strlen($raw) <= self::MAX_IMAGE_BYTES, 422, '图片大小不能超过 5 MB');
        return [hash('sha256', $raw), 'data:image/' . $mime . ';base64,' . base64_encode($raw)];
    }

    private function extractReceipt(string $dataUrl): array
    {
        $cfg = DB::table('onenew_ai_config')->first();
        abort_unless($cfg && (int) ($cfg->enabled ?? 0) === 1 && !empty($cfg->endpoint) && !empty($cfg->model) && !empty($cfg->encrypted_key), 503, 'AI 自助续费暂未启用，请联系管理员');

        try {
            $apiKey = Crypt::decryptString($cfg->encrypted_key);
        } catch (\Throwable $e) {
            abort(503, 'AI 凭据配置异常，请联系管理员');
        }

        $nowBeijing = CarbonImmutable::now('Asia/Shanghai')->format('Y-m-d H:i:s');
        $systemPrompt = implode("\n", [
            '你是一个严格、只负责识别付款截图的财务核验助手。你没有任何其他权限。',
            '当前北京时间（UTC+8）是：' . $nowBeijing . '。',
            '请仔细查看用户上传的图片，只返回一个合法 JSON 对象，不要输出任何额外文字或解释。',
            'JSON 字段要求：',
            '- is_payment_screenshot: boolean，是否为微信/支付宝付款或转账凭证详情页截图（包括微信“转账-等待对方确认收钱/对方已收钱”的支出详情页）',
            '- direction: string，取值 "outgoing" | "incoming" | "unknown"。只有明确显示“我方付款支出/转账给他人/扫码付款成功/支付成功”（如金额带负号 -、有“付款时间”“转账时间”“支付成功”“付款方式”“收款方/商户全称”）才返回 "outgoing"；凡是收款、收红包、已存入零钱、金额带正号 +、有“收款时间”“来自xxx”、退款入账，必须返回 "incoming"',
            '- is_red_packet_or_income: boolean，只要是红包（微信红包/支付宝红包）、收款记录、已存入零钱、或退款入账，必须返回 true',
            '- amount_sign: string，取值 "minus" | "plus" | "none"，金额前是否有减号(-)、加号(+)或无符号',
            '- paid: boolean，是否明确显示支付成功/已付款/已转账（含微信转账“等待对方确认收钱”“对方已收钱”且金额为支出；待支付、已取消、失败、退款均返回 false）',
            '- payment_time_beijing: string|null，截图中的付款时间，统一转换为北京时间（UTC+8）格式 "YYYY-MM-DD HH:MM:SS"（若截图只有到分钟则补 ":00"，若缺少日期或年份则结合当前北京时间补全，无法确定则返回 null）',
            '- amount_yuan: number|null，实际付款金额（人民币元，例如 20 或 19.99），无法确定则返回 null',
            '- transaction_id: string|null，订单号/交易单号/商户单号，没有则返回 null',
            '- channel: string，取值 "wechat" | "alipay" | "bank" | "other"',
            '- summary: string，不超过40字的中文简述',
        ]);

        $tokenParam = in_array($cfg->token_parameter ?? '', ['max_tokens', 'max_completion_tokens'], true)
            ? $cfg->token_parameter
            : 'max_completion_tokens';

        try {
            $response = Http::withToken($apiKey)
                ->connectTimeout(15)
                ->timeout(60)
                ->post($cfg->endpoint, [
                    'model' => $cfg->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => [
                            ['type' => 'text', 'text' => '请识别这张付款截图中的北京时间、付款金额、状态和交易单号，并输出 JSON。'],
                            ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                        ]],
                    ],
                    $tokenParam => 800,
                    'temperature' => 0,
                ]);
        } catch (ConnectionException $e) {
            abort(504, 'AI 识别服务响应超时，请稍后重试');
        }

        abort_unless($response->successful(), 502, 'AI 识别服务暂时不可用，请稍后重试');
        $content = (string) ($response->json('choices.0.message.content') ?? '');
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
        $decoded = json_decode((string) $content, true);
        if (!is_array($decoded) && preg_match('/\{[\s\S]*\}/', (string) $content, $m)) {
            $decoded = json_decode($m[0], true);
        }
        abort_unless(is_array($decoded), 422, 'AI 未能解析付款截图，请更换更清晰的截图重试');
        return $decoded;
    }

    private function parseBeijingTime(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }
        $normalized = preg_replace('/[年月]/', '-', str_replace('日', '', $value));
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y/m/d H:i:s', 'Y/m/d H:i'] as $fmt) {
            try {
                $dt = CarbonImmutable::createFromFormat($fmt, trim((string) $normalized), 'Asia/Shanghai');
                if ($dt !== false) {
                    return $dt;
                }
            } catch (\Throwable $e) {
            }
        }
        return null;
    }

    private function matchPeriod(array $periods, int $amountCents, ?string $requestedPeriod): array
    {
        $requested = trim((string) ($requestedPeriod ?? ''));
        if ($requested !== '' && $requested !== 'auto') {
            foreach ($periods as $p) {
                if ($p['period'] === $requested) {
                    abort_unless(
                        (int) $p['price_cents'] > 0 && (int) $p['price_cents'] === $amountCents,
                        422,
                        '识别到的金额（¥' . number_format($amountCents / 100, 2, '.', '') . '）与所选周期价格（¥' . number_format(((int) $p['price_cents']) / 100, 2, '.', '') . '）不一致'
                    );
                    return $p;
                }
            }
            abort(422, '所选续期周期不可用');
        }

        $matches = array_values(array_filter(
            $periods,
            fn(array $p) => (int) $p['price_cents'] > 0 && (int) $p['price_cents'] === $amountCents
        ));

        abort_if(count($matches) === 0, 422, '识别到的金额（¥' . number_format($amountCents / 100, 2, '.', '') . '）与当前套餐续期价格不匹配');
        abort_if(count($matches) > 1, 422, '当前套餐存在多个相同价格的周期，请先选择续期周期后再上传截图');
        return $matches[0];
    }

    private function normalizeChannel(string $channel): string
    {
        $c = strtolower(trim($channel));
        return in_array($c, ['wechat', 'alipay', 'bank', 'other'], true) ? $c : 'other';
    }

    private function normalizeTxId(mixed $tx): ?string
    {
        if (!is_string($tx)) {
            return null;
        }
        $clean = preg_replace('/\s+/', '', trim($tx));
        return strlen((string) $clean) >= 6 ? mb_substr((string) $clean, 0, 128) : null;
    }
}
