<?php
namespace App\Onenew\LandingLibrary;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Panel-side strict primary failover with mandatory failback to primary:
 * - With backup_landing_id: primary fails -> switch to healthy backup (never direct if both fail); primary recovers -> strictly switch back to primary.
 * - Without backup_landing_id: primary fails -> switch to direct; primary recovers -> strictly switch back to primary.
 * Reuses ProbeStages landing results (no cron, no new agent protocol, no DB migration).
 */
final class LandingFailover
{
    public const FAIL_THRESHOLD = 2;
    public const RECOVER_THRESHOLD = 2;
    private const CACHE_PREFIX = 'onenew_landing_failover:';

    private static function key(int $nodeId): string
    {
        return self::CACHE_PREFIX . $nodeId;
    }

    private static function executedFailure(?array $result): bool
    {
        return is_array($result)
            && ($result['state'] ?? '') === 'failed'
            && in_array($result['error_code'] ?? '', ['transport_failed', 'proxy_failed', 'target_failed', 'timeout'], true);
    }

    /** @return array<int, array> */
    private static function load(int $nodeId): array
    {
        if ($nodeId <= 0) {
            return [];
        }
        $data = Cache::get(self::key($nodeId));
        return is_array($data) ? $data : [];
    }

    private static function bindingBackupId(array $binding): int
    {
        return isset($binding['backup_landing_id']) && $binding['backup_landing_id'] !== null
            ? (int) $binding['backup_landing_id']
            : 0;
    }

    private static function bindingFallbackToDirect(array $binding): bool
    {
        return !array_key_exists('fallback_to_direct', $binding) || $binding['fallback_to_direct'] === null
            ? true
            : (bool) $binding['fallback_to_direct'];
    }

    /** @return array<int, string> Maps primary landing_id => 'backup'|'direct' for currently matching bindings. */
    public static function activeMap(Server $node): array
    {
        $bindings = $node->onenew_landing_bindings;
        if (!$node->exists || !is_array($bindings) || !$bindings) {
            return [];
        }
        $state = self::load((int) $node->id);
        if (!$state) {
            return [];
        }
        $map = [];
        foreach ($bindings as $binding) {
            $primaryId = (int) ($binding['landing_id'] ?? 0);
            if ($primaryId <= 0) {
                continue;
            }
            $backupId = self::bindingBackupId($binding);
            $fallbackToDirect = self::bindingFallbackToDirect($binding);
            $entry = $state[$primaryId] ?? null;
            if (!is_array($entry) || (int) ($entry['backup_id'] ?? 0) !== $backupId) {
                continue;
            }
            $active = $entry['active'] ?? 'primary';
            if ($backupId > 0 && $active === 'backup') {
                $map[$primaryId] = 'backup';
            } elseif ($backupId === 0 && $fallbackToDirect && $active === 'direct') {
                $map[$primaryId] = 'direct';
            }
        }
        return $map;
    }

    /** Clean admin projection for a node's failover state. */
    public static function statusForNode(int $nodeId): array
    {
        $node = Server::find($nodeId);
        if (!$node || !is_array($node->onenew_landing_bindings) || !$node->onenew_landing_bindings) {
            return [];
        }
        $state = self::load($nodeId);
        $result = [];
        foreach ($node->onenew_landing_bindings as $binding) {
            $primaryId = (int) ($binding['landing_id'] ?? 0);
            if ($primaryId <= 0) {
                continue;
            }
            $backupId = self::bindingBackupId($binding);
            $fallbackToDirect = self::bindingFallbackToDirect($binding);
            $entry = $state[$primaryId] ?? null;
            if (!is_array($entry) || (int) ($entry['backup_id'] ?? 0) !== $backupId) {
                $result[(string) $primaryId] = [
                    'backup_id' => $backupId,
                    'fallback_to_direct' => $fallbackToDirect,
                    'active' => 'primary',
                    'fail_streak' => 0,
                    'ok_streak' => 0,
                    'primary_state' => 'unknown',
                    'primary_error' => '',
                    'backup_state' => 'unknown',
                    'backup_error' => '',
                    'switched_at' => null,
                    'last_probe_at' => null,
                    'last_reason' => '',
                ];
                continue;
            }
            $active = $entry['active'] ?? 'primary';
            if (!in_array($active, ['primary', 'backup', 'direct'], true) || ($backupId === 0 && !$fallbackToDirect && $active === 'direct')) {
                $active = 'primary';
            }
            $result[(string) $primaryId] = [
                'backup_id' => $backupId,
                'fallback_to_direct' => $fallbackToDirect,
                'active' => $active,
                'fail_streak' => (int) ($entry['fail_streak'] ?? 0),
                'ok_streak' => (int) ($entry['ok_streak'] ?? 0),
                'primary_state' => (string) ($entry['primary_state'] ?? 'unknown'),
                'primary_error' => (string) ($entry['primary_error'] ?? ''),
                'backup_state' => (string) ($entry['backup_state'] ?? 'unknown'),
                'backup_error' => (string) ($entry['backup_error'] ?? ''),
                'switched_at' => isset($entry['switched_at']) && $entry['switched_at'] ? gmdate('Y-m-d\TH:i:s\Z', (int) $entry['switched_at']) : null,
                'last_probe_at' => isset($entry['last_probe_at']) && $entry['last_probe_at'] ? gmdate('Y-m-d\TH:i:s\Z', (int) $entry['last_probe_at']) : null,
                'last_reason' => (string) ($entry['last_reason'] ?? ''),
            ];
        }
        return $result;
    }

