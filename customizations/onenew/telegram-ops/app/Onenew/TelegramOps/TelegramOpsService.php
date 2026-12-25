<?php

namespace App\Onenew\TelegramOps;

use App\Models\Order;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Onenew\MachineConnectionStatus;
use App\Onenew\ProbeStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class TelegramOpsService
{
    public static function enabled(): bool
    {
        return (bool) admin_setting('telegram_bot_enable', 0)
            && trim((string) admin_setting('telegram_bot_token', '')) !== '';
    }

    /** @return int[] */
    public static function adminChatIds(): array
    {
        return User::query()
            ->whereNotNull('telegram_id')
            ->where('is_admin', 1)
            ->pluck('telegram_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function formatCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function apiCall(string $method, array $payload): bool
    {
        $token = trim((string) admin_setting('telegram_bot_token', ''));
        if ($token === '') {
            return false;
        }
        try {
            $resp = Http::timeout(10)
                ->acceptJson()
                ->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
            if (!$resp->successful() || !($resp->json('ok') ?? false)) {
                Log::warning('Onenew TelegramOps API failed', [
                    'method' => $method,
                    'status' => $resp->status(),
                    'body' => substr($resp->body(), 0, 300),
                ]);
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::warning('Onenew TelegramOps API exception', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    public static function sendHtml(int $chatId, string $html, ?array $replyMarkup = null): bool
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return self::apiCall('sendMessage', $payload);
    }

    public static function sendAdminHtml(string $html, ?array $replyMarkup = null): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $sent = 0;
        foreach (self::adminChatIds() as $chatId) {
            if (self::sendHtml($chatId, $html, $replyMarkup)) {
                $sent++;
            }
        }
        return $sent;
    }

    public static function energyKeyboard(string $id): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ 确认通过', 'callback_data' => 'en:a:' . $id],
                ['text' => '❌ 拒绝申请', 'callback_data' => 'en:r:' . $id],
            ]],
        ];
    }

    public static function orderKeyboard(string $tradeNo): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ 确认收款并开通', 'callback_data' => 'od:p:' . $tradeNo],
                ['text' => '❌ 取消订单', 'callback_data' => 'od:c:' . $tradeNo],
            ]],
        ];
    }

    public static function notifyEnergyCreated(object $row, User $user): void
    {
        if (!self::enabled()) {
            return;
        }
        $amount = self::formatCents((int) $row->amount_cents);
        $balance = self::formatCents((int) $user->balance);
        $email = self::escapeHtml((string) $user->email);
        $shortId = self::escapeHtml(substr((string) $row->id, 0, 8));
        $html = "⚡ <b>新的能量补充申请</b>\n"
            . "━━━━━━━━━━━━━━━━\n"
            . "👤 用户：<code>{$email}</code> (UID #{$user->id})\n"
            . "🔋 申请能量：<b>{$amount}</b>\n"
            . "💰 当前余额：<code>{$balance}</code>\n"
            . "🆔 申请单号：<code>{$shortId}</code>";
        self::sendAdminHtml($html, self::energyKeyboard((string) $row->id));
    }

    public static bool $suppressOrderCreated = false;

    public static function notifyOrderCreated(Order $order): void
    {
        if (self::$suppressOrderCreated || !self::enabled() || (int) $order->status !== Order::STATUS_PENDING) {
            return;
        }
        $user = User::find($order->user_id);
        $email = self::escapeHtml((string) ($user?->email ?? ('UID #' . $order->user_id)));
        $planName = self::escapeHtml((string) ($order->plan?->name ?? ('套餐 #' . $order->plan_id)));
        $amount = number_format(((int) $order->total_amount) / 100, 2, '.', '');
        $tradeNo = self::escapeHtml((string) $order->trade_no);
        $html = "🛒 <b>新建待支付订单</b>\n"
            . "━━━━━━━━━━━━━━━━\n"
            . "👤 用户：<code>{$email}</code>\n"
            . "📦 套餐：{$planName}\n"
            . "💵 金额：<b>¥{$amount}</b>\n"
            . "🧾 订单号：<code>{$tradeNo}</code>";
        self::sendAdminHtml($html, self::orderKeyboard((string) $order->trade_no));
    }

    public static function notifyAiRenewalSucceeded(User $user, Order $order, string $paymentTimeBeijing, string $channel, ?string $transactionId = null): void
    {
        if (!self::enabled()) {
            return;
        }
        $email = self::escapeHtml((string) $user->email);
        $planName = self::escapeHtml((string) ($order->plan?->name ?? ('套餐 #' . $order->plan_id)));
        $amount = number_format(((int) $order->total_amount) / 100, 2, '.', '');
        $channelText = match ($channel) {
            'wechat' => '微信支付',
            'alipay' => '支付宝',
            'bank' => '银行转账',
            default => '其他渠道',
        };
        $tradeNo = self::escapeHtml((string) $order->trade_no);
        $timeText = self::escapeHtml($paymentTimeBeijing);
        $periodLabel = class_exists(\App\Onenew\PortalData::class)
            ? self::escapeHtml((string) (\App\Onenew\PortalData::period((string) $order->period)['period_label'] ?? $order->period))
            : self::escapeHtml((string) $order->period);
        $expiryText = $user->expired_at
            ? date('Y-m-d H:i:s', (int) $user->expired_at)
            : '不限';
        $html = "🤖 <b>AI 自助续费成功</b>\n"
            . "━━━━━━━━━━━━━━━━\n"
            . "👤 用户：<code>{$email}</code>\n"
            . "📦 套餐：{$planName}（{$periodLabel}）\n"
            . "💵 金额：<b>¥{$amount}</b>（{$channelText}）\n"
            . "🕒 北京时间：<code>{$timeText}</code>\n"
            . ($transactionId ? "🔢 交易单号：<code>" . self::escapeHtml($transactionId) . "</code>\n" : '')
            . "🧾 订单号：<code>{$tradeNo}</code>\n"
            . "📅 最新到期：<code>{$expiryText}</code>";
        self::sendAdminHtml($html);
    }

    public static function notifyAiRenewalPendingReview(
        int $renewalId,
        User $user,
        string $planName,
        string $periodLabel,
        int $amountCents,
        int $expectedCents,
        string $paymentTimeBeijing,
        string $channel,
        ?string $transactionId = null,
        ?string $summary = null,
        ?string $photoDataUrl = null
    ): void {
        if (!self::enabled()) {
            return;
        }
        $email = self::escapeHtml((string) $user->email);
        $planEsc = self::escapeHtml($planName);
        $periodEsc = self::escapeHtml($periodLabel);
        $paid = number_format($amountCents / 100, 2, '.', '');
        $expected = number_format($expectedCents / 100, 2, '.', '');
        $channelText = match ($channel) {
            'wechat' => '微信支付',
            'alipay' => '支付宝',
            'bank' => '银行转账',
            default => '',
        };
        $channelSuffix = $channelText !== '' ? "（{$channelText}）" : '';
        $timeText = self::escapeHtml($paymentTimeBeijing);
        $amountLine = $amountCents === $expectedCents
            ? "💵 续费金额：<b>¥{$paid}</b>{$channelSuffix}\n"
            : "💵 实付金额：<b>¥{$paid}</b>{$channelSuffix}\n🏷️ 预计金额：<code>¥{$expected}</code>\n";
        $html = "🧾 <b>续费申请 · 待人工确认</b>\n"
            . "━━━━━━━━━━━━━━━━\n"
            . "👤 用户：<code>{$email}</code>\n"
            . "📦 套餐：{$planEsc}（{$periodEsc}）\n"
            . $amountLine
            . "🕒 提交时间：<code>{$timeText}</code>\n"
            . ($transactionId ? "🔢 交易单号：<code>" . self::escapeHtml($transactionId) . "</code>\n" : '')
            . ($summary ? "📝 备注：" . self::escapeHtml($summary) . "\n" : '')
            . "🆔 审核单号：<code>#{$renewalId}</code>";
        $keyboard = [
            'inline_keyboard' => [[
                ['text' => '✅ 确认收款并续期', 'callback_data' => 'ar:a:' . $renewalId],
                ['text' => '❌ 拒绝申请', 'callback_data' => 'ar:r:' . $renewalId],
            ]],
        ];
        if ($photoDataUrl !== null && preg_match('/^data:image\/(png|jpeg|webp);base64,(.+)$/', $photoDataUrl, $pm)) {
            $bytes = base64_decode($pm[2], true);
            $token = trim((string) admin_setting('telegram_bot_token', ''));
            if ($bytes !== false && $bytes !== '' && $token !== '') {
                $adminChatIds = User::where('is_admin', 1)->whereNotNull('telegram_id')->where('telegram_id', '>', 0)->pluck('telegram_id')->unique()->all();
                $ext = $pm[1] === 'jpeg' ? 'jpg' : $pm[1];
                $sentAny = false;
                foreach ($adminChatIds as $cid) {
                    try {
                        $resp = \Illuminate\Support\Facades\Http::timeout(15)
                            ->attach('photo', $bytes, "receipt-{$renewalId}.{$ext}")
                            ->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                                'chat_id' => $cid,
                                'caption' => $html,
                                'parse_mode' => 'HTML',
                                'reply_markup' => json_encode($keyboard, JSON_UNESCAPED_UNICODE),
                            ]);
                        if ($resp->successful() && ($resp->json('ok') === true)) {
                            $sentAny = true;
                        }
                    } catch (\Throwable) {
                    }
                }
                if ($sentAny) {
                    return;
                }
            }
        }
        self::sendAdminHtml($html, $keyboard);
    }

    public static function handleCallbackQuery(array $callback): bool
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $data = (string) ($callback['data'] ?? '');
        $fromId = (int) ($callback['from']['id'] ?? 0);
        $chatId = (int) ($callback['message']['chat']['id'] ?? 0);
        $messageId = (int) ($callback['message']['message_id'] ?? 0);

        if (preg_match('/^od:(p|c):([A-Za-z0-9_-]{6,55})$/', $data, $om)) {
            return self::handleOrderCallback($om[1], $om[2], $callbackId, $fromId, $chatId, $messageId);
        }

        if (preg_match('/^ar:(a|r):(\d+)$/', $data, $am)) {
            return self::handleAiRenewalCallback($am[1], (int) $am[2], $callbackId, $fromId, $chatId, $messageId);
        }

        if (!preg_match('/^en:(a|r):([0-9a-f-]{36})$/', $data, $m)) {
            return false;
        }

        $admin = $fromId > 0
            ? User::where('telegram_id', $fromId)->where('is_admin', 1)->first()
            : null;
        if (!$admin) {
            if ($callbackId !== '') {
                self::apiCall('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => '仅绑定了管理员账号的 Telegram 可执行审核',
                    'show_alert' => true,
                ]);
            }
            return true;
        }

        $decision = $m[1] === 'a' ? 'approved' : 'rejected';
        $id = $m[2];

        try {
            $result = DB::transaction(function () use ($id, $decision, $admin) {
                $q = DB::table('onenew_energy_requests')->where('id', $id);
                $row = $q->lockForUpdate()->first();
                if (!$row) {
                    return ['ok' => false, 'msg' => '申请记录不存在'];
                }
                if ($row->status !== 'pending') {
                    return ['ok' => false, 'msg' => '该申请已处理（当前状态：' . $row->status . '）', 'row' => $row];
                }
                $user = User::whereKey($row->user_id)->lockForUpdate()->first();
                if (!$user) {
                    return ['ok' => false, 'msg' => '用户不存在'];
                }
                $before = (int) $user->balance;
                $after = $before;
                if ($decision === 'approved') {
                    if ($before < 0 || $before > 2147483647 - (int) $row->amount_cents) {
                        return ['ok' => false, 'msg' => '账户能量已达上限，无法入账'];
                    }
                    $after = $before + (int) $row->amount_cents;
                    $user->balance = $after;
                    $user->saveOrFail();
                }
                $q->update([
                    'status' => $decision,
                    'reviewed_at' => time(),
                    'reviewer_id' => $admin->id,
                    'note' => 'TG 快捷审核',
                    'balance_before' => $before,
                    'balance_after' => $after,
                ]);
                return [
                    'ok' => true,
                    'decision' => $decision,
                    'row' => $row,
                    'user' => $user,
                    'before' => $before,
                    'after' => $after,
                ];
            }, 3);
        } catch (\Throwable $e) {
            Log::error('Telegram energy review failed', ['id' => $id, 'error' => $e->getMessage()]);
            $result = ['ok' => false, 'msg' => '审核异常，请到后台处理'];
        }

        if ($callbackId !== '') {
            $toast = $result['ok']
                ? ($decision === 'approved'
                    ? '已通过，余额更新为 ' . self::formatCents((int) $result['after'])
                    : '已拒绝该能量申请')
                : (string) $result['msg'];
            self::apiCall('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                'text' => $toast,
                'show_alert' => !$result['ok'],
            ]);
        }

        if ($chatId > 0 && $messageId > 0 && ($result['ok'] || isset($result['row']))) {
            $row = $result['row'];
            $targetUser = $result['user'] ?? User::find($row->user_id);
            $email = self::escapeHtml((string) ($targetUser?->email ?? ('UID #' . $row->user_id)));
            $amount = self::formatCents((int) $row->amount_cents);
            $shortId = self::escapeHtml(substr((string) $row->id, 0, 8));
            if ($result['ok']) {
                $badge = $decision === 'approved' ? '✅ 已通过' : '❌ 已拒绝';
                $balLine = $decision === 'approved'
                    ? "\n💰 余额变化：<code>" . self::formatCents((int) $result['before']) . ' → ' . self::formatCents((int) $result['after']) . '</code>'
                    : '';
                $html = "⚡ <b>能量补充申请 · {$badge}</b>\n"
                    . "━━━━━━━━━━━━━━━━\n"
                    . "👤 用户：<code>{$email}</code> (UID #{$row->user_id})\n"
                    . "🔋 申请能量：<b>{$amount}</b>{$balLine}\n"
                    . "🆔 申请单号：<code>{$shortId}</code>\n"
                    . '👮 审核人：<code>' . self::escapeHtml((string) $admin->email) . '</code>';
            } else {
                $html = "⚡ <b>能量补充申请 · 已处理</b>\n"
                    . "━━━━━━━━━━━━━━━━\n"
                    . "👤 用户：<code>{$email}</code>\n"
                    . "🔋 申请能量：<b>{$amount}</b>\n"
                    . 'ℹ️ 状态：' . self::escapeHtml((string) $result['msg']);
            }
            $edited = self::apiCall('editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $html,
                'parse_mode' => 'HTML',
            ]);
            if (!$edited) {
                self::apiCall('editMessageCaption', [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'caption' => $html,
                    'parse_mode' => 'HTML',
                ]);
            }
        }

        return true;
    }

    private static function handleAiRenewalCallback(string $op, int $renewalId, string $callbackId, int $fromId, int $chatId, int $messageId): bool
    {
        $admin = $fromId > 0
            ? User::where('telegram_id', $fromId)->where('is_admin', 1)->first()
            : null;
        if (!$admin) {
            if ($callbackId !== '') {
                self::apiCall('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => '仅绑定了管理员账号的 Telegram 可执行审核',
                    'show_alert' => true,
                ]);
            }
            return true;
        }

        $approve = $op === 'a';
        try {
            $result = app(\App\Onenew\AiRenewalService::class)->reviewPending($renewalId, $approve, (int) $admin->id);
        } catch (\Throwable $e) {
            Log::error('Telegram AI renewal review failed', ['renewal_id' => $renewalId, 'op' => $op, 'error' => $e->getMessage()]);
            $result = ['ok' => false, 'msg' => '审核处理异常，请到后台检查'];
        }

        $ok = (bool) ($result['ok'] ?? false);
        $msg = $ok
            ? ($approve ? '已确认收款并完成续期' : '已拒绝该续费申请')
            : (string) ($result['msg'] ?? '操作失败');

        if ($callbackId !== '') {
            self::apiCall('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                'text' => $msg,
                'show_alert' => !$ok,
            ]);
        }

        if ($ok && $chatId > 0 && $messageId > 0) {
            $row = $result['row'] ?? null;
            $user = $result['user'] ?? ($row ? User::find((int) $row->user_id) : null);
            $email = self::escapeHtml((string) ($user?->email ?? ('UID #' . ($row->user_id ?? 0))));
            $paid = number_format(((int) ($row->amount_cents ?? 0)) / 100, 2, '.', '');
            $expected = number_format(((int) ($row->expected_amount_cents ?? 0)) / 100, 2, '.', '');
            $periodLabel = class_exists(\App\Onenew\PortalData::class) && $row
                ? self::escapeHtml((string) (\App\Onenew\PortalData::period((string) $row->period)['period_label'] ?? $row->period))
                : self::escapeHtml((string) ($row->period ?? ''));
            $adminEmail = self::escapeHtml((string) $admin->email);
            $statusLine = $approve ? '✅ <b>已人工确认并续期</b>' : '❌ <b>已拒绝该续费申请</b>';
            $extra = '';
            if ($approve && !empty($result['order'])) {
                $tradeNo = self::escapeHtml((string) $result['order']->trade_no);
                $expiryText = $user && $user->expired_at ? date('Y-m-d H:i:s', (int) $user->expired_at) : '不限';
                $extra = "\n🧾 订单号：<code>{$tradeNo}</code>\n📅 最新到期：<code>{$expiryText}</code>";
            }
            $html = "{$statusLine}\n"
                . "━━━━━━━━━━━━━━━━\n"
                . "👤 用户：<code>{$email}</code>\n"
                . "📦 周期：{$periodLabel}\n"
                . "💵 实付 / 预计：<b>¥{$paid}</b> / <code>¥{$expected}</code>\n"
                . "🆔 审核单号：<code>#{$renewalId}</code>\n"
                . "👮 审核人：<code>{$adminEmail}</code>{$extra}";
            $edited = self::apiCall('editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $html,
                'parse_mode' => 'HTML',
            ]);
            if (!$edited) {
                self::apiCall('editMessageCaption', [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'caption' => $html,
                    'parse_mode' => 'HTML',
                ]);
            }
        }

        return true;
    }

    private static function handleOrderCallback(string $op, string $tradeNo, string $callbackId, int $fromId, int $chatId, int $messageId): bool
    {
        $admin = $fromId > 0
            ? User::where('telegram_id', $fromId)->where('is_admin', 1)->first()
            : null;
        if (!$admin) {
            if ($callbackId !== '') {
                self::apiCall('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => '仅绑定了管理员账号的 Telegram 可操作订单',
                    'show_alert' => true,
                ]);
            }
            return true;
        }

        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            if ($callbackId !== '') {
                self::apiCall('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => '订单不存在',
                    'show_alert' => true,
                ]);
            }
            return true;
        }

        $ok = false;
        $msg = '';
        if ((int) $order->status !== Order::STATUS_PENDING) {
            $msg = '该订单已不是待支付状态';
        } else {
            try {
                $svc = new \App\Services\OrderService($order);
                if ($op === 'p') {
                    $ok = (bool) $svc->paid('manual_operation');
                    $msg = $ok ? '已确认收款并开通套餐' : '订单标记已支付失败';
                } else {
                    $ok = (bool) $svc->cancel();
                    $msg = $ok ? '已取消该订单' : '订单取消失败';
                }
            } catch (\Throwable $e) {
                Log::error('Telegram order action failed', ['trade_no' => $tradeNo, 'op' => $op, 'error' => $e->getMessage()]);
                $msg = '操作异常，请到后台处理';
            }
        }

        if ($callbackId !== '') {
            self::apiCall('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                'text' => $msg,
                'show_alert' => !$ok,
            ]);
        }

        if ($chatId > 0 && $messageId > 0) {
            $user = User::find($order->user_id);
            $email = self::escapeHtml((string) ($user?->email ?? ('UID #' . $order->user_id)));
            $planName = self::escapeHtml((string) ($order->plan?->name ?? ('套餐 #' . $order->plan_id)));
            $amount = self::formatCents((int) $order->total_amount);
            $tn = self::escapeHtml((string) $order->trade_no);
            $badge = $ok
                ? ($op === 'p' ? '✅ 已确认收款并开通' : '❌ 已取消订单')
                : 'ℹ️ ' . self::escapeHtml($msg);
            $html = "🛒 <b>订单 · {$badge}</b>\n"
                . "━━━━━━━━━━━━━━━━\n"
                . "👤 用户：<code>{$email}</code>\n"
                . "📦 套餐：{$planName}\n"
                . "💵 金额：<b>¥{$amount}</b>\n"
                . "🧾 订单号：<code>{$tn}</code>\n"
                . '👮 操作人：<code>' . self::escapeHtml((string) $admin->email) . '</code>';
            $edited = self::apiCall('editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $html,
                'parse_mode' => 'HTML',
            ]);
            if (!$edited) {
                self::apiCall('editMessageCaption', [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'caption' => $html,
                    'parse_mode' => 'HTML',
                ]);
            }
        }

        return true;
    }

    public static function handleCommand(bool $handled, mixed $data): bool
    {
        $msg = is_array($data) ? ($data[0] ?? null) : $data;
        if ($handled || !is_object($msg) || ($msg->message_type ?? '') !== 'message') {
            return $handled;
        }
        $cmd = strtolower((string) ($msg->command ?? ''));
        if (!in_array($cmd, ['/nodes', '/energy', '/orders', '/history', '/renewals'], true)) {
            return $handled;
        }
        $chatId = (int) ($msg->chat_id ?? 0);
        if ($chatId <= 0) {
            return true;
        }
        $admin = User::where('telegram_id', $chatId)->where('is_admin', 1)->first();
        if (!$admin) {
            self::sendHtml($chatId, '⛔ 该命令仅限管理员使用。');
            return true;
        }

        if ($cmd === '/nodes') {
            self::sendHtml($chatId, self::buildNodesSummaryHtml());
            return true;
        }

        if ($cmd === '/history') {
            self::sendHtml($chatId, self::buildAlertHistoryHtml(app(ProbeStore::class)));
            return true;
        }

        if ($cmd === '/renewals') {
            $pendingRenewals = DB::table('onenew_ai_renewals as r')
                ->leftJoin('v2_user as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('v2_plan as p', 'p.id', '=', 'u.plan_id')
                ->where('r.status', 'pending_review')
                ->select(['r.*', 'u.email', 'p.name as plan_name'])
                ->orderBy('r.id')
                ->limit(10)
                ->get();
            if ($pendingRenewals->isEmpty()) {
                self::sendHtml($chatId, '✅ 当前没有待确认的续费申请。');
                return true;
            }
            foreach ($pendingRenewals as $r) {
                $email = self::escapeHtml((string) ($r->email ?? ('UID #' . $r->user_id)));
                $planName = self::escapeHtml((string) ($r->plan_name ?? '未知套餐'));
                $periodLabel = class_exists(\App\Onenew\PortalData::class)
                    ? self::escapeHtml((string) (\App\Onenew\PortalData::period((string) $r->period)['period_label'] ?? $r->period))
                    : self::escapeHtml((string) $r->period);
                $amt = self::formatCents((int) ($r->amount_cents ?? 0));
                $tx = $r->transaction_id ? "\n🔢 单号：<code>" . self::escapeHtml((string) $r->transaction_id) . '</code>' : '';
                $note = $r->ai_summary ? "\n📝 备注：" . self::escapeHtml((string) $r->ai_summary) : '';
                $html = "🧾 <b>待确认续费申请</b>\n"
                    . "━━━━━━━━━━━━━━━━\n"
                    . "👤 用户：<code>{$email}</code>\n"
                    . "📦 套餐：{$planName}（{$periodLabel}）\n"
                    . "💵 金额：<b>¥{$amt}</b>{$tx}{$note}\n"
                    . "🆔 审核单号：<code>#{$r->id}</code>";
                $kb = ['inline_keyboard' => [[
                    ['text' => '✅ 确认收款并续期', 'callback_data' => 'ar:a:' . (int) $r->id],
                    ['text' => '❌ 拒绝申请', 'callback_data' => 'ar:r:' . (int) $r->id],
                ]]];
                self::sendHtml($chatId, $html, $kb);
            }
            return true;
        }

        if ($cmd === '/orders') {
            $orders = Order::where('status', Order::STATUS_PENDING)
                ->orderByDesc('created_at')
                ->limit(5)
                ->get();
            if ($orders->isEmpty()) {
                self::sendHtml($chatId, '✅ 当前没有待支付订单。');
                return true;
            }
            foreach ($orders as $order) {
                $user = User::find($order->user_id);
                $email = self::escapeHtml((string) ($user?->email ?? ('UID #' . $order->user_id)));
                $planName = self::escapeHtml((string) ($order->plan?->name ?? ('套餐 #' . $order->plan_id)));
                $amount = self::formatCents((int) $order->total_amount);
                $tn = self::escapeHtml((string) $order->trade_no);
                $html = "🛒 <b>待支付订单</b>\n"
                    . "━━━━━━━━━━━━━━━━\n"
                    . "👤 用户：<code>{$email}</code>\n"
                    . "📦 套餐：{$planName}\n"
                    . "💵 金额：<b>¥{$amount}</b>\n"
                    . "🧾 订单号：<code>{$tn}</code>";
                self::sendHtml($chatId, $html, self::orderKeyboard((string) $order->trade_no));
            }
            return true;
        }

        $pending = DB::table('onenew_energy_requests as e')
            ->leftJoin('v2_user as u', 'u.id', '=', 'e.user_id')
            ->where('e.status', 'pending')
            ->select(['e.id', 'e.user_id', 'e.amount_cents', 'e.created_at', 'u.email', 'u.balance'])
            ->orderBy('e.created_at')
            ->limit(5)
            ->get();

        if ($pending->isEmpty()) {
            self::sendHtml($chatId, '✅ 当前没有待审核的能量补充申请。');
            return true;
        }

        foreach ($pending as $row) {
            $email = self::escapeHtml((string) ($row->email ?? ('UID #' . $row->user_id)));
            $amount = self::formatCents((int) $row->amount_cents);
            $balance = self::formatCents((int) ($row->balance ?? 0));
            $shortId = self::escapeHtml(substr((string) $row->id, 0, 8));
            $html = "⚡ <b>待审核能量申请</b>\n"
                . "━━━━━━━━━━━━━━━━\n"
                . "👤 用户：<code>{$email}</code> (UID #{$row->user_id})\n"
                . "🔋 申请能量：<b>{$amount}</b>\n"
                . "💰 当前余额：<code>{$balance}</code>\n"
                . "🆔 申请单号：<code>{$shortId}</code>";
            self::sendHtml($chatId, $html, self::energyKeyboard((string) $row->id));
        }
        return true;
    }

    public static function recordAlertHistory(ProbeStore $store, array $entry): void
    {
        $cache = $store->cache();
        $list = $cache->get('onenew:tg_alert:history', []);
        if (!is_array($list)) {
            $list = [];
        }
        array_unshift($list, $entry);
        $list = array_slice($list, 0, 50);
        $cache->put('onenew:tg_alert:history', $list, 86400 * 7);
    }

    public static function buildAlertHistoryHtml(ProbeStore $store): string
    {
        $list = $store->cache()->get('onenew:tg_alert:history', []);
        if (!is_array($list) || $list === []) {
            return "📜 <b>最近告警历史</b>\n━━━━━━━━━━━━━━━━\n暂无异常或恢复记录（保留最近 7 天 / 50 条）。";
        }
        $icons = [
            'node_fault' => '🔴',
            'node_online' => '🟢',
            'machine_offline' => '⚠️',
            'machine_online' => '✅',
        ];
        $lines = [];
        foreach (array_slice($list, 0, 15) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $ts = (int) ($item['ts'] ?? 0);
            $time = $ts > 0 ? date('m-d H:i', $ts + 8 * 3600) : '--:--';
            $icon = $icons[$item['kind'] ?? ''] ?? '•';
            $target = self::escapeHtml((string) ($item['target'] ?? ''));
            $detail = trim((string) ($item['detail'] ?? ''));
            $detailText = $detail !== '' ? ' — <code>' . self::escapeHtml($detail) . '</code>' : '';
            $lines[] = "{$icon} <code>{$time}</code> <b>{$target}</b>{$detailText}";
        }
        return "📜 <b>最近告警历史（最新 " . count($lines) . " 条）</b>\n━━━━━━━━━━━━━━━━\n" . implode("\n", $lines);
    }

    public static function buildNodesSummaryHtml(): string
    {
        $now = now()->timestamp;
        $machines = ServerMachine::where('is_active', true)->orderBy('id')->get()->keyBy('id');
        $offlineMachines = [];
        foreach ($machines as $m) {
            if ($m->last_seen_at && MachineConnectionStatus::forMachine($m, $now) === 'offline') {
                $mins = max(1, (int) floor(($now - (int) $m->last_seen_at) / 60));
                $offlineMachines[] = '• ' . self::escapeHtml((string) $m->name) . " (SID:{$m->id}) · 已离线 {$mins} 分钟";
            }
        }

        $servers = Server::where('enabled', true)->where('show', true)->orderBy('id')->get();
        $store = app(ProbeStore::class);
        $probes = $store->latestMany($servers->pluck('id')->all());

        $onlineCount = 0;
        $pendingCount = 0;
        $faultLines = [];
        $stateLabels = [
            'node_fault' => '节点故障',
            'landing_fault' => '落地故障',
            'partial_landing_fault' => '部分落地故障',
        ];

        foreach ($servers as $s) {
            $p = $probes[$s->id] ?? null;
            $finishedAt = is_array($p) ? (int) ($p['finished_at'] ?? 0) : 0;
            $fresh = is_array($p) && $finishedAt > 0 && ($now - $finishedAt) < 600
                && in_array($p['state'] ?? '', ['succeeded', 'failed'], true);
            if (!$fresh) {
                $pendingCount++;
                continue;
            }
            $hs = (string) ($p['health_state'] ?? 'unknown');
            if ($hs === 'online') {
                $onlineCount++;
            } elseif (isset($stateLabels[$hs])) {
                $mName = $s->machine_id && $machines->has($s->machine_id)
                    ? (string) $machines->get($s->machine_id)->name
                    : '未绑定';
                $err = trim((string) ($p['error_code'] ?? ''));
                $errTxt = $err !== '' ? " ({$err})" : '';
                $faultLines[] = "• #{$s->id} " . self::escapeHtml((string) $s->name)
                    . ' [' . self::escapeHtml($mName) . '] · ' . $stateLabels[$hs] . self::escapeHtml($errTxt);
            } else {
                $pendingCount++;
            }
        }

        $lines = [
            '📡 <b>节点与服务器状态总览</b>',
            '━━━━━━━━━━━━━━━━',
            "🟢 连通在线：<b>{$onlineCount}</b>  🔴 异常：<b>" . count($faultLines) . "</b>  ⚪ 待检测：<b>{$pendingCount}</b>",
            '🖥 活跃服务器：<b>' . $machines->count() . '</b>  ⚠️ 离线：<b>' . count($offlineMachines) . '</b>',
        ];
        if ($offlineMachines !== []) {
            $lines[] = "\n<b>⚠️ 离线服务器：</b>";
            foreach (array_slice($offlineMachines, 0, 15) as $l) {
                $lines[] = $l;
            }
        }
        if ($faultLines !== []) {
            $lines[] = "\n<b>🔴 异常节点：</b>";
            foreach (array_slice($faultLines, 0, 20) as $l) {
                $lines[] = $l;
            }
        }
        if ($offlineMachines === [] && $faultLines === []) {
            $lines[] = "\n✅ 所有启用节点与服务器均正常运行。";
        }
        return implode("\n", $lines);
    }

    public static function registerCommands(array $commands): array
    {
        $existing = array_column($commands, 'command');
        if (!in_array('/nodes', $existing, true)) {
            $commands[] = ['command' => '/nodes', 'description' => '查看节点与服务器状态（管理员）'];
        }
        if (!in_array('/energy', $existing, true)) {
            $commands[] = ['command' => '/energy', 'description' => '查看待审核能量申请（管理员）'];
        }
        if (!in_array('/orders', $existing, true)) {
            $commands[] = ['command' => '/orders', 'description' => '查看待支付订单（管理员）'];
        }
        if (!in_array('/renewals', $existing, true)) {
            $commands[] = ['command' => '/renewals', 'description' => '查看待确认续费申请（管理员）'];
        }
        return $commands;
    }
}
