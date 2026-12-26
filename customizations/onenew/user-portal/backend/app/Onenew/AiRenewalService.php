<?php
namespace App\Onenew;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\TrafficResetService;
use App\Utils\Helper;
use Carbon\Carbon;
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
    private const MIN_CUSTOM_MONTHS = 1;
    private const MAX_CUSTOM_MONTHS = 36;

    public function isConfigured(): bool
    {
        return true;
    }

    public static function receiptPath(int $renewalId): string
    {
        return storage_path('app/renewal-receipts/' . $renewalId . '.img');
    }

    public function process(
        User $user,
        ?string $dataUrl = null,
        ?string $requestedPeriod = null,
        ?int $customMonths = null,
        ?string $discountCode = null,
        ?string $channel = null,
        ?string $transactionId = null,
        ?string $note = null
    ): array {
        $plan = $user->plan;
        abort_unless($plan && $user->expired_at !== null && $plan->renew, 422, '当前套餐不支持续期');

        $hasImage = $dataUrl !== null && trim($dataUrl) !== '';
        $imageSha256 = null;
        $normalizedUrl = null;
        $rawImageBytes = null;
        $imageMime = 'image/png';
        if ($hasImage) {
            [$imageSha256, $normalizedUrl] = $this->validateImage($dataUrl);
            if (preg_match('/^data:(image\/(?:png|jpeg|webp));base64,(.+)$/', $normalizedUrl, $im)) {
                $imageMime = $im[1];
                $rawImageBytes = base64_decode($im[2], true) ?: null;
            }
            abort_if(
                DB::table('onenew_ai_renewals')->where('image_sha256', $imageSha256)->exists(),
                409,
                '该付款截图已提交过，请勿重复提交'
            );
        }

        abort_if(
            Order::where('user_id', $user->id)->where('status', Order::STATUS_PROCESSING)->exists(),
            409,
            '当前有正在处理的订单，请稍后再试'
        );

        $planPeriods = PortalData::plan($plan)['periods'];
        $req = trim((string) ($requestedPeriod ?? ''));
        if ($req === '' || $req === 'auto') {
            abort_if(empty($planPeriods), 422, '当前套餐未配置续期周期');
            $req = (string) ($planPeriods[0]['period'] ?? 'monthly');
        }
        $selected = $this->resolveExplicitPeriod($planPeriods, $req, $customMonths);
        $basePriceCents = (int) $selected['price_cents'];

        $cleanDiscountCode = $discountCode !== null ? UserDiscountService::normalizeCode($discountCode) : '';
        $discountPreview = $cleanDiscountCode !== ''
            ? app(UserDiscountService::class)->validateForUser($user, $cleanDiscountCode, $basePriceCents, false)
            : null;
        $expectedCents = $discountPreview ? (int) $discountPreview['final_cents'] : $basePriceCents;

        $normChannel = $this->normalizeChannel((string) ($channel ?? 'other'));
        $normTxId = $this->normalizeTxId($transactionId);
        $summary = mb_substr(trim((string) ($note ?? '')), 0, 250) ?: null;
        $nowBeijing = CarbonImmutable::now('Asia/Shanghai');

        $storedSha = $imageSha256 ?? hash('sha256', 'manual:' . $user->id . ':' . $nowBeijing->timestamp . ':' . bin2hex(random_bytes(8)));
        $paymentFingerprint = $normTxId !== null
            ? hash('sha256', 'tx:' . $normTxId)
            : ($imageSha256 !== null ? hash('sha256', 'img:' . $imageSha256) : $storedSha);

        $pendingResult = DB::transaction(function () use (
            $user, $plan, $selected, $basePriceCents, $expectedCents, $storedSha, $paymentFingerprint,
            $nowBeijing, $normChannel, $normTxId, $summary, $cleanDiscountCode, $imageSha256
        ) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($imageSha256 !== null) {
                abort_if(
                    DB::table('onenew_ai_renewals')->where('image_sha256', $imageSha256)->exists(),
                    409,
                    '该付款截图已提交过，请勿重复提交'
                );
            }
            if ($normTxId !== null) {
                abort_if(
                    DB::table('onenew_ai_renewals')->where('payment_fingerprint', $paymentFingerprint)->exists(),
                    409,
                    '该交易单号已提交过，请勿重复提交'
                );
            }

            $lockedDiscount = $cleanDiscountCode !== ''
                ? app(UserDiscountService::class)->validateForUser($lockedUser, $cleanDiscountCode, $basePriceCents, true)
                : null;

            $renewalId = (int) DB::table('onenew_ai_renewals')->insertGetId([
                'user_id' => $lockedUser->id,
                'plan_id' => (int) $plan->id,
                'plan_name' => (string) ($plan->name ?? ('套餐 #' . $plan->id)),
                'trade_no' => null,
                'image_sha256' => $storedSha,
                'payment_fingerprint' => $paymentFingerprint,
                'payment_time_beijing' => $nowBeijing->format('Y-m-d H:i:s'),
                'payment_time_at' => $nowBeijing->timestamp,
                'amount_cents' => $expectedCents,
                'expected_amount_cents' => $expectedCents,
                'period_price_cents' => $basePriceCents,
                'discount_id' => $lockedDiscount['id'] ?? null,
                'discount_code' => $lockedDiscount['code'] ?? null,
                'discount_amount_cents' => $lockedDiscount['discount_cents'] ?? null,
                'channel' => $normChannel,
                'transaction_id' => $normTxId,
                'period' => $selected['period'],
                'months' => $selected['months'],
                'status' => 'pending_review',
                'ai_summary' => $summary,
                'mismatch_reason' => '待管理员确认收款',
                'created_at' => time(),
            ]);

            if ($lockedDiscount) {
                DB::table(UserDiscountService::TABLE)->where('id', $lockedDiscount['id'])->update([
                    'status' => 'pending',
                    'used_renewal_id' => $renewalId,
                ]);
            }

            return [
                'renewal_id' => $renewalId,
                'user' => $lockedUser,
                'discount' => $lockedDiscount,
            ];
        }, 3);

        $renewalId = $pendingResult['renewal_id'];
        if ($rawImageBytes !== null) {
            try {
                $dir = storage_path('app/renewal-receipts');
                if (!is_dir($dir)) {
                    @mkdir($dir, 0700, true);
                }
                $target = self::receiptPath($renewalId);
                file_put_contents($target, $rawImageBytes);
                @chmod($target, 0600);
                file_put_contents($target . '.mime', $imageMime);
                @chmod($target . '.mime', 0600);
            } catch (\Throwable) {
            }
        }

        try {
            if (class_exists(\App\Onenew\TelegramOps\TelegramOpsService::class)
                && method_exists(\App\Onenew\TelegramOps\TelegramOpsService::class, 'notifyAiRenewalPendingReview')) {
                $tgSummary = $summary;
                if (!empty($pendingResult['discount'])) {
                    $d = $pendingResult['discount'];
                    $tgSummary = trim(($tgSummary ? $tgSummary . ' | ' : '') . "折扣码 {$d['code']}（{$d['label']}）");
                }
                \App\Onenew\TelegramOps\TelegramOpsService::notifyAiRenewalPendingReview(
                    $renewalId,
                    $pendingResult['user'],
                    (string) ($plan->name ?? ('套餐 #' . $plan->id)),
                    $selected['period_label'],
                    $expectedCents,
                    $expectedCents,
                    $nowBeijing->format('Y-m-d H:i:s'),
                    $normChannel,
                    $normTxId,
                    $tgSummary ?: null,
                    $normalizedUrl
                );
            }
        } catch (\Throwable) {
        }

        return [
            'status' => 'pending_review',
            'renewal_id' => $renewalId,
            'message' => '续费申请已提交，等待管理员确认。',
            'expires_at' => PortalData::iso($pendingResult['user']->expired_at),
            'recognition' => [
                'payment_time_beijing' => $nowBeijing->format('Y-m-d H:i:s'),
                'amount_cents' => $expectedCents,
                'expected_amount_cents' => $expectedCents,
                'discount_code' => $pendingResult['discount']['code'] ?? null,
                'discount_amount_cents' => $pendingResult['discount']['discount_cents'] ?? null,
                'channel' => $normChannel,
                'transaction_id' => $normTxId,
                'period' => $selected['period'],
                'period_label' => $selected['period_label'],
                'months' => $selected['months'],
                'summary' => $summary,
                'mismatch_reason' => '待管理员确认收款',
            ],
        ];
    }

    public function reviewPending(int $renewalId, bool $approve, int $adminUserId): array
    {
        return DB::transaction(function () use ($renewalId, $approve, $adminUserId) {
            $row = DB::table('onenew_ai_renewals')->where('id', $renewalId)->lockForUpdate()->first();
            if (!$row) {
                return ['ok' => false, 'msg' => '续费申请记录不存在'];
            }
            if ($row->status !== 'pending_review') {
                return ['ok' => false, 'msg' => '该申请已处理（当前状态：' . $row->status . '）', 'row' => $row];
            }

            $now = time();
            if (!$approve) {
                DB::table('onenew_ai_renewals')->where('id', $renewalId)->update([
                    'status' => 'rejected',
                    'reviewed_by' => $adminUserId,
                    'reviewed_at' => $now,
                ]);
                if (!empty($row->discount_id)) {
                    DB::table(UserDiscountService::TABLE)
                        ->where('id', (int) $row->discount_id)
                        ->where('status', 'pending')
                        ->update(['status' => 'unused', 'used_renewal_id' => null]);
                }
                return ['ok' => true, 'status' => 'rejected', 'row' => $row];
            }

            $lockedUser = User::whereKey((int) $row->user_id)->lockForUpdate()->first();
            if (!$lockedUser) {
                return ['ok' => false, 'msg' => '用户不存在'];
            }

            $snapPlanId = isset($row->plan_id) && $row->plan_id !== null ? (int) $row->plan_id : 0;
            if ($snapPlanId <= 0) {
                return ['ok' => false, 'msg' => '该历史申请缺少原套餐快照，请人工核对原交易并联系用户确认（请勿让用户重复付款；同一凭证受唯一约束保护，不可直接重提）'];
            }
            if ((int) $lockedUser->plan_id !== $snapPlanId) {
                $snapName = (string) ($row->plan_name ?: ('套餐 #' . $snapPlanId));
                $curName = (string) ($lockedUser->plan?->name ?: ('套餐 #' . ($lockedUser->plan_id ?? '无')));
                return ['ok' => false, 'msg' => "用户当前套餐已变更（申请时为「{$snapName}」，当前为「{$curName}」），请人工核对原交易并处理退款/改配（同一凭证不可直接重提，请勿重复收款）"];
            }
            $plan = Plan::find($snapPlanId);
            if (!$plan) {
                return ['ok' => false, 'msg' => '申请关联的原套餐已不存在，请人工核对原交易并联系用户处理（同一凭证不可直接重提，请勿重复收款）'];
            }
            if (!$plan->renew || $lockedUser->expired_at === null) {
                return ['ok' => false, 'msg' => '原套餐当前已不支持续期或用户为永久套餐，请人工处理'];
            }

            $openOrder = Order::where('user_id', $lockedUser->id)
                ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
                ->first(['trade_no', 'status']);
            if ($openOrder) {
                return ['ok' => false, 'msg' => '该用户存在待支付或开通中的订单（' . $openOrder->trade_no . '），请先处理后再审批'];
            }

            $months = $row->months !== null ? (int) $row->months : null;
            if ($months === null && preg_match('/^custom_(\d+)m$/', (string) $row->period, $m)) {
                $months = (int) $m[1];
            }

            $callbackNo = 'ai-manual:' . substr((string) $row->payment_fingerprint, 0, 16);
            $order = $this->applyRenewal(
                $lockedUser,
                $plan,
                (string) $row->period,
                $months,
                (int) $row->amount_cents,
                $callbackNo,
                true,
                (int) ($row->discount_amount_cents ?? 0)
            );

            DB::table('onenew_ai_renewals')->where('id', $renewalId)->update([
                'status' => 'approved',
                'trade_no' => $order->trade_no,
                'reviewed_by' => $adminUserId,
                'reviewed_at' => $now,
            ]);

            if (!empty($row->discount_id)) {
                DB::table(UserDiscountService::TABLE)
                    ->where('id', (int) $row->discount_id)
                    ->update([
                        'status' => 'used',
                        'used_at' => $now,
                        'used_trade_no' => $order->trade_no,
                        'used_renewal_id' => $renewalId,
                    ]);
            }

            $lockedUser->refresh();
            return [
                'ok' => true,
                'status' => 'approved',
                'row' => $row,
                'order' => $order->load('plan'),
                'user' => $lockedUser,
            ];
        }, 3);
    }

    private function applyRenewal(
        User $lockedUser,
        Plan $plan,
        string $period,
        ?int $customMonths,
        int $amountCents,
        string $callbackNo,
        bool $overrideAmount = false,
        int $discountCents = 0
    ): Order {
        if ($customMonths !== null) {
            return $this->applyCustomMonthsRenewal($lockedUser, $plan, $customMonths, $amountCents, $callbackNo, $discountCents);
        }

        if ($overrideAmount) {
            // External full payment already confirmed by admin: NEVER auto-deduct user balance,
            // and calculate invite commission against the exact final paid amount.
            $now = time();
            $isRenewal = ($lockedUser->expired_at === null || (int) $lockedUser->expired_at > $now)
                && (int) $lockedUser->plan_id === (int) $plan->id;
            $order = new Order([
                'user_id' => $lockedUser->id,
                'plan_id' => $plan->id,
                'period' => PlanService::getPeriodKey($period),
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => $amountCents,
                'balance_amount' => 0,
                'discount_amount' => $discountCents > 0 ? $discountCents : 0,
                'status' => Order::STATUS_PENDING,
                'type' => $isRenewal ? Order::TYPE_RENEWAL : Order::TYPE_NEW_PURCHASE,
            ]);
            $orderService = new OrderService($order);
            $orderService->setInvite($lockedUser);
            $order->save();
        } else {
            $pending = Order::where('user_id', $lockedUser->id)->where('status', Order::STATUS_PENDING)->first();
            if ($pending) {
                abort_unless(
                    (int) $pending->plan_id === (int) $plan->id
                        && $pending->period === $period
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
                    $order = OrderService::createFromRequest($lockedUser, $orderPlan, $period);
                } finally {
                    if ($hasTg) {
                        \App\Onenew\TelegramOps\TelegramOpsService::$suppressOrderCreated = false;
                    }
                }
            }
        }

        abort_unless((new OrderService($order))->paid($callbackNo), 500, '续期处理失败，请重试');
        $order->refresh();
        abort_unless((int) $order->status === Order::STATUS_COMPLETED, 500, '续期未生效，请重试');
        return $order;
    }

    private function applyCustomMonthsRenewal(
        User $lockedUser,
        Plan $plan,
        int $months,
        int $amountCents,
        string $callbackNo,
        int $discountCents = 0
    ): Order {
        $now = time();
        $isRenewal = ($lockedUser->expired_at === null || (int) $lockedUser->expired_at > $now)
            && (int) $lockedUser->plan_id === (int) $plan->id;

        $order = new Order();
        $order->user_id = $lockedUser->id;
        $order->plan_id = $plan->id;
        $order->period = "custom_{$months}m";
        $order->trade_no = Helper::generateOrderNo();
        $order->total_amount = $amountCents;
        if ($discountCents > 0) {
            $order->discount_amount = $discountCents;
        }
        $order->type = $isRenewal ? Order::TYPE_RENEWAL : Order::TYPE_NEW_PURCHASE;
        $order->status = Order::STATUS_COMPLETED;
        $order->callback_no = $callbackNo;
        $order->paid_at = $now;
        $order->save();

        $lockedUser->transfer_enable = $plan->transfer_enable * 1073741824;
        if ($lockedUser->expired_at === null || !$isRenewal) {
            app(TrafficResetService::class)->performReset($lockedUser, TrafficResetLog::SOURCE_ORDER);
        }
        $lockedUser->plan_id = $plan->id;
        $lockedUser->group_id = $plan->group_id;
        $baseTs = ($lockedUser->expired_at !== null && (int) $lockedUser->expired_at > $now)
            ? (int) $lockedUser->expired_at
            : $now;
        $lockedUser->expired_at = Carbon::createFromTimestamp($baseTs)->addMonths($months)->timestamp;
        $lockedUser->speed_limit = $plan->speed_limit;
        $lockedUser->device_limit = $plan->device_limit;
        $lockedUser->save();

        return $order;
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

    public function resolveExplicitPeriod(array $periods, string $requestedPeriod, ?int $customMonths): array
    {
        $requested = trim($requestedPeriod);
        $monthly = null;
        foreach ($periods as $p) {
            if (($p['period'] ?? '') === 'monthly' && (int) ($p['price_cents'] ?? 0) > 0) {
                $monthly = $p;
                break;
            }
        }

        if ($requested === 'custom_months' || $customMonths !== null) {
            abort_unless($monthly !== null, 422, '当前套餐未配置月付价格，暂不支持自定义月数');
            $months = (int) ($customMonths ?? 0);
            abort_unless(
                $months >= self::MIN_CUSTOM_MONTHS && $months <= self::MAX_CUSTOM_MONTHS,
                422,
                '自定义续费月数需在 ' . self::MIN_CUSTOM_MONTHS . ' 到 ' . self::MAX_CUSTOM_MONTHS . ' 个月之间'
            );
            return [
                'period' => "custom_{$months}m",
                'period_label' => "自定义 {$months} 个月",
                'price_cents' => (int) $monthly['price_cents'] * $months,
                'months' => $months,
            ];
        }

        foreach ($periods as $p) {
            if ($p['period'] === $requested && (int) ($p['price_cents'] ?? 0) > 0) {
                return $p + ['months' => null];
            }
        }
        abort(422, '所选续期周期不可用');
    }

    private function resolveTargetPeriod(array $periods, int $amountCents, ?string $requestedPeriod, ?int $customMonths): array
    {
        $requested = trim((string) ($requestedPeriod ?? ''));
        if ($requested === 'custom_months' || $customMonths !== null || ($requested !== '' && $requested !== 'auto')) {
            return $this->resolveExplicitPeriod($periods, $requested, $customMonths);
        }

        $monthly = null;
        foreach ($periods as $p) {
            if (($p['period'] ?? '') === 'monthly' && (int) ($p['price_cents'] ?? 0) > 0) {
                $monthly = $p;
                break;
            }
        }

        $matches = array_values(array_filter(
            $periods,
            fn(array $p) => (int) $p['price_cents'] > 0 && (int) $p['price_cents'] === $amountCents
        ));

        if (count($matches) === 1) {
            return $matches[0] + ['months' => null];
        }
        abort_if(count($matches) > 1, 422, '当前套餐存在多个相同价格的周期，请先选择续期周期后再上传截图');

        if ($monthly !== null) {
            $unit = (int) $monthly['price_cents'];
            if ($unit > 0 && $amountCents % $unit === 0) {
                $months = intdiv($amountCents, $unit);
                if ($months >= self::MIN_CUSTOM_MONTHS && $months <= self::MAX_CUSTOM_MONTHS) {
                    return [
                        'period' => "custom_{$months}m",
                        'period_label' => "自定义 {$months} 个月",
                        'price_cents' => $amountCents,
                        'months' => $months,
                    ];
                }
            }
        }

        abort(422, '识别到的金额（¥' . number_format($amountCents / 100, 2, '.', '') . '）与当前套餐续期价格不匹配；如需按特定周期或自定义月数转管理员人工确认，请先选择续期周期或「自定义月数」后再提交');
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
