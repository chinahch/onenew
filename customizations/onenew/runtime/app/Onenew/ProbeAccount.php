<?php

namespace App\Onenew;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

final class ProbeAccount
{
    public const ACTIVE_USERS_PREFIX = 'onenew:node_active_users:';
    public const LIVE_BW_PREFIX = 'onenew:node_live_bw:';
    public const LIVE_BW_TS_PREFIX = 'onenew:node_live_bw_ts:';
    public const REALTIME_BW_PREFIX = 'onenew:node_realtime_bw:';

    /** Unified 3-minute sliding window for both node online count and node-users modal. */
    public const ACTIVE_WINDOW_SECONDS = 180;

    /** Short TTL (20s) for 5-second real-time node bandwidth snapshots. */
    public const REALTIME_BW_TTL_SECONDS = 20;

    /** Default traffic push interval (seconds) used when computing initial live bandwidth rate. */
    public const DEFAULT_PUSH_INTERVAL_SECONDS = 60;

    /** Minimum single-report raw bytes (64 KiB) to treat a traffic push as real active usage rather than a client url-test/ping. */
    public const MIN_ACTIVE_REPORT_BYTES = 65536;

    /**
     * Return IDs of dedicated internal health-probe accounts.
     *
     * @return list<int>
     */
    public static function ids(): array
    {
        $ids = [];
        $configured = (int) config('onenew.probe_user_id', env('ONENEW_PROBE_USER_ID', 0));
        if ($configured > 0) {
            $ids[] = $configured;
        }
        try {
            $matched = User::query()
                ->where('email', 'like', 'probe@%')
                ->orWhere('email', 'like', '节点探针@%')
                ->pluck('id')
                ->all();
            foreach ($matched as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        } catch (\Throwable) {
        }
        return array_values(array_unique($ids));
    }

    public static function countRealUsers(array $trafficMap): int
    {
        $probeMap = array_flip(self::ids());
        $count = 0;
        foreach ($trafficMap as $uid => $pair) {
            if (isset($probeMap[(int) $uid])) {
                continue;
            }
            $bytes = is_array($pair) ? ((int) ($pair[0] ?? 0) + (int) ($pair[1] ?? 0)) : 0;
            if ($bytes >= self::MIN_ACTIVE_REPORT_BYTES) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Record active real users from a node traffic push into the 3-minute sliding window
     * and return the resulting active real-user count.
     */
    public static function recordTrafficPush(int $nodeId, array $trafficMap): int
    {
        if ($nodeId <= 0) {
            return 0;
        }
        $probeMap = array_flip(self::ids());
        $now = time();
        $window = self::ACTIVE_WINDOW_SECONDS;
        $key = self::ACTIVE_USERS_PREFIX . $nodeId;

        try {
            $existing = Cache::get($key);
            $map = [];
            if (is_array($existing)) {
                foreach ($existing as $uid => $ts) {
                    $uid = (int) $uid;
                    if ($uid > 0 && is_int($ts) && ($now - $ts) <= $window && !isset($probeMap[$uid])) {
                        $map[$uid] = $ts;
                    }
                }
            }
            foreach ($trafficMap as $uid => $pair) {
                $uid = (int) $uid;
                if ($uid <= 0 || isset($probeMap[$uid])) {
                    continue;
                }
                $bytes = is_array($pair) ? ((int) ($pair[0] ?? 0) + (int) ($pair[1] ?? 0)) : 0;
                if ($bytes >= self::MIN_ACTIVE_REPORT_BYTES) {
                    $map[$uid] = $now;
                }
            }
            if (empty($map)) {
                Cache::forget($key);
                Cache::forget(self::LIVE_BW_PREFIX . $nodeId);
                return 0;
            }
            Cache::put($key, $map, $window);
            self::recordLiveBandwidth($nodeId, $trafficMap, $probeMap, $now, $window);
            return count($map);
        } catch (\Throwable) {
            return self::countRealUsers($trafficMap);
        }
    }

    /**
     * Record per-user live bandwidth estimates (bps) on a node within the 3-minute window.
     *
     * @param array<int|string, mixed> $trafficMap
     * @param array<int, int> $probeMap
     */
    private static function recordLiveBandwidth(int $nodeId, array $trafficMap, array $probeMap, int $now, int $window): void
    {
        $tsKey = self::LIVE_BW_TS_PREFIX . $nodeId;
        $bwKey = self::LIVE_BW_PREFIX . $nodeId;
        $meta = Cache::get($tsKey);
        $interval = self::DEFAULT_PUSH_INTERVAL_SECONDS;
        if (is_array($meta) && isset($meta['ts']) && is_int($meta['ts'])) {
            $delta = $now - $meta['ts'];
            if ($delta < 15) {
                $interval = max(10, min($window, (int) ($meta['interval'] ?? self::DEFAULT_PUSH_INTERVAL_SECONDS)));
            } elseif ($delta <= $window) {
                $interval = $delta;
            }
        }
        Cache::put($tsKey, ['ts' => $now, 'interval' => $interval], $window);

        $existing = Cache::get($bwKey);
        $bwMap = [];
        if (is_array($existing)) {
            foreach ($existing as $uid => $entry) {
                $uid = (int) $uid;
                if ($uid > 0 && is_array($entry) && !isset($probeMap[$uid]) && ($now - (int) ($entry['at'] ?? 0)) <= $window) {
                    $bwMap[$uid] = $entry;
                }
            }
        }
        foreach ($trafficMap as $uid => $pair) {
            $uid = (int) $uid;
            if ($uid <= 0 || isset($probeMap[$uid]) || !is_array($pair)) {
                continue;
            }
            $u = max(0, (int) ($pair[0] ?? 0));
            $d = max(0, (int) ($pair[1] ?? 0));
            $bytes = $u + $d;
            if ($bytes >= self::MIN_ACTIVE_REPORT_BYTES) {
                $bwMap[$uid] = [
                    'u' => $u,
                    'd' => $d,
                    'bytes' => $bytes,
                    'bps' => (int) round(($bytes * 8) / $interval),
                    'at' => $now,
                ];
            }
        }
        if (empty($bwMap)) {
            Cache::forget($bwKey);
        } else {
            Cache::put($bwKey, $bwMap, $window);
        }
    }

    /**
     * Store a 5-second real-time per-user bandwidth snapshot pushed by the node agent.
     *
     * @param array<int|string, mixed> $usersMap map of uid => [up_bps, down_bps]
     */
    public static function recordRealtimeBandwidth(int $nodeId, array $usersMap): void
    {
        if ($nodeId <= 0) {
            return;
        }
        $key = self::REALTIME_BW_PREFIX . $nodeId;
        $probeMap = array_flip(self::ids());
        $now = time();
        $map = [];
        foreach ($usersMap as $uid => $pair) {
            $uid = (int) $uid;
            if ($uid <= 0 || isset($probeMap[$uid]) || !is_array($pair)) {
                continue;
            }
            $uBps = max(0, (int) ($pair[0] ?? 0));
            $dBps = max(0, (int) ($pair[1] ?? 0));
            $bps = $uBps + $dBps;
            if ($bps > 0) {
                $map[$uid] = [
                    'u' => (int) round($uBps / 8),
                    'd' => (int) round($dBps / 8),
                    'bytes' => (int) round($bps / 8),
                    'bps' => $bps,
                    'at' => $now,
                    'realtime' => true,
                ];
            }
        }
        try {
            if (empty($map)) {
                Cache::put($key, ['_empty' => true, '_at' => $now], self::REALTIME_BW_TTL_SECONDS);
            } else {
                Cache::put($key, $map, self::REALTIME_BW_TTL_SECONDS);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Return per-user live bandwidth snapshots for a node, preferring fresh 5s real-time
     * snapshots and falling back to the 60s traffic-push window for older nodes.
     *
     * @return array<int, array{u:int,d:int,bytes:int,bps:int,at:int,realtime?:bool}>
     */
    public static function liveBandwidthForNode(int $nodeId): array
    {
        if ($nodeId <= 0) {
            return [];
        }
        try {
            $probeMap = array_flip(self::ids());
            $now = time();

            $rt = Cache::get(self::REALTIME_BW_PREFIX . $nodeId);
            if (is_array($rt)) {
                if (($rt['_empty'] ?? false) === true) {
                    if (($now - (int) ($rt['_at'] ?? 0)) <= self::REALTIME_BW_TTL_SECONDS) {
                        return [];
                    }
                } else {
                    $result = [];
                    foreach ($rt as $uid => $entry) {
                        $uid = (int) $uid;
                        if ($uid <= 0 || isset($probeMap[$uid]) || !is_array($entry)) {
                            continue;
                        }
                        $at = (int) ($entry['at'] ?? 0);
                        if (($now - $at) > self::REALTIME_BW_TTL_SECONDS) {
                            continue;
                        }
                        $result[$uid] = [
                            'u' => (int) ($entry['u'] ?? 0),
                            'd' => (int) ($entry['d'] ?? 0),
                            'bytes' => (int) ($entry['bytes'] ?? 0),
                            'bps' => (int) ($entry['bps'] ?? 0),
                            'at' => $at,
                            'realtime' => true,
                        ];
                    }
                    if (!empty($result)) {
                        return $result;
                    }
                }
            }

            $existing = Cache::get(self::LIVE_BW_PREFIX . $nodeId);
            if (!is_array($existing) || empty($existing)) {
                return [];
            }
            $window = self::ACTIVE_WINDOW_SECONDS;
            $result = [];
            foreach ($existing as $uid => $entry) {
                $uid = (int) $uid;
                if ($uid <= 0 || isset($probeMap[$uid]) || !is_array($entry)) {
                    continue;
                }
                $at = (int) ($entry['at'] ?? 0);
                if (($now - $at) > $window) {
                    continue;
                }
                $result[$uid] = [
                    'u' => (int) ($entry['u'] ?? 0),
                    'd' => (int) ($entry['d'] ?? 0),
                    'bytes' => (int) ($entry['bytes'] ?? 0),
                    'bps' => (int) ($entry['bps'] ?? 0),
                    'at' => $at,
                    'realtime' => false,
                ];
            }
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Return user IDs currently active on a node within the unified 3-minute window.
     *
     * @return list<int>
     */
    public static function activeUserIds(int $nodeId): array
    {
        if ($nodeId <= 0) {
            return [];
        }
        try {
            $existing = Cache::get(self::ACTIVE_USERS_PREFIX . $nodeId);
            if (!is_array($existing) || empty($existing)) {
                return [];
            }
            $probeMap = array_flip(self::ids());
            $now = time();
            $window = self::ACTIVE_WINDOW_SECONDS;
            $uids = [];
            foreach ($existing as $uid => $ts) {
                $uid = (int) $uid;
                if ($uid > 0 && is_int($ts) && ($now - $ts) <= $window && !isset($probeMap[$uid])) {
                    $uids[] = $uid;
                }
            }
            return $uids;
        } catch (\Throwable) {
            return [];
        }
    }

    public static function onlineCount(int $nodeId): int
    {
        return count(self::activeUserIds($nodeId));
    }
}
