<?php
namespace App\Onenew\LandingLibrary;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Panel-side strict primary -> backup landing failover with mandatory failback to primary.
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

    /** @return array<int, string> Maps primary landing_id => 'primary'|'backup' for currently matching bindings. */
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
            $backupId = isset($binding['backup_landing_id']) && $binding['backup_landing_id'] !== null
                ? (int) $binding['backup_landing_id']
                : 0;
            if ($primaryId <= 0 || $backupId <= 0) {
                continue;
            }
            $entry = $state[$primaryId] ?? null;
            if (is_array($entry) && (int) ($entry['backup_id'] ?? 0) === $backupId && ($entry['active'] ?? 'primary') === 'backup') {
                $map[$primaryId] = 'backup';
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
            $backupId = isset($binding['backup_landing_id']) && $binding['backup_landing_id'] !== null
                ? (int) $binding['backup_landing_id']
                : 0;
            if ($primaryId <= 0 || $backupId <= 0) {
                continue;
            }
            $entry = $state[$primaryId] ?? null;
            if (!is_array($entry) || (int) ($entry['backup_id'] ?? 0) !== $backupId) {
                $result[(string) $primaryId] = [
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
                continue;
            }
            $result[(string) $primaryId] = [
                'backup_id' => $backupId,
                'active' => ($entry['active'] ?? 'primary') === 'backup' ? 'backup' : 'primary',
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
            $backupId = isset($binding['backup_landing_id']) && $binding['backup_landing_id'] !== null
                ? (int) $binding['backup_landing_id']
                : 0;
            if ($primaryId > 0 && $backupId > 0) {
                $valid[$primaryId] = $backupId;
            }
        }
        $next = [];
        foreach ($state as $primaryId => $entry) {
            $pid = (int) $primaryId;
            if (isset($valid[$pid]) && is_array($entry) && (int) ($entry['backup_id'] ?? 0) === $valid[$pid]) {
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
     * Evaluate a completed probe task and transition primary<->backup state.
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
            $backupId = isset($binding['backup_landing_id']) && $binding['backup_landing_id'] !== null
                ? (int) $binding['backup_landing_id']
                : 0;
            if ($primaryId > 0 && $backupId > 0) {
                $pairs[$primaryId] = $backupId;
            }
        }
        if (!$pairs) {
            return false;
        }
        $stages = $task['stages'] ?? null;
        if (!is_array($stages) || !is_array($stages['landings'] ?? null)) {
            return false;
        }
        // If the node's own entry listener failed, do not blame the landing.
        if (self::executedFailure($stages['entry'] ?? null)) {
            return false;
        }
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
        foreach ($pairs as $primaryId => $backupId) {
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
            $bRes = $byTag['landing_' . $backupId] ?? null;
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
                $entry['fail_streak'] = 0;
                $entry['ok_streak'] = (int) $entry['ok_streak'] + 1;
                if ($entry['active'] === 'backup' && $entry['ok_streak'] >= self::RECOVER_THRESHOLD) {
                    $entry['active'] = 'primary';
                    $entry['switched_at'] = $ts;
                    $entry['last_reason'] = 'primary_recovered';
                    $switched = true;
                    $logs[] = "node={$nodeId} primary={$primaryId} backup={$backupId} -> primary (recovered)";
                }
            } elseif (self::executedFailure($pRes)) {
                $entry['ok_streak'] = 0;
                $entry['fail_streak'] = (int) $entry['fail_streak'] + 1;
                $backupOk = $bRes !== null && $bRes['state'] === 'succeeded';
                if ($entry['active'] === 'primary' && $entry['fail_streak'] >= self::FAIL_THRESHOLD && $backupOk) {
                    $entry['active'] = 'backup';
                    $entry['switched_at'] = $ts;
                    $entry['last_reason'] = 'primary_failed';
                    $switched = true;
                    $logs[] = "node={$nodeId} primary={$primaryId} backup={$backupId} -> backup (primary_failed:{$pRes['error_code']})";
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