    /** Remove stale failover cache entries after node bindings are saved/changed. */
    public static function syncForNode(Server $node): void
    {
        if (!$node->exists) {
            return;
        }
        $nodeId = (int) $node->id;
        $state = self::load($nodeId);
        if (!$state) {
            return;
        }
        $valid = [];
        foreach (is_array($node->onenew_landing_bindings) ? $node->onenew_landing_bindings : [] as $binding) {
            $primaryId = (int) ($binding['landing_id'] ?? 0);
            if ($primaryId > 0) {
                $valid[$primaryId] = [
                    'backup_id' => self::bindingBackupId($binding),
                    'fallback_to_direct' => self::bindingFallbackToDirect($binding),
                ];
            }
        }
        $next = [];
        foreach ($state as $primaryId => $entry) {
            $pid = (int) $primaryId;
            if (array_key_exists($pid, $valid) && is_array($entry) && (int) ($entry['backup_id'] ?? 0) === $valid[$pid]['backup_id']) {
                if ($valid[$pid]['backup_id'] === 0 && !$valid[$pid]['fallback_to_direct'] && ($entry['active'] ?? '') === 'direct') {
                    $entry['active'] = 'primary';
                    $entry['last_reason'] = 'fallback_to_direct_disabled';
                }
                $next[$pid] = $entry;
            }
        }
        if ($next === $state) {
            return;
        }
        if ($next) {
            Cache::forever(self::key($nodeId), $next);
        } else {
            Cache::forget(self::key($nodeId));
        }
    }

