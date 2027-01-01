<?php

namespace App\Onenew\Yamabiko;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class UserNodeScope
{
    public const TABLE = 'v2_onenew_user_node_scopes';

    private static function tableReady(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return int[]
     */
    public static function parseIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $items = is_array($decoded) ? $decoded : [];
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            $id = (int) $item;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Return active whitelist scope for a user, or null when following group_id.
     *
     * @return array{enabled: bool, caddy_node_ids: int[], yamabiko_node_ids: int[]}|null
     */
    public static function forUser(int $userId): ?array
    {
        if ($userId <= 0 || !self::tableReady()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('user_id', $userId)->first();
        if (!$row || !((bool) ($row->enabled ?? false))) {
            return null;
        }
        return [
            'enabled' => true,
            'caddy_node_ids' => self::parseIds($row->caddy_node_ids ?? null),
            'yamabiko_node_ids' => self::parseIds($row->yamabiko_node_ids ?? null),
        ];
    }

    /**
     * Return stored scope (even when disabled) for admin display/editing.
     *
     * @return array{enabled: bool, caddy_node_ids: int[], yamabiko_node_ids: int[]}
     */
    public static function rawForUser(int $userId): array
    {
        if ($userId <= 0 || !self::tableReady()) {
            return ['enabled' => false, 'caddy_node_ids' => [], 'yamabiko_node_ids' => []];
        }
        $row = DB::table(self::TABLE)->where('user_id', $userId)->first();
        if (!$row) {
            return ['enabled' => false, 'caddy_node_ids' => [], 'yamabiko_node_ids' => []];
        }
        return [
            'enabled' => (bool) ($row->enabled ?? false),
            'caddy_node_ids' => self::parseIds($row->caddy_node_ids ?? null),
            'yamabiko_node_ids' => self::parseIds($row->yamabiko_node_ids ?? null),
        ];
    }

    /**
     * @return array{exclude: int[], include: int[]}
     */
    public static function forCaddyNode(int $nodeId): array
    {
        if ($nodeId <= 0 || !self::tableReady()) {
            return ['exclude' => [], 'include' => []];
        }
        $rows = DB::table(self::TABLE)
            ->where('enabled', true)
            ->get(['user_id', 'caddy_node_ids']);
        $exclude = [];
        $include = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if ($uid <= 0) {
                continue;
            }
            $ids = self::parseIds($row->caddy_node_ids ?? null);
            if (in_array($nodeId, $ids, true)) {
                $include[] = $uid;
            } else {
                $exclude[] = $uid;
            }
        }
        return ['exclude' => $exclude, 'include' => $include];
    }

    /**
     * @param int[] $nodeIds
     * @return array{exclude: int[], include: int[]}
     */
    public static function forYamabikoNodes(array $nodeIds): array
    {
        if (!self::tableReady()) {
            return ['exclude' => [], 'include' => []];
        }
        $targetSet = [];
        foreach ($nodeIds as $nid) {
            $id = (int) $nid;
            if ($id > 0) {
                $targetSet[$id] = true;
            }
        }
        $rows = DB::table(self::TABLE)
            ->where('enabled', true)
            ->get(['user_id', 'yamabiko_node_ids']);
        $exclude = [];
        $include = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if ($uid <= 0) {
                continue;
            }
            $ids = self::parseIds($row->yamabiko_node_ids ?? null);
            $matched = false;
            foreach ($ids as $id) {
                if (isset($targetSet[$id])) {
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                $include[] = $uid;
            } else {
                $exclude[] = $uid;
            }
        }
        return ['exclude' => $exclude, 'include' => $include];
    }

    /**
     * Persist a user's per-node whitelist and push immediate sync to affected Caddy & Yamabiko servers.
     *
     * @param array<int|string> $caddyNodeIds
     * @param array<int|string> $yamabikoNodeIds
     * @return array{scope: array{enabled: bool, caddy_node_ids: int[], yamabiko_node_ids: int[]}, sync: array{caddy_removed: int, caddy_added: int, yamabiko_servers: int[]}}
     */
    public static function save(int $userId, bool $enabled, array $caddyNodeIds, array $yamabikoNodeIds): array
    {
        $oldScope = self::forUser($userId);

        $cleanCaddy = self::parseIds($caddyNodeIds);
        if (!empty($cleanCaddy) && Schema::hasTable('v2_server')) {
            $cleanCaddy = DB::table('v2_server')
                ->whereIn('id', $cleanCaddy)
                ->pluck('id')
                ->map(fn ($v) => (int) $v)
                ->values()
                ->all();
            sort($cleanCaddy);
        } else {
            $cleanCaddy = [];
        }

        $cleanYmbk = self::parseIds($yamabikoNodeIds);
        if (!empty($cleanYmbk) && Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            $cleanYmbk = DB::table('v2_onenew_yamabiko_nodes')
                ->whereIn('id', $cleanYmbk)
                ->pluck('id')
                ->map(fn ($v) => (int) $v)
                ->values()
                ->all();
            sort($cleanYmbk);
        } else {
            $cleanYmbk = [];
        }

        if (!$enabled && empty($cleanCaddy) && empty($cleanYmbk)) {
            DB::table(self::TABLE)->where('user_id', $userId)->delete();
        } else {
            $now = now();
            $exists = DB::table(self::TABLE)->where('user_id', $userId)->exists();
            $payload = [
                'enabled' => $enabled,
                'caddy_node_ids' => json_encode($cleanCaddy),
                'yamabiko_node_ids' => json_encode($cleanYmbk),
                'updated_at' => $now,
            ];
            if ($exists) {
                DB::table(self::TABLE)->where('user_id', $userId)->update($payload);
            } else {
                $payload['user_id'] = $userId;
                $payload['created_at'] = $now;
                DB::table(self::TABLE)->insert($payload);
            }
        }

        $newScope = self::forUser($userId);
        $caddySync = ['removed' => 0, 'added' => 0];
        $ymbkServerIds = [];

        $userModel = User::find($userId);
        if ($userModel) {
            try {
                $caddySync = NodeSyncService::notifyUserScopeChanged($userModel, $oldScope, $newScope);
            } catch (\Throwable) {
                $caddySync = ['removed' => 0, 'added' => 0];
            }

            if (Schema::hasTable('v2_onenew_yamabiko_nodes')) {
                $allNodes = DB::table('v2_onenew_yamabiko_nodes')->get(['id', 'server_id', 'alias_of', 'group_ids', 'enabled']);
                $byId = [];
                foreach ($allNodes as $n) {
                    $byId[(int) $n->id] = $n;
                }
                $affectedNodeIds = [];
                foreach ($oldScope['yamabiko_node_ids'] ?? [] as $nid) {
                    $affectedNodeIds[$nid] = true;
                }
                foreach ($newScope['yamabiko_node_ids'] ?? [] as $nid) {
                    $affectedNodeIds[$nid] = true;
                }
                $gid = (int) ($userModel->group_id ?? 0);
                if ($gid > 0) {
                    foreach ($allNodes as $n) {
                        if (!((bool) ($n->enabled ?? false))) {
                            continue;
                        }
                        if (in_array($gid, YamabikoService::parseGroupIds($n->group_ids ?? null), true)) {
                            $affectedNodeIds[(int) $n->id] = true;
                        }
                    }
                }
                $serverIdSet = [];
                foreach (array_keys($affectedNodeIds) as $nid) {
                    $node = $byId[$nid] ?? null;
                    if (!$node) {
                        continue;
                    }
                    $sid = (int) ($node->server_id ?? 0);
                    if ($sid > 0) {
                        $serverIdSet[$sid] = true;
                    }
                    $aliasOf = !empty($node->alias_of) ? (int) $node->alias_of : 0;
                    if ($aliasOf > 0 && isset($byId[$aliasOf])) {
                        $targetSid = (int) ($byId[$aliasOf]->server_id ?? 0);
                        if ($targetSid > 0) {
                            $serverIdSet[$targetSid] = true;
                        }
                    }
                }
                $ymbkServerIds = array_keys($serverIdSet);
                sort($ymbkServerIds);
                foreach ($ymbkServerIds as $sid) {
                    try {
                        YamabikoService::notifyServerSync($sid, null, 'user_scope_updated');
                    } catch (\Throwable) {
                        // Best-effort push; periodic 15s sync will still reconcile peers.toml.
                    }
                }
            }
        }

        return [
            'scope' => self::rawForUser($userId),
            'sync' => [
                'caddy_removed' => (int) ($caddySync['removed'] ?? 0),
                'caddy_added' => (int) ($caddySync['added'] ?? 0),
                'yamabiko_servers' => $ymbkServerIds,
            ],
        ];
    }
}
