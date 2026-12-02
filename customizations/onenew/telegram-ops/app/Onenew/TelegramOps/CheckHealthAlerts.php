<?php

namespace App\Onenew\TelegramOps;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Onenew\MachineConnectionStatus;
use App\Onenew\ProbeStore;
use Illuminate\Console\Command;

final class CheckHealthAlerts extends Command
{
    protected $signature = 'onenew:check-health-alerts';
    protected $description = 'Send Telegram alerts when nodes or machines become unhealthy or recover';

    private const TTL = 86400 * 7;
    private const FAULT_THRESHOLD = 3;

    public function handle(ProbeStore $store): int
    {
        if (!TelegramOpsService::enabled() || TelegramOpsService::adminChatIds() === []) {
            return self::SUCCESS;
        }

        $cache = $store->cache();
        $now = now()->timestamp;
        $machines = ServerMachine::where('is_active', true)->orderBy('id')->get()->keyBy('id');

        // 1. Machine offline / recovery alerts
        foreach ($machines as $m) {
            if (!$m->last_seen_at) {
                continue;
            }
            $status = MachineConnectionStatus::forMachine($m, $now);
            $stateKey = 'onenew:tg_alert:machine:' . $m->id;
            $prev = $cache->get($stateKey);

            if ($status === 'offline') {
                if ($prev !== 'offline') {
                    $mins = max(1, (int) floor(($now - (int) $m->last_seen_at) / 60));
                    $name = TelegramOpsService::escapeHtml((string) $m->name);
                    TelegramOpsService::sendAdminHtml(
                        "⚠️ <b>服务器离线告警</b>\n"
                        . "━━━━━━━━━━━━━━━━\n"
                        . "🖥 服务器：<b>{$name}</b> (SID:{$m->id})\n"
                        . "⏱ 已离线：约 {$mins} 分钟"
                    );
                    TelegramOpsService::recordAlertHistory($store, [
                        'ts' => $now,
                        'kind' => 'machine_offline',
                        'target' => "{$m->name} (SID:{$m->id})",
                        'detail' => "已离线约 {$mins} 分钟",
                    ]);
                    $cache->put($stateKey, 'offline', self::TTL);
                }
            } elseif ($status === 'online') {
                if ($prev === 'offline') {
                    $name = TelegramOpsService::escapeHtml((string) $m->name);
                    TelegramOpsService::sendAdminHtml(
                        "✅ <b>服务器恢复在线</b>\n"
                        . "━━━━━━━━━━━━━━━━\n"
                        . "🖥 服务器：<b>{$name}</b> (SID:{$m->id})"
                    );
                    TelegramOpsService::recordAlertHistory($store, [
                        'ts' => $now,
                        'kind' => 'machine_online',
                        'target' => "{$m->name} (SID:{$m->id})",
                        'detail' => '',
                    ]);
                }
                $cache->put($stateKey, 'online', self::TTL);
            }
        }

        // 2. Node health fault / recovery alerts (debounced by 3 consecutive checks)
        $servers = Server::where('enabled', true)->where('show', true)->orderBy('id')->get();
        $probes = $store->latestMany($servers->pluck('id')->all());
        $faultLabels = [
            'node_fault' => '节点故障',
            'landing_fault' => '落地故障',
            'partial_landing_fault' => '部分落地故障',
        ];

        foreach ($servers as $s) {
            $p = $probes[$s->id] ?? null;
            if (!is_array($p)) {
                continue;
            }
            $finishedAt = (int) ($p['finished_at'] ?? 0);
            if ($finishedAt <= 0 || ($now - $finishedAt) >= 600 || !in_array($p['state'] ?? '', ['succeeded', 'failed'], true)) {
                continue;
            }

            $hs = (string) ($p['health_state'] ?? 'unknown');
            $probeId = (string) ($p['id'] ?? $finishedAt);
            $stateKey = 'onenew:tg_alert:node:' . $s->id;
            $streakKey = 'onenew:tg_alert:node_streak:' . $s->id;
            $lastProbeKey = 'onenew:tg_alert:node_last_probe:' . $s->id;
            $prev = $cache->get($stateKey);

            if (isset($faultLabels[$hs])) {
                if ((string) $cache->get($lastProbeKey, '') === $probeId) {
                    continue;
                }
                $cache->put($lastProbeKey, $probeId, 1800);
                $streak = (int) $cache->get($streakKey, 0) + 1;
                $cache->put($streakKey, $streak, 1800);
                if ($streak >= self::FAULT_THRESHOLD && $prev !== 'fault') {
                    $mName = $s->machine_id && $machines->has($s->machine_id)
                        ? (string) $machines->get($s->machine_id)->name
                        : '未绑定';
                    $err = trim((string) ($p['error_code'] ?? ''));
                    $failedLandings = [];
                    foreach ((array) ($p['stages']['landings'] ?? []) as $ld) {
                        if (is_array($ld) && ($ld['state'] ?? '') === 'failed') {
                            $failedLandings[] = (string) ($ld['name'] ?? $ld['id'] ?? '');
                        }
                    }
                    $errLine = $err !== '' ? "\n📋 原因：<code>" . TelegramOpsService::escapeHtml($err) . '</code>' : '';
                    $landingLine = $failedLandings !== []
                        ? "\n🌐 异常落地：<code>" . TelegramOpsService::escapeHtml(implode(', ', array_filter($failedLandings))) . '</code>'
                        : '';
                    TelegramOpsService::sendAdminHtml(
                        "🔴 <b>节点异常告警</b>\n"
                        . "━━━━━━━━━━━━━━━━\n"
                        . "📡 节点：<b>#" . $s->id . ' ' . TelegramOpsService::escapeHtml((string) $s->name) . "</b>\n"
                        . '🖥 服务器：' . TelegramOpsService::escapeHtml($mName) . "\n"
                        . "❗ 状态：<b>{$faultLabels[$hs]}</b>{$landingLine}{$errLine}"
                    );
                    $parts = [$faultLabels[$hs]];
                    if ($failedLandings !== []) {
                        $parts[] = '落地: ' . implode(', ', array_filter($failedLandings));
                    }
                    if ($err !== '') {
                        $parts[] = $err;
                    }
                    TelegramOpsService::recordAlertHistory($store, [
                        'ts' => $now,
                        'kind' => 'node_fault',
                        'target' => "#{$s->id} {$s->name} ({$mName})",
                        'detail' => implode(' · ', $parts),
                    ]);
                    $cache->put($stateKey, 'fault', self::TTL);
                }
            } elseif ($hs === 'online') {
                $cache->forget($streakKey);
                $cache->put($lastProbeKey, $probeId, 1800);
                if ($prev === 'fault') {
                    $mName = $s->machine_id && $machines->has($s->machine_id)
                        ? (string) $machines->get($s->machine_id)->name
                        : '未绑定';
                    TelegramOpsService::sendAdminHtml(
                        "🟢 <b>节点恢复在线</b>\n"
                        . "━━━━━━━━━━━━━━━━\n"
                        . "📡 节点：<b>#" . $s->id . ' ' . TelegramOpsService::escapeHtml((string) $s->name) . "</b>\n"
                        . '🖥 服务器：' . TelegramOpsService::escapeHtml($mName)
                    );
                    TelegramOpsService::recordAlertHistory($store, [
                        'ts' => $now,
                        'kind' => 'node_online',
                        'target' => "#{$s->id} {$s->name} ({$mName})",
                        'detail' => '',
                    ]);
                }
                $cache->put($stateKey, 'online', self::TTL);
            }
        }

        return self::SUCCESS;
    }
}
