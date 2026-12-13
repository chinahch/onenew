<?php

namespace App\Onenew\Traffic;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Onenew\ProbeAccount;
use App\Services\DeviceStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class NodeUsersController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'server_id' => 'required|integer|min:1',
            'date' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1|max:100000',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $node = Server::findOrFail((int) $data['server_id']);
        $tz = config('app.timezone', 'UTC');
        $today = Carbon::now($tz)->startOfDay();
        $day = isset($data['date'])
            ? Carbon::createFromFormat('Y-m-d', $data['date'], $tz)->startOfDay()
            : $today->copy();
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 50);

        $onlineMap = $this->onlineUsersForNode($node->id);
        $onlineUids = array_keys($onlineMap);

        $todayTrafficByUid = [];
        if (!empty($onlineUids)) {
            $todayQuery = $this->ledgerQuery($node, $today->timestamp)->whereIn('user_id', $onlineUids)
                ->selectRaw('user_id, COALESCE(SUM(u),0) AS u, COALESCE(SUM(d),0) AS d, COALESCE(SUM(raw_u),0) AS raw_u, COALESCE(SUM(raw_d),0) AS raw_d')
                ->groupBy('user_id')->get();
            foreach ($todayQuery as $row) {
                $todayTrafficByUid[(int) $row->user_id] = [
                    'u' => (int) $row->u,
                    'd' => (int) $row->d,
                    'total' => (int) $row->u + (int) $row->d,
                ];
            }
        }

        $onlineUserRecords = !empty($onlineUids)
            ? User::whereIn('id', $onlineUids)->pluck('email', 'id')->all()
            : [];

        $onlineUsers = [];
        foreach ($onlineMap as $uid => $ips) {
            $traffic = $todayTrafficByUid[$uid] ?? ['u' => 0, 'd' => 0, 'total' => 0];
            $onlineUsers[] = [
                'user_id' => $uid,
                'email' => $onlineUserRecords[$uid] ?? ('用户 #' . $uid),
                'ips' => $ips,
                'device_count' => count($ips),
                'today_u' => $traffic['u'],
                'today_d' => $traffic['d'],
                'today_total' => $traffic['total'],
            ];
        }
        usort($onlineUsers, fn ($a, $b) => ($b['today_total'] <=> $a['today_total']) ?: ($a['user_id'] <=> $b['user_id']));

        $dailyBase = $this->ledgerQuery($node, $day->timestamp);
        $summaryRow = (clone $dailyBase)
            ->selectRaw('COUNT(DISTINCT user_id) AS active_users, COALESCE(SUM(raw_u),0) AS raw_u, COALESCE(SUM(raw_d),0) AS raw_d, COALESCE(SUM(u),0) AS u, COALESCE(SUM(d),0) AS d')
            ->first();
        $summary = [
            'active_users' => (int) ($summaryRow->active_users ?? 0),
            'raw_u' => (int) ($summaryRow->raw_u ?? 0),
            'raw_d' => (int) ($summaryRow->raw_d ?? 0),
            'u' => (int) ($summaryRow->u ?? 0),
            'd' => (int) ($summaryRow->d ?? 0),
            'total' => (int) ($summaryRow->u ?? 0) + (int) ($summaryRow->d ?? 0),
        ];

        $grouped = (clone $dailyBase)
            ->selectRaw('user_id, COALESCE(SUM(raw_u),0) AS raw_u, COALESCE(SUM(raw_d),0) AS raw_d, COALESCE(SUM(u),0) AS u, COALESCE(SUM(d),0) AS d, COALESCE(SUM(u + d),0) AS total')
            ->groupBy('user_id');

        $dailyTotal = $summary['active_users'];
        $dailyRows = (clone $grouped)
            ->orderByDesc('total')
            ->orderBy('user_id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        $dailyUids = $dailyRows->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $dailyEmails = !empty($dailyUids)
            ? User::whereIn('id', $dailyUids)->pluck('email', 'id')->all()
            : [];

        $dailyData = $dailyRows->map(function ($row) use ($dailyEmails, $onlineMap): array {
            $uid = (int) $row->user_id;
            return [
                'user_id' => $uid,
                'email' => $dailyEmails[$uid] ?? ('用户 #' . $uid),
                'raw_u' => (int) $row->raw_u,
                'raw_d' => (int) $row->raw_d,
                'u' => (int) $row->u,
                'd' => (int) $row->d,
                'total' => (int) $row->u + (int) $row->d,
                'is_online' => array_key_exists($uid, $onlineMap),
            ];
        })->values();

        return response()->json([
            'node' => [
                'id' => (int) $node->id,
                'name' => (string) $node->name,
                'type' => (string) $node->type,
                'online' => count($onlineUsers),
            ],
            'timezone' => $tz,
            'date' => $day->format('Y-m-d'),
            'today' => $today->format('Y-m-d'),
            'online_users' => $onlineUsers,
            'daily' => [
                'date' => $day->format('Y-m-d'),
                'summary' => $summary,
                'data' => $dailyData,
                'total' => $dailyTotal,
                'current_page' => $page,
                'per_page' => $perPage,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function multiNode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'min_nodes' => 'nullable|integer|min:2|max:20',
        ]);
        $minNodes = (int) ($data['min_nodes'] ?? 2);
        $tz = config('app.timezone', 'UTC');

        $servers = Server::select(['id', 'name', 'type'])->orderBy('id')->get();
        $userNodes = [];
        $userIpSets = [];
        foreach ($servers as $server) {
            $onlineMap = $this->onlineUsersForNode((int) $server->id);
            foreach ($onlineMap as $uid => $ips) {
                $userNodes[$uid][] = [
                    'server_id' => (int) $server->id,
                    'name' => (string) $server->name,
                    'type' => (string) $server->type,
                    'ips' => $ips,
                    'device_count' => count($ips),
                ];
                if (!isset($userIpSets[$uid])) {
                    $userIpSets[$uid] = [];
                }
                foreach ($ips as $ip) {
                    $userIpSets[$uid][$ip] = true;
                }
            }
        }

        $activeUsers = count($userNodes);
        $matched = array_filter($userNodes, static fn (array $nodes): bool => count($nodes) >= $minNodes);
        $matchedIds = array_keys($matched);
        $userRecords = !empty($matchedIds)
            ? User::whereIn('id', $matchedIds)->select(['id', 'email', 'remarks'])->get()->keyBy('id')
            : collect();

        $items = [];
        foreach ($matched as $uid => $nodes) {
            $u = $userRecords->get($uid);
            $items[] = [
                'user_id' => (int) $uid,
                'email' => $u ? (string) $u->email : ('用户 #' . $uid),
                'remarks' => $u ? (string) ($u->remarks ?? '') : '',
                'node_count' => count($nodes),
                'ip_count' => count($userIpSets[$uid] ?? []),
                'nodes' => $nodes,
            ];
        }
        usort($items, static fn (array $a, array $b): int => ($b['node_count'] <=> $a['node_count']) ?: ($b['ip_count'] <=> $a['ip_count']) ?: ($a['user_id'] <=> $b['user_id']));

        return response()->json([
            'min_nodes' => $minNodes,
            'active_users' => $activeUsers,
            'multi_node_users' => count($items),
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'timezone' => $tz,
            'data' => $items,
        ])->header('Cache-Control', 'no-store');
    }

    public function topBandwidth(Request $request): JsonResponse
    {
        $data = $request->validate([
            'limit' => 'nullable|integer|min:1|max:20',
        ]);
        $limit = (int) ($data['limit'] ?? 3);

        $servers = Server::select(['id', 'name', 'type'])->orderBy('id')->get();
        $byUser = [];
        $hasRealtime = false;
        foreach ($servers as $server) {
            $bwMap = ProbeAccount::liveBandwidthForNode((int) $server->id);
            foreach ($bwMap as $uid => $entry) {
                if (!empty($entry['realtime'])) {
                    $hasRealtime = true;
                }
                if (!isset($byUser[$uid])) {
                    $byUser[$uid] = [
                        'user_id' => $uid,
                        'total_bps' => 0,
                        'total_bytes' => 0,
                        'total_u' => 0,
                        'total_d' => 0,
                        'nodes' => [],
                    ];
                }
                $byUser[$uid]['total_bps'] += $entry['bps'];
                $byUser[$uid]['total_bytes'] += $entry['bytes'];
                $byUser[$uid]['total_u'] += $entry['u'];
                $byUser[$uid]['total_d'] += $entry['d'];
                $byUser[$uid]['nodes'][] = [
                    'server_id' => (int) $server->id,
                    'name' => (string) $server->name,
                    'type' => (string) $server->type,
                    'bps' => $entry['bps'],
                    'bytes' => $entry['bytes'],
                    'u' => $entry['u'],
                    'd' => $entry['d'],
                ];
            }
        }

        $activeUsers = count($byUser);
        $list = array_values($byUser);
        usort($list, static fn (array $a, array $b): int => ($b['total_bps'] <=> $a['total_bps']) ?: ($b['total_bytes'] <=> $a['total_bytes']) ?: ($a['user_id'] <=> $b['user_id']));
        $top = array_slice($list, 0, $limit);

        $uids = array_map(static fn (array $item): int => $item['user_id'], $top);
        $users = !empty($uids)
            ? User::whereIn('id', $uids)->get(['id', 'email', 'remarks'])->keyBy('id')
            : collect();

        $items = [];
        foreach ($top as $rank => $entry) {
            $u = $users->get($entry['user_id']);
            usort($entry['nodes'], static fn (array $a, array $b): int => ($b['bps'] <=> $a['bps']) ?: ($a['server_id'] <=> $b['server_id']));
            $items[] = [
                'rank' => $rank + 1,
                'user_id' => $entry['user_id'],
                'email' => $u ? (string) $u->email : ('用户 #' . $entry['user_id']),
                'remarks' => $u ? (string) ($u->remarks ?? '') : '',
                'total_bps' => $entry['total_bps'],
                'total_bytes' => $entry['total_bytes'],
                'total_u' => $entry['total_u'],
                'total_d' => $entry['total_d'],
                'nodes' => $entry['nodes'],
            ];
        }

        return response()->json([
            'limit' => $limit,
            'realtime' => $hasRealtime,
            'window_seconds' => $hasRealtime ? ProbeAccount::REALTIME_BW_TTL_SECONDS : ProbeAccount::ACTIVE_WINDOW_SECONDS,
            'active_users' => $activeUsers,
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => $items,
        ])->header('Cache-Control', 'no-store');
    }

    public function ingestLiveBandwidth(Request $request): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 65536, 413);
        $request->validate(['machine_id' => 'required|integer|min:1']);
        $token = $request->bearerToken();
        $machine = ServerMachine::find((int) $request->input('machine_id'));
        abort_unless($token && strlen($token) <= 1024 && $machine && $machine->is_active &&
            hash_equals((string) $machine->token, $token), 403, 'Machine not found or disabled');

        $data = $request->validate([
            'interval_sec' => 'nullable|integer|min:1|max:60',
            'nodes' => 'present|array|max:100',
            'nodes.*.node_id' => 'required|integer|min:1',
            'nodes.*.users' => 'present|array|max:50',
        ]);

        $allowedNodeIds = Server::where('machine_id', $machine->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $allowedMap = array_flip($allowedNodeIds);
        $accepted = 0;

        foreach ($data['nodes'] as $nodeRow) {
            $nodeId = (int) $nodeRow['node_id'];
            if (!isset($allowedMap[$nodeId])) {
                continue;
            }
            ProbeAccount::recordRealtimeBandwidth($nodeId, is_array($nodeRow['users']) ? $nodeRow['users'] : []);
            $accepted++;
        }

        return response()->json(['accepted' => true, 'nodes' => $accepted])->header('Cache-Control', 'no-store');
    }

    private function ledgerQuery(Server $node, int $recordAt)
    {
        $query = DB::table('v2_onenew_user_node_traffic')
            ->where('server_id', $node->id)
            ->where('record_at', $recordAt);
        $probeIds = ProbeAccount::ids();
        if (!empty($probeIds)) {
            $query->whereNotIn('user_id', $probeIds);
        }
        $identity = (string) ($node->onenew_identity ?? '');
        if ($identity !== '') {
            $query->where('node_identity', $identity);
        }
        return $query;
    }

    /**
     * Return active users on this node within the unified 3-minute real-traffic window,
     * enriched with live device IPs from DeviceStateService when available.
     *
     * @return array<int, list<string>>
     */
    private function onlineUsersForNode(int $nodeId): array
    {
        $activeUids = ProbeAccount::activeUserIds($nodeId);
        if (empty($activeUids)) {
            return [];
        }

        $deviceMap = [];
        try {
            $devices = app(DeviceStateService::class)->getNodeDevices($nodeId);
            if (is_array($devices)) {
                foreach ($devices as $uid => $ips) {
                    $uid = (int) $uid;
                    if ($uid > 0 && is_array($ips) && !empty($ips)) {
                        $deviceMap[$uid] = array_values(array_unique(array_map('strval', $ips)));
                    }
                }
            }
        } catch (\Throwable) {
        }

        $map = [];
        foreach ($activeUids as $uid) {
            $map[$uid] = $deviceMap[$uid] ?? [];
        }
        return $map;
    }
}