    /**
     * Evaluate a completed probe task and transition primary<->(backup|direct) state.
     * Returns true when a switch occurred and node routes were recompiled.
     */
    public static function record(Server $node, array $task, ?int $now = null): bool
    {
        $bindings = $node->onenew_landing_bindings;
        if (!$node->exists || !is_array($bindings) || !$bindings) {
            return false;
        }
        $pairs = [];
        foreach ($bindings as $binding) {
            $primaryId = (int) ($binding['landing_id'] ?? 0);
            if ($primaryId > 0) {
                $pairs[$primaryId] = [
                    'backup_id' => self::bindingBackupId($binding),
                    'fallback_to_direct' => self::bindingFallbackToDirect($binding),
                    'global' => (bool) ($binding['global'] ?? false),
                ];
            }
        }
        if (!$pairs) {
            return false;
        }
        $stages = $task['stages'] ?? null;
        if (!is_array($stages) || !is_array($stages['landings'] ?? null)) {
            return false;
        }
        $entryFailed = self::executedFailure($stages['entry'] ?? null);
        $byTag = [];
        foreach ($stages['landings'] as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $byTag[$row['id']] = [
                    'state' => (string) ($row['state'] ?? ''),
                    'error_code' => (string) ($row['error_code'] ?? ''),
                ];
            }
        }
        $ts = $now ?? now()->timestamp;
        $nodeId = (int) $node->id;
        $state = self::load($nodeId);
        $next = [];
        $switched = false;
        $logs = [];
        foreach ($pairs as $primaryId => $meta) {
            $backupId = $meta['backup_id'];
            $isGlobal = $meta['global'];
            $prev = $state[$primaryId] ?? null;
            $entry = (is_array($prev) && (int) ($prev['backup_id'] ?? 0) === $backupId) ? $prev : [
                'backup_id' => $backupId,
                'active' => 'primary',
                'fail_streak' => 0,
                'ok_streak' => 0,
                'primary_state' => 'unknown',
                'primary_error' => '',
                'backup_state' => 'unknown',
                'backup_error' => '',
                'switched_at' => null,
                'last_probe_at' => null,
                'last_reason' => '',
            ];
            $pRes = $byTag['landing_' . $primaryId] ?? null;
            $bRes = $backupId > 0 ? ($byTag['landing_' . $backupId] ?? null) : null;
            if ($pRes === null) {
                $next[$primaryId] = $entry;
                continue;
            }
            $entry['primary_state'] = $pRes['state'];
            $entry['primary_error'] = $pRes['error_code'];
            if ($bRes !== null) {
                $entry['backup_state'] = $bRes['state'];
                $entry['backup_error'] = $bRes['error_code'];
            }
            $entry['last_probe_at'] = $ts;

            if ($pRes['state'] === 'succeeded') {
                // Independent landing probe succeeded: count recovery even if entry failed
                // (e.g. when currently routed via a dead backup or entry listener restarted).
                $entry['fail_streak'] = 0;
                $entry['ok_streak'] = (int) $entry['ok_streak'] + 1;
                if ($entry['active'] !== 'primary' && $entry['ok_streak'] >= self::RECOVER_THRESHOLD) {
                    $entry['active'] = 'primary';
                    $entry['switched_at'] = $ts;
                    $entry['last_reason'] = 'primary_recovered';
                    $switched = true;
                    $logs[] = "node={$nodeId} primary={$primaryId} backup={$backupId} -> primary (recovered)";
                }
            } elseif (self::executedFailure($pRes)) {
                // For a non-global binding, an entry failure means the node listener itself is down.
                // For a global binding, a dead global landing ALWAYS causes entry roundtrip to fail too
                // (entry traffic is forwarded through that global landing), so allow failover evaluation.
                if ($entryFailed && !$isGlobal) {
                    $next[$primaryId] = $entry;
                    continue;
                }
                $entry['ok_streak'] = 0;
                $entry['fail_streak'] = (int) $entry['fail_streak'] + 1;
                if ($entry['active'] === 'primary' && $entry['fail_streak'] >= self::FAIL_THRESHOLD) {
                    if ($backupId > 0) {
                        // Backup configured: switch only to healthy backup; NEVER fall back to direct.
                        $backupOk = $bRes !== null && $bRes['state'] === 'succeeded';
                        if ($backupOk) {
                            $entry['active'] = 'backup';
                            $entry['switched_at'] = $ts;
                            $entry['last_reason'] = 'primary_failed';
                            $switched = true;
                            $logs[] = "node={$nodeId} primary={$primaryId} backup={$backupId} -> backup (primary_failed:{$pRes['error_code']})";
                        }
                    } elseif ($meta['fallback_to_direct']) {
                        // No backup configured & fallback_to_direct enabled: fall back to direct until primary recovers.
                        $entry['active'] = 'direct';
                        $entry['switched_at'] = $ts;
                        $entry['last_reason'] = 'primary_failed_direct';
                        $switched = true;
                        $logs[] = "node={$nodeId} primary={$primaryId} backup=0 -> direct (primary_failed:{$pRes['error_code']})";
                    } else {
                        // No backup configured & fallback_to_direct disabled: stay on primary (disconnect, never leak direct).
                        $entry['last_reason'] = 'primary_failed_hold_primary';
                    }
                }
            }
            $next[$primaryId] = $entry;
        }
        Cache::forever(self::key($nodeId), $next);

        if ($switched) {
            self::recompileNode($nodeId);
            foreach ($logs as $msg) {
                Log::info('Landing failover switched: ' . $msg);
            }
        }
        return $switched;
    }

    /** Recompile custom_outbounds/custom_routes for a node atomically after a failover transition. */
    private static function recompileNode(int $nodeId): void
    {
        DB::transaction(function () use ($nodeId) {
            Library::lock();
            $fresh = Server::lockForUpdate()->find($nodeId);
            if (!$fresh || empty($fresh->onenew_landing_bindings)) {
                return;
            }
            $compiled = Library::compile($fresh);
            $fresh->forceFill($compiled);
            $fresh->save();
        });
    }
}
