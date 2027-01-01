<?php

namespace App\Onenew\Yamabiko;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class YamabikoAdminController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $now = time();
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());

        $servers = DB::table('v2_onenew_yamabiko_servers')
            ->orderBy('id')
            ->get()
            ->map(function ($s) use ($panelUrl) {
                $sid = (int) $s->id;
                $wsOnline = (bool) \Illuminate\Support\Facades\Cache::get('ymbk_ws_alive:' . $sid);
                $wantedRev = (int) \Illuminate\Support\Facades\Cache::get('onenew:ymbk:server_wanted_rev:' . $sid, 0);
                $syncStatus = \Illuminate\Support\Facades\Cache::get('onenew:ymbk:server_sync_status:' . $sid);
                $syncStatusArr = is_array($syncStatus) ? $syncStatus : [];
                return [
                    'id' => $sid,
                    'machine_id' => isset($s->machine_id) && $s->machine_id !== null ? (int) $s->machine_id : null,
                    'name' => (string) $s->name,
                    'host' => (string) $s->host,
                    'udp_port_start' => (int) $s->udp_port_start,
                    'udp_port_end' => (int) $s->udp_port_end,
                    'tcp_listen_port' => $s->tcp_listen_port !== null ? (int) $s->tcp_listen_port : null,
                    'look_mode' => (string) $s->look_mode,
                    'look_site' => (string) $s->look_site,
                    'look_name' => (string) $s->look_name,
                    'tun_addr' => (string) $s->tun_addr,
                    'hop_interval' => (string) $s->hop_interval,
                    'paths' => (int) $s->paths,
                    'streams_tcp' => (bool) $s->streams_tcp,
                    'last_sync_at' => $s->last_sync_at !== null ? (int) $s->last_sync_at : null,
                    'last_peer_count' => (int) $s->last_peer_count,
                    'ws_online' => $wsOnline,
                    'wanted_rev' => $wantedRev,
                    'applied_rev' => isset($syncStatusArr['applied_rev']) ? (int) $syncStatusArr['applied_rev'] : 0,
                    'last_sync_ms' => isset($syncStatusArr['ms']) ? (int) $syncStatusArr['ms'] : null,
                    'last_sync_ok' => array_key_exists('ok', $syncStatusArr) ? (bool) $syncStatusArr['ok'] : null,
                    'last_applied_at' => isset($syncStatusArr['at']) ? (int) $syncStatusArr['at'] : null,
                    'kcp_port' => $s->kcp_port !== null ? (int) $s->kcp_port : 40443,
                    'kcp_ipv4' => (string) ($s->kcp_ipv4 ?? ''),
                    'kcp_sni' => (string) ($s->kcp_sni ?? 'www.microsoft.com'),
                    'kcp_local_port' => (int) ($s->kcp_local_port ?? 1083),
                    'kcp_bandwidth_mbps' => (int) ($s->kcp_bandwidth_mbps ?? 250),
                    'kcp_auto_fec' => (bool) ($s->kcp_auto_fec ?? false),
                    'landing_enabled' => (bool) ($s->landing_enabled ?? false),
                    'landing_id' => $s->landing_id !== null ? (int) $s->landing_id : null,
                    'enabled' => (bool) $s->enabled,
                    'remarks' => (string) ($s->remarks ?? ''),
                    'install_command' => YamabikoService::renderServerInstallCommand($s, $panelUrl),
                ];
            })
            ->values();

        $peers = DB::table('v2_onenew_yamabiko_peers')
            ->orderBy('server_id')
            ->orderBy('id')
            ->get()
            ->map(function ($p) use ($now) {
                $expired = $p->expires_at !== null && (int) $p->expires_at <= $now;
                return [
                    'id' => (int) $p->id,
                    'server_id' => (int) $p->server_id,
                    'name' => (string) $p->name,
                    'label' => (string) ($p->label ?? ''),
                    'tunnel_ip' => (string) $p->tunnel_ip,
                    'local_socks_port' => (int) $p->local_socks_port,
                    'local_control_port' => (int) $p->local_control_port,
                    'expires_at' => $p->expires_at !== null ? (int) $p->expires_at : null,
                    'enabled' => (bool) $p->enabled,
                    'is_expired' => $expired,
                    'is_active' => YamabikoService::isPeerActive($p, $now),
                    'remarks' => (string) ($p->remarks ?? ''),
                ];
            })
            ->values();

        $groups = DB::table('v2_server_group')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($g) => ['id' => (int) $g->id, 'name' => (string) $g->name])
            ->values();

        $routes = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('v2_server_route')) {
                $routes = DB::table('v2_server_route')
                    ->orderBy('id')
                    ->get(['id', 'remarks', 'action'])
                    ->map(fn ($r) => [
                        'id' => (int) $r->id,
                        'remarks' => (string) ($r->remarks ?? ('#' . $r->id)),
                        'action' => (string) ($r->action ?? 'block'),
                    ])
                    ->values()
                    ->all();
            }
        } catch (\Throwable) {
            $routes = [];
        }
        $defaultRouteIds = YamabikoService::defaultRouteIds();

        $rawNodes = DB::table('v2_onenew_yamabiko_nodes')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
        $nodeById = [];
        foreach ($rawNodes as $rn) {
            $nodeById[(int) $rn->id] = $rn;
        }
        $nodePeerCountCache = [];
        $nodes = $rawNodes
            ->map(function ($n) use ($panelUrl, $servers, $nodeById, $now, &$nodePeerCountCache) {
                $aliasOf = isset($n->alias_of) && (int) $n->alias_of > 0 ? (int) $n->alias_of : null;
                $target = $aliasOf ? ($nodeById[$aliasOf] ?? null) : null;
                $eff = $target ?: $n;
                $srv = $servers->firstWhere('id', (int) $eff->server_id);
                $srvObj = $srv ? (object) $srv : null;
                $effId = (int) $eff->id;
                if (!array_key_exists($effId, $nodePeerCountCache)) {
                    $nodePeerCountCache[$effId] = ($srvObj && (string) $eff->channel === 'yamabiko')
                        ? YamabikoService::countActiveNodePeers($srvObj, $eff, $now)
                        : 0;
                }
                $onlineData = \Illuminate\Support\Facades\Cache::get('onenew:ymbk:node_online:' . $effId);
                $onlineUpdatedAt = is_array($onlineData) && isset($onlineData['updated_at']) ? (int) $onlineData['updated_at'] : null;
                $onlineFresh = $onlineUpdatedAt !== null && ($now - $onlineUpdatedAt) <= 180;
                $onlinePeerCount = ($onlineFresh && is_array($onlineData) && array_key_exists('online_count', $onlineData))
                    ? max(0, (int) $onlineData['online_count'])
                    : null;
                $uninstall = YamabikoService::renderNodeUninstallCommands($eff);
                $linkNode = clone $eff;
                $linkNode->name = (string) $n->name;
                return [
                    'id' => (int) $n->id,
                    'name' => (string) $n->name,
                    'alias_of' => $aliasOf,
                    'alias_target_name' => $target ? (string) $target->name : '',
                    'alias_target_enabled' => $target ? (bool) $target->enabled : null,
                    'channel' => (string) $eff->channel,
                    'server_id' => (int) $eff->server_id,
                    'server_name' => $srv ? (string) $srv['name'] : '',
                    'server_host' => $srv ? (string) $srv['host'] : '',
                    'server_machine_id' => $srv && isset($srv['machine_id']) && $srv['machine_id'] !== null ? (int) $srv['machine_id'] : null,
                    'group_ids' => YamabikoService::parseGroupIds($n->group_ids ?? null),
                    'route_ids' => YamabikoService::parseRouteIds($eff->route_ids ?? null),
                    'host' => (string) $eff->host,
                    'port' => (int) $eff->port,
                    'kcp_public_port' => isset($eff->kcp_public_port) && $eff->kcp_public_port !== null ? (int) $eff->kcp_public_port : null,
                    'kcp_ipv4' => (string) ($eff->kcp_ipv4 ?? ($srv['kcp_ipv4'] ?? '')),
                    'kcp_sni' => (string) ($eff->kcp_sni ?? ($srv['kcp_sni'] ?? 'www.microsoft.com')),
                    'kcp_bandwidth_mbps' => (!empty($eff->kcp_bandwidth_mbps) && (int) $eff->kcp_bandwidth_mbps > 0) ? (int) $eff->kcp_bandwidth_mbps : null,
                    'kcp_auto_fec' => $eff->kcp_auto_fec !== null ? (bool) $eff->kcp_auto_fec : (bool) ($srv['kcp_auto_fec'] ?? false),
                    'kcp_auto_tune' => isset($eff->kcp_auto_tune) && $eff->kcp_auto_tune !== null ? (bool) $eff->kcp_auto_tune : false,
                    'kcp_brutal_max_loss' => isset($eff->kcp_brutal_max_loss) && $eff->kcp_brutal_max_loss !== null ? (float) $eff->kcp_brutal_max_loss : 0.25,
                    'udp_port_start' => (int) ($eff->udp_port_start ?? ($srv['udp_port_start'] ?? 15300)),
                    'udp_port_end' => (int) ($eff->udp_port_end ?? ($srv['udp_port_end'] ?? 15331)),
                    'tcp_listen_port' => $eff->tcp_listen_port !== null ? (int) $eff->tcp_listen_port : ($srv['tcp_listen_port'] ?? null),
                    'look_mode' => (string) ($eff->look_mode ?? ($srv['look_mode'] ?? 'quic')),
                    'look_site' => (string) ($eff->look_site ?? ($srv['look_site'] ?? YamabikoService::DEFAULT_LOOK_SITE)),
                    'look_name' => (string) ($eff->look_name ?? ($srv['look_name'] ?? YamabikoService::DEFAULT_LOOK_NAME)),
                    'hop_interval' => (string) ($eff->hop_interval ?? ($srv['hop_interval'] ?? '3m')),
                    'paths' => (int) ($eff->paths ?? ($srv['paths'] ?? 4)),
                    'streams_tcp' => $eff->streams_tcp !== null ? (bool) $eff->streams_tcp : (bool) ($srv['streams_tcp'] ?? true),
                    'ymbk_transport' => (string) ($eff->ymbk_transport ?? 'udp'),
                    'ymbk_max_rate' => (string) ($eff->ymbk_max_rate ?? ''),
                    'ymbk_window' => (string) ($eff->ymbk_window ?? ''),
                    'ymbk_fec_target' => isset($eff->ymbk_fec_target) && $eff->ymbk_fec_target !== null ? (float) $eff->ymbk_fec_target : null,
                    'ymbk_tail_repair' => isset($eff->ymbk_tail_repair) && $eff->ymbk_tail_repair !== null ? (bool) $eff->ymbk_tail_repair : true,
                    'landing_enabled' => (bool) ($eff->landing_enabled ?? false),
                    'landing_id' => $eff->landing_id !== null ? (int) $eff->landing_id : null,
                    'landing_backup_id' => isset($eff->landing_backup_id) && $eff->landing_backup_id !== null ? (int) $eff->landing_backup_id : null,
                    'landing_rules' => YamabikoService::parseLandingRules($eff->landing_rules ?? null),
                    'landing_health' => \Illuminate\Support\Facades\Cache::get('onenew:ymbk:landing_health:' . (int) $eff->id),
                    'peer_limit' => YamabikoService::MAX_PEERS_PER_NODE,
                    'configured_peer_count' => $nodePeerCountCache[$effId],
                    'online_peer_count' => $onlinePeerCount,
                    'online_updated_at' => $onlineUpdatedAt,
                    'ip_prefer' => in_array((string) ($eff->ip_prefer ?? ''), ['v4', 'v6'], true) ? (string) $eff->ip_prefer : '',
                    'enabled' => (bool) $n->enabled,
                    'updated_ts' => $n->updated_at ? strtotime((string) $n->updated_at) : null,
                    'server_last_sync_at' => $srv && $srv['last_sync_at'] !== null ? (int) $srv['last_sync_at'] : null,
                    'server_ws_online' => $srv ? (bool) ($srv['ws_online'] ?? false) : false,
                    'server_wanted_rev' => $srv ? (int) ($srv['wanted_rev'] ?? 0) : 0,
                    'server_applied_rev' => $srv ? (int) ($srv['applied_rev'] ?? 0) : 0,
                    'server_last_sync_ms' => $srv && array_key_exists('last_sync_ms', $srv) ? $srv['last_sync_ms'] : null,
                    'server_last_sync_ok' => $srv && array_key_exists('last_sync_ok', $srv) ? $srv['last_sync_ok'] : null,
                    'sort' => (int) $n->sort,
                    'remarks' => (string) ($n->remarks ?? ''),
                    'socks_link' => YamabikoService::nodeSocksLink($linkNode),
                    'clash_yaml' => YamabikoService::nodeClashSnippet($linkNode),
                    'vps_uninstall_command' => $aliasOf ? '' : $uninstall['vps'],
                    'windows_uninstall_command' => $aliasOf ? '' : $uninstall['windows'],
                ];
            })
            ->values();

        $landings = [];
        try {
            $landingRows = DB::table(\App\Onenew\LandingLibrary\Library::TABLE)
                ->where('enabled', true)
                ->orderBy('sort')
                ->orderBy('id')
                ->get();
            foreach ($landingRows as $lr) {
                try {
                    $p = \App\Onenew\LandingLibrary\Library::payload($lr);
                    if (empty($p['variants']['singbox']) || !is_array($p['variants']['singbox'])) {
                        continue;
                    }
                    $proto = (string) ($p['variants']['singbox']['protocol'] ?? '');
                    $landings[] = [
                        'id' => (int) $lr->id,
                        'name' => (string) $lr->name,
                        'protocol' => $proto,
                    ];
                } catch (\Throwable) {
                    continue;
                }
            }
        } catch (\Throwable) {
            $landings = [];
        }

        $selfStealSites = [];
        try {
            $selfStealSites = (new \App\Onenew\SelfSteal\SelfStealService())->listActive();
        } catch (\Throwable) {
            $selfStealSites = [];
        }

        $machines = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('v2_server_machine')) {
                $machines = DB::table('v2_server_machine')
                    ->orderBy('id')
                    ->get(['id', 'name', 'is_active', 'last_seen_at'])
                    ->map(fn ($m) => [
                        'id' => (int) $m->id,
                        'name' => (string) ($m->name ?? ('#' . $m->id)),
                        'is_active' => (bool) ($m->is_active ?? false),
                        'last_seen_at' => isset($m->last_seen_at) && $m->last_seen_at !== null ? (int) $m->last_seen_at : null,
                    ])
                    ->values()
                    ->all();
            }
        } catch (\Throwable) {
            $machines = [];
        }

        return response()->json([
            'servers' => $servers,
            'machines' => $machines,
            'nodes' => $nodes,
            'groups' => $groups,
            'routes' => $routes,
            'default_route_ids' => $defaultRouteIds,
            'landings' => $landings,
            'self_steal_sites' => $selfStealSites,
            'peers' => $peers,
            'settings' => [
                'client_download_url' => (string) admin_setting('onenew_yamabiko_client_url', ''),
                'default_client_download_url' => YamabikoService::DEFAULT_CLIENT_ZIP_URL,
            ],
            'panel_url' => $panelUrl,
        ])->header('Cache-Control', 'no-store');
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_download_url' => 'nullable|string|max:500',
        ]);
        $url = trim((string) ($data['client_download_url'] ?? ''));
        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
            return response()->json(['message' => '客户端直链 URL 格式无效'], 422);
        }
        admin_setting(['onenew_yamabiko_client_url' => $url]);
        return response()->json(['ok' => true, 'client_download_url' => $url]);
    }

    public function saveServer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'machine_id' => 'nullable|integer|min:1',
            'name' => 'required|string|max:100',
            'host' => 'required|string|max:255',
            'udp_port_start' => 'required|integer|min:1|max:65535',
            'udp_port_end' => 'required|integer|min:1|max:65535',
            'tcp_listen_port' => 'nullable|integer|min:1|max:65535',
            'look_mode' => 'required|in:quic,obfs',
            'look_site' => 'nullable|string|max:255',
            'look_name' => 'nullable|string|max:255',
            'tun_addr' => 'nullable|string|max:64',
            'hop_interval' => 'nullable|string|max:16',
            'paths' => 'nullable|integer|min:1|max:8',
            'streams_tcp' => 'nullable|boolean',
            'kcp_port' => 'nullable|integer|min:1|max:65535',
            'kcp_ipv4' => 'nullable|string|max:64',
            'kcp_sni' => 'nullable|string|max:255',
            'kcp_local_port' => 'nullable|integer|min:1|max:65535',
            'kcp_bandwidth_mbps' => 'nullable|integer|min:1|max:10000',
            'kcp_auto_fec' => 'nullable|boolean',
            'kcp_auto_tune' => 'nullable|boolean',
            'kcp_brutal_max_loss' => 'nullable|numeric|min:0.05|max:0.90',
            'landing_enabled' => 'nullable|boolean',
            'landing_id' => 'nullable|integer|min:1',
            'enabled' => 'nullable|boolean',
            'remarks' => 'nullable|string|max:1000',
        ]);

        if ((int) $data['udp_port_end'] < (int) $data['udp_port_start']) {
            return response()->json(['message' => '结束端口不能小于起始端口'], 422);
        }

        if ($data['look_mode'] === 'quic') {
            $cdnErr = YamabikoService::checkSharedCdnLookSite(trim((string) ($data['look_site'] ?? '')) ?: YamabikoService::DEFAULT_LOOK_SITE);
            if ($cdnErr !== null) {
                return response()->json(['message' => $cdnErr], 422);
            }
        }

        $payload = [
            'name' => trim($data['name']),
            'host' => trim($data['host']),
            'udp_port_start' => (int) $data['udp_port_start'],
            'udp_port_end' => (int) $data['udp_port_end'],
            'tcp_listen_port' => isset($data['tcp_listen_port']) && (int) $data['tcp_listen_port'] > 0
                ? (int) $data['tcp_listen_port']
                : null,
            'look_mode' => $data['look_mode'],
            'look_site' => trim((string) ($data['look_site'] ?? '')) ?: YamabikoService::DEFAULT_LOOK_SITE,
            'look_name' => trim((string) ($data['look_name'] ?? '')) ?: YamabikoService::DEFAULT_LOOK_NAME,
            'tun_addr' => trim((string) ($data['tun_addr'] ?? '')) ?: '10.9.0.1/24',
            'hop_interval' => trim((string) ($data['hop_interval'] ?? '10m')),
            'paths' => max(1, min(8, (int) ($data['paths'] ?? 4))),
            'streams_tcp' => array_key_exists('streams_tcp', $data) ? (bool) $data['streams_tcp'] : true,
            'kcp_port' => isset($data['kcp_port']) && (int) $data['kcp_port'] > 0 ? (int) $data['kcp_port'] : 40443,
            'kcp_ipv4' => trim((string) ($data['kcp_ipv4'] ?? '')) ?: null,
            'kcp_sni' => trim((string) ($data['kcp_sni'] ?? '')) ?: 'www.microsoft.com',
            'kcp_local_port' => isset($data['kcp_local_port']) && (int) $data['kcp_local_port'] > 0 ? (int) $data['kcp_local_port'] : 1083,
            'kcp_bandwidth_mbps' => isset($data['kcp_bandwidth_mbps']) && (int) $data['kcp_bandwidth_mbps'] > 0 ? (int) $data['kcp_bandwidth_mbps'] : 60,
            'kcp_auto_fec' => array_key_exists('kcp_auto_fec', $data) ? (bool) $data['kcp_auto_fec'] : true,
            'landing_enabled' => !empty($data['landing_enabled']) && !empty($data['landing_id']),
            'landing_id' => (!empty($data['landing_enabled']) && !empty($data['landing_id'])) ? (int) $data['landing_id'] : null,
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
            'remarks' => trim((string) ($data['remarks'] ?? '')),
            'updated_at' => now(),
        ];

        $id = $data['id'] ?? null;
        if (\Illuminate\Support\Facades\Schema::hasColumn('v2_onenew_yamabiko_servers', 'machine_id')) {
            $payload['machine_id'] = !empty($data['machine_id']) ? (int) $data['machine_id'] : null;
        }
        if ($id) {
            $exists = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $id)->exists();
            if (!$exists) {
                return response()->json(['message' => '节点不存在'], 404);
            }
            DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $id)->update($payload);
        } else {
            $payload['sync_token'] = bin2hex(random_bytes(24));
            $payload['kcp_psk'] = bin2hex(random_bytes(24));
            $payload['created_at'] = now();
            $id = DB::table('v2_onenew_yamabiko_servers')->insertGetId($payload);
        }

        YamabikoService::notifyServerSync((int) $id, null, 'server_saved');

        return response()->json(['ok' => true, 'id' => (int) $id]);
    }

    public function deleteServer(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        DB::table('v2_onenew_yamabiko_peers')->where('server_id', (int) $data['id'])->delete();
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $data['id'])->delete();
        return response()->json(['ok' => true]);
    }

    public function rotateServerToken(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $data['id'])->first();
        if (!$server) {
            return response()->json(['message' => '节点不存在'], 404);
        }
        $token = bin2hex(random_bytes(24));
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $data['id'])->update([
            'sync_token' => $token,
            'updated_at' => now(),
        ]);
        return response()->json(['ok' => true]);
    }

    public function installCommand(Request $request, int $id): JsonResponse
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $id)->first();
        if (!$server) {
            return response()->json(['message' => '节点不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $masterUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/master-sync.sh?token=' . rawurlencode((string) $server->sync_token);
        return response()->json([
            'command' => 'unset HISTFILE; curl -fsSL "' . $masterUrl . '" | bash',
            'uninstall_command' => YamabikoService::renderServerUninstallCommand(),
            'sync_url' => $panelUrl . '/api/onenew/yamabiko/server/' . (int) $server->id . '/sync-manifest.json',
        ])->header('Cache-Control', 'no-store');
    }

    public function savePeer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'server_id' => 'required|integer|min:1',
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'label' => 'nullable|string|max:100',
            'tunnel_ip' => 'nullable|string|max:64',
            'local_socks_port' => 'nullable|integer|min:1|max:65535',
            'local_control_port' => 'nullable|integer|min:1|max:65535',
            'expires_at' => 'nullable|integer|min:0',
            'enabled' => 'nullable|boolean',
            'remarks' => 'nullable|string|max:500',
        ]);

        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $data['server_id'])->first();
        if (!$server) {
            return response()->json(['message' => '所属节点不存在'], 404);
        }

        $id = $data['id'] ?? null;
        $dup = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', (int) $server->id)
            ->where('name', $data['name'])
            ->when($id, fn ($q) => $q->where('id', '!=', (int) $id))
            ->exists();
        if ($dup) {
            return response()->json(['message' => '该节点下已存在同名账号'], 422);
        }

        $expiresAt = isset($data['expires_at']) && (int) $data['expires_at'] > 0
            ? (int) $data['expires_at']
            : null;

        $payload = [
            'server_id' => (int) $server->id,
            'name' => trim($data['name']),
            'label' => trim((string) ($data['label'] ?? '')),
            'local_socks_port' => max(1, min(65535, (int) ($data['local_socks_port'] ?? 1080))),
            'local_control_port' => max(1, min(65535, (int) ($data['local_control_port'] ?? 9301))),
            'expires_at' => $expiresAt,
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
            'remarks' => trim((string) ($data['remarks'] ?? '')),
            'updated_at' => now(),
        ];

        if ($id) {
            $existing = DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $id)->first();
            if (!$existing) {
                return response()->json(['message' => '账号不存在'], 404);
            }
            $payload['tunnel_ip'] = trim((string) ($data['tunnel_ip'] ?? '')) ?: (string) $existing->tunnel_ip;
            DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $id)->update($payload);
        } else {
            $payload['tunnel_ip'] = trim((string) ($data['tunnel_ip'] ?? ''))
                ?: YamabikoService::nextTunnelIp((int) $server->id, (string) $server->tun_addr);
            $payload['password'] = bin2hex(random_bytes(32));
            $payload['install_token'] = bin2hex(random_bytes(24));
            $payload['created_at'] = now();
            $id = DB::table('v2_onenew_yamabiko_peers')->insertGetId($payload);
        }

        YamabikoService::notifyServerPeers((int) $server->id);

        return response()->json(['ok' => true, 'id' => (int) $id]);
    }

    public function deletePeer(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->first();
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->delete();
        if ($peer) {
            YamabikoService::notifyServerPeers((int) $peer->server_id);
        }
        return response()->json(['ok' => true]);
    }

    public function togglePeer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'enabled' => 'required|boolean',
        ]);
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->first();
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->update([
            'enabled' => (bool) $data['enabled'],
            'updated_at' => now(),
        ]);
        if ($peer) {
            YamabikoService::notifyServerPeers((int) $peer->server_id);
        }
        return response()->json(['ok' => true]);
    }

    public function renewPeer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'days' => 'required|integer|min:1|max:3650',
        ]);
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->first();
        if (!$peer) {
            return response()->json(['message' => '账号不存在'], 404);
        }
        $base = ($peer->expires_at !== null && (int) $peer->expires_at > time())
            ? (int) $peer->expires_at
            : time();
        $next = $base + ((int) $data['days']) * 86400;
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $peer->id)->update([
            'expires_at' => $next,
            'enabled' => true,
            'updated_at' => now(),
        ]);
        YamabikoService::notifyServerPeers((int) $peer->server_id);
        return response()->json(['ok' => true, 'expires_at' => $next]);
    }

    public function rotatePeerCredentials(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->first();
        if (!$peer) {
            return response()->json(['message' => '账号不存在'], 404);
        }
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $peer->id)->update([
            'password' => bin2hex(random_bytes(32)),
            'install_token' => bin2hex(random_bytes(24)),
            'updated_at' => now(),
        ]);
        YamabikoService::notifyServerPeers((int) $peer->server_id);
        return response()->json(['ok' => true]);
    }

    public function exportPeer(Request $request, int $id): JsonResponse
    {
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('id', $id)->first();
        if (!$peer) {
            return response()->json(['message' => '账号不存在'], 404);
        }
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $peer->server_id)->first();
        if (!$server) {
            return response()->json(['message' => '所属节点不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $displayName = trim((string) ($peer->label ?? '')) !== ''
            ? trim((string) $peer->label)
            : (string) $server->name . '-' . (string) $peer->name;
        $socksPort = max(1, min(65535, (int) ($peer->local_socks_port ?? 1080)));
        $socksLink = 'socks://Og@127.0.0.1:' . $socksPort . '#' . rawurlencode($displayName);
        $yamlName = str_replace(['"', "\r", "\n"], ['\\"', '', ''], $displayName);
        $clashYaml = "- name: \"{$yamlName}\"\n  type: socks5\n  server: 127.0.0.1\n  port: {$socksPort}";

        return response()->json([
            'name' => (string) $peer->name,
            'display_name' => $displayName,
            'server_name' => (string) $server->name,
            'socks_link' => $socksLink,
            'clash_yaml' => $clashYaml,
            'tsubasa_link' => YamabikoService::renderTsubasaUri($server, $peer, $displayName, false) ?? '',
            'toml' => YamabikoService::renderClientToml($server, $peer),
            'ps_command' => YamabikoService::renderClientInstallCommand($peer, $panelUrl),
            'ps_uninstall_command' => YamabikoService::renderClientUninstallCommand($peer),
            'expires_at' => $peer->expires_at !== null ? (int) $peer->expires_at : null,
            'is_active' => YamabikoService::isPeerActive($peer),
        ])->header('Cache-Control', 'no-store');
    }

    public function saveNode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'alias_of' => 'nullable|integer|min:1',
            'name' => 'required|string|max:100',
            'channel' => 'required|in:yamabiko',
            'server_id' => 'required|integer|min:1',
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'integer|min:1',
            'route_ids' => 'nullable|array',
            'route_ids.*' => 'integer|min:1',
            'host' => 'required|string|max:255',
            'port' => 'required|integer|min:1|max:65535',
            'kcp_public_port' => 'nullable|integer|min:1|max:65535',
            'kcp_ipv4' => 'nullable|string|max:64',
            'kcp_sni' => 'nullable|string|max:255',
            'kcp_bandwidth_mbps' => 'nullable|integer|min:1|max:10000',
            'kcp_auto_fec' => 'nullable|boolean',
            'kcp_auto_tune' => 'nullable|boolean',
            'kcp_brutal_max_loss' => 'nullable|numeric|min:0.05|max:0.90',
            'udp_port_start' => 'nullable|integer|min:1|max:65535',
            'udp_port_end' => 'nullable|integer|min:1|max:65535',
            'tcp_listen_port' => 'nullable|integer|min:1|max:65535',
            'look_mode' => 'nullable|in:quic,obfs,none',
            'look_site' => 'nullable|string|max:255',
            'look_name' => 'nullable|string|max:255',
            'hop_interval' => 'nullable|string|max:32',
            'paths' => 'nullable|integer|min:1|max:8',
            'streams_tcp' => 'nullable|boolean',
            'ymbk_transport' => 'nullable|in:udp,faketcp,faketcp-auto,auto',
            'ymbk_max_rate' => 'nullable|string|max:16',
            'ymbk_window' => 'nullable|string|max:32',
            'ymbk_fec_target' => 'nullable|numeric|min:0.0001|max:0.5',
            'ymbk_tail_repair' => 'nullable|boolean',
            'landing_enabled' => 'nullable|boolean',
            'landing_id' => 'nullable|integer|min:1',
            'landing_backup_id' => 'nullable|integer|min:1',
            'landing_rules' => 'nullable|array|max:20',
            'landing_rules.*.landing_id' => 'required|integer|min:1',
            'landing_rules.*.backup_landing_id' => 'nullable|integer|min:1',
            'landing_rules.*.domains' => 'required|array|min:1|max:500',
            'landing_rules.*.domains.*' => 'required|string|max:253',
            'ip_prefer' => 'nullable|in:,v4,v6',
            'enabled' => 'nullable|boolean',
            'sort' => 'nullable|integer',
            'remarks' => 'nullable|string|max:500',
        ]);

        $aliasOf = !empty($data['alias_of']) ? (int) $data['alias_of'] : null;
        if ($aliasOf !== null) {
            if (!empty($data['id']) && (int) $data['id'] === $aliasOf) {
                return response()->json(['message' => '不能复用自身作为别名'], 422);
            }
            $target = DB::table('v2_onenew_yamabiko_nodes')->where('id', $aliasOf)->first();
            if (!$target) {
                return response()->json(['message' => '要复用的原节点不存在'], 404);
            }
            if (!empty($target->alias_of)) {
                return response()->json(['message' => '不能多层嵌套复用，请直接复用原始节点'], 422);
            }
            $id = $data['id'] ?? null;
            $aliasEnabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;
            $aliasGroups = YamabikoService::parseGroupIds($data['group_ids'] ?? []);
            if ($aliasEnabled && (bool) $target->enabled && (string) $target->channel === 'yamabiko') {
                $targetServer = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $target->server_id)->first();
                if ($targetServer) {
                    $mergedGroups = YamabikoService::parseGroupIds($target->group_ids ?? null);
                    foreach ($aliasGroups as $gid) {
                        $mergedGroups[] = $gid;
                    }
                    $otherAliases = DB::table('v2_onenew_yamabiko_nodes')
                        ->where('alias_of', $aliasOf)
                        ->where('enabled', true)
                        ->when($id, fn ($q) => $q->where('id', '!=', (int) $id))
                        ->get(['group_ids']);
                    foreach ($otherAliases as $oa) {
                        foreach (YamabikoService::parseGroupIds($oa->group_ids ?? null) as $gid) {
                            $mergedGroups[] = $gid;
                        }
                    }
                    $mergedGroups = array_values(array_unique($mergedGroups));
                    $simTarget = clone $target;
                    $simTarget->id = 0;
                    $peerTotal = YamabikoService::countActiveNodePeers($targetServer, $simTarget, null, $mergedGroups);
                    if ($peerTotal > YamabikoService::MAX_PEERS_PER_NODE) {
                        return response()->json([
                            'message' => "该节点（含复用别名）绑定的活跃用户数为 {$peerTotal}，超过 tsubasa-tun 单进程 " . YamabikoService::MAX_PEERS_PER_NODE . ' 上限，请拆分为独立节点或减少权限组',
                        ], 422);
                    }
                }
            }
            $payload = [
                'name' => trim($data['name']),
                'alias_of' => $aliasOf,
                'channel' => (string) $target->channel,
                'server_id' => (int) $target->server_id,
                'group_ids' => json_encode($aliasGroups),
                'route_ids' => null,
                'host' => (string) $target->host,
                'port' => (int) $target->port,
                'landing_enabled' => false,
                'landing_id' => null,
                'landing_backup_id' => null,
                'landing_rules' => null,
                'ip_prefer' => null,
                'enabled' => $aliasEnabled,
                'sort' => (int) ($data['sort'] ?? 0),
                'remarks' => trim((string) ($data['remarks'] ?? '')),
                'updated_at' => now(),
            ];
            if ($id) {
                $childCount = DB::table('v2_onenew_yamabiko_nodes')->where('alias_of', (int) $id)->count();
                if ($childCount > 0) {
                    return response()->json(['message' => '该节点已被其他别名复用，不能改为别名节点'], 422);
                }
                DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $id)->update($payload);
            } else {
                $payload['created_at'] = now();
                $id = DB::table('v2_onenew_yamabiko_nodes')->insertGetId($payload);
            }
            YamabikoService::notifyServerPeers((int) $target->server_id, (int) $target->id);
            return response()->json(['ok' => true, 'id' => (int) $id]);
        }

        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $data['server_id'])->first();
        if (!$server) {
            return response()->json(['message' => '绑定的服务器不存在'], 404);
        }

        $landingRules = [];
        if (!empty($data['landing_rules'])) {
            $seenDomains = [];
            foreach ($data['landing_rules'] as $idx => $rule) {
                $lid = (int) ($rule['landing_id'] ?? 0);
                $doms = [];
                foreach ((array) ($rule['domains'] ?? []) as $d) {
                    $d = strtolower(trim((string) $d));
                    if ($d === '') {
                        continue;
                    }
                    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $d)) {
                        return response()->json(['message' => '域名格式无效（请填写小写域名后缀，不含协议/端口/通配符）：' . $d], 422);
                    }
                    foreach ($seenDomains as $prev => $owner) {
                        if ($owner !== $lid && ($d === $prev || str_ends_with($d, '.' . $prev) || str_ends_with($prev, '.' . $d))) {
                            return response()->json(['message' => '不同分流规则的域名重叠：' . $d . ' / ' . $prev], 422);
                        }
                    }
                    $seenDomains[$d] = $lid;
                    $doms[$d] = $d;
                }
                if (!$doms) {
                    return response()->json(['message' => '第 ' . ($idx + 1) . ' 条分流规则缺少有效域名'], 422);
                }
                $bid = isset($rule['backup_landing_id']) && $rule['backup_landing_id'] !== null && (int) $rule['backup_landing_id'] > 0
                    ? (int) $rule['backup_landing_id']
                    : null;
                if ($bid !== null && $bid === $lid) {
                    return response()->json(['message' => '第 ' . ($idx + 1) . ' 条分流规则的备用落地不能与主落地相同'], 422);
                }
                $entry = ['landing_id' => $lid, 'domains' => array_values($doms)];
                if ($bid !== null) {
                    $entry['backup_landing_id'] = $bid;
                }
                $landingRules[] = $entry;
            }
        }

        $landingEnabled = !empty($data['landing_enabled']) && !empty($data['landing_id']);
        $landingId = $landingEnabled ? (int) $data['landing_id'] : null;
        $landingBackupId = ($landingEnabled && !empty($data['landing_backup_id']) && (int) $data['landing_backup_id'] !== $landingId)
            ? (int) $data['landing_backup_id']
            : null;

        $channel = (string) $data['channel'];
        $payload = [
            'name' => trim($data['name']),
            'alias_of' => null,
            'channel' => $channel,
            'server_id' => (int) $data['server_id'],
            'group_ids' => json_encode(YamabikoService::parseGroupIds($data['group_ids'] ?? [])),
            'host' => trim($data['host']),
            'port' => (int) $data['port'],
            'landing_enabled' => $landingEnabled,
            'landing_id' => $landingId,
            'landing_backup_id' => $landingBackupId,
            'landing_rules' => $landingRules ? json_encode($landingRules) : null,
            'ip_prefer' => in_array((string) ($data['ip_prefer'] ?? ''), ['v4', 'v6'], true) ? (string) $data['ip_prefer'] : null,
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
            'sort' => (int) ($data['sort'] ?? 0),
            'remarks' => trim((string) ($data['remarks'] ?? '')),
            'updated_at' => now(),
        ];

        if ($channel === 'kcp') {
            $pubPort = !empty($data['kcp_public_port']) ? (int) $data['kcp_public_port'] : null;
            $payload['kcp_public_port'] = $pubPort;
            $payload['kcp_listen_port'] = null;
            $payload['kcp_ipv4'] = trim((string) ($data['kcp_ipv4'] ?? '')) ?: null;
            $payload['kcp_sni'] = trim((string) ($data['kcp_sni'] ?? '')) ?: 'www.microsoft.com';
            $payload['kcp_bandwidth_mbps'] = (!empty($data['kcp_bandwidth_mbps']) && (int) $data['kcp_bandwidth_mbps'] > 0) ? (int) $data['kcp_bandwidth_mbps'] : null;
            $payload['kcp_auto_fec'] = array_key_exists('kcp_auto_fec', $data) ? (bool) $data['kcp_auto_fec'] : true;
            $payload['kcp_auto_tune'] = array_key_exists('kcp_auto_tune', $data) ? (bool) $data['kcp_auto_tune'] : false;
            $payload['kcp_brutal_max_loss'] = isset($data['kcp_brutal_max_loss']) ? round((float) $data['kcp_brutal_max_loss'], 2) : 0.25;
        } else {
            $udpStart = !empty($data['udp_port_start']) ? (int) $data['udp_port_start'] : 0;
            $udpEnd = !empty($data['udp_port_end']) ? (int) $data['udp_port_end'] : 0;
            if ($udpStart <= 0 && $udpEnd <= 0) {
                $existingRanges = $this->collectUsedPortRanges($server, !empty($data['id']) ? (int) $data['id'] : null);
                [$udpStart, $udpEnd] = $this->pickFreeUdpRange($existingRanges);
            } elseif ($udpStart > 0 && $udpEnd <= 0) {
                $udpEnd = min(65535, $udpStart + 9);
            } elseif ($udpStart <= 0 && $udpEnd > 0) {
                $udpStart = max(1, $udpEnd - 9);
            }
            if ($udpEnd < $udpStart) {
                return response()->json(['message' => 'UDP 结束端口不能小于起始端口'], 422);
            }
            $payload['udp_port_start'] = $udpStart;
            $payload['udp_port_end'] = $udpEnd;
            $payload['tcp_listen_port'] = !empty($data['tcp_listen_port']) ? (int) $data['tcp_listen_port'] : null;
            $payload['look_mode'] = (string) ($data['look_mode'] ?? ($server->look_mode ?? 'quic'));
            $payload['look_site'] = trim((string) ($data['look_site'] ?? '')) ?: (string) ($server->look_site ?? YamabikoService::DEFAULT_LOOK_SITE);
            if ($payload['look_mode'] === 'quic') {
                $cdnErr = YamabikoService::checkSharedCdnLookSite($payload['look_site']);
                if ($cdnErr !== null) {
                    return response()->json(['message' => $cdnErr], 422);
                }
            }
            $payload['look_name'] = trim((string) ($data['look_name'] ?? '')) ?: (string) ($server->look_name ?? YamabikoService::DEFAULT_LOOK_NAME);
            $payload['hop_interval'] = trim((string) ($data['hop_interval'] ?? '')) ?: (string) ($server->hop_interval ?? '3m');
            $payload['paths'] = !empty($data['paths']) ? max(1, min(8, (int) $data['paths'])) : (int) ($server->paths ?? 4);
            $payload['streams_tcp'] = array_key_exists('streams_tcp', $data) ? (bool) $data['streams_tcp'] : (bool) ($server->streams_tcp ?? true);
            $tr = (string) ($data['ymbk_transport'] ?? 'udp');
            $payload['ymbk_transport'] = in_array($tr, ['udp', 'faketcp', 'faketcp-auto', 'auto'], true) ? $tr : 'udp';
            $rate = trim((string) ($data['ymbk_max_rate'] ?? ''));
            if ($rate !== '' && ctype_digit($rate)) {
                $rate .= 'M';
            }
            $payload['ymbk_max_rate'] = ($rate !== '' && preg_match('/^[0-9]+[kmgKMG]$/', $rate)) ? $rate : null;
            $win = trim((string) ($data['ymbk_window'] ?? ''));
            $payload['ymbk_window'] = ($win !== '' && preg_match('/^[a-zA-Z0-9-]+$/', $win)) ? $win : null;
            $payload['ymbk_fec_target'] = (isset($data['ymbk_fec_target']) && $data['ymbk_fec_target'] !== '' && $data['ymbk_fec_target'] !== null)
                ? round((float) $data['ymbk_fec_target'], 4)
                : null;
            $payload['ymbk_tail_repair'] = (array_key_exists('ymbk_tail_repair', $data) && $data['ymbk_tail_repair'] !== null) ? (bool) $data['ymbk_tail_repair'] : true;
        }

        $id = $data['id'] ?? null;
        if (array_key_exists('route_ids', $data)) {
            $payload['route_ids'] = json_encode(YamabikoService::parseRouteIds($data['route_ids'] ?? []));
        } elseif (empty($id)) {
            $payload['route_ids'] = json_encode(YamabikoService::defaultRouteIds());
        }
        if ((bool) $payload['enabled'] && $channel === 'yamabiko') {
            $simNode = (object) [
                'id' => $id ? (int) $id : 0,
                'group_ids' => $payload['group_ids'],
            ];
            $peerTotal = YamabikoService::countActiveNodePeers(
                $server,
                $simNode,
                null,
                YamabikoService::parseGroupIds($data['group_ids'] ?? [])
            );
            if ($peerTotal > YamabikoService::MAX_PEERS_PER_NODE) {
                return response()->json([
                    'message' => "该节点（含复用别名）绑定的活跃用户数为 {$peerTotal}，超过 tsubasa-tun 单进程 " . YamabikoService::MAX_PEERS_PER_NODE . ' 上限，请拆分为独立节点或减少权限组',
                ], 422);
            }
        }
        $oldServerId = 0;
        $oldGroupIds = null;
        $isNew = !$id;
        if ($id) {
            $existing = DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $id)->first();
            if ($existing) {
                $oldServerId = (int) $existing->server_id;
                $oldGroupIds = (string) ($existing->group_ids ?? '');
            }
            if ($channel === 'kcp' && empty($existing->kcp_psk)) {
                $payload['kcp_psk'] = (string) ($server->kcp_psk ?: bin2hex(random_bytes(24)));
            }
            DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $id)->update($payload);
        } else {
            if ($channel === 'kcp') {
                $payload['kcp_psk'] = bin2hex(random_bytes(24));
            }
            $payload['created_at'] = now();
            $id = DB::table('v2_onenew_yamabiko_nodes')->insertGetId($payload);
        }

        $targetServerId = (int) $payload['server_id'];
        YamabikoService::notifyServerSync($targetServerId, (int) $id, 'node_saved');
        if ($oldServerId > 0 && $oldServerId !== $targetServerId) {
            YamabikoService::notifyServerSync($oldServerId, (int) $id, 'node_moved');
        }
        if ($isNew || $oldGroupIds !== (string) $payload['group_ids']) {
            YamabikoService::notifyServerPeers($targetServerId, (int) $id);
        }
        $wantedRev = (int) \Illuminate\Support\Facades\Cache::get('onenew:ymbk:server_wanted_rev:' . $targetServerId, 0);

        return response()->json(['ok' => true, 'id' => (int) $id, 'server_id' => $targetServerId, 'wanted_rev' => $wantedRev]);
    }

    public function nodeInstallCommand(Request $request, int $id): JsonResponse
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        if (!$node) {
            return response()->json(['message' => 'SOCKS 节点不存在'], 404);
        }
        if (!empty($node->alias_of)) {
            return response()->json(['message' => '该节点为别名复用节点，不会单独运行服务端，无需安装命令'], 422);
        }
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $node->server_id)->first();
        if (!$server) {
            return response()->json(['message' => '绑定的服务器不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $uninstall = YamabikoService::renderNodeUninstallCommands($node);
        return response()->json([
            'id' => (int) $node->id,
            'name' => (string) $node->name,
            'channel' => (string) $node->channel,
            'port' => (int) $node->port,
            'server_name' => (string) $server->name,
            'vps_command' => YamabikoService::renderNodeServerInstallCommand($server, $node, $panelUrl),
            'windows_command' => YamabikoService::renderNodeClientInstallCommand($server, $node, $panelUrl),
            'vps_uninstall_command' => $uninstall['vps'],
            'windows_uninstall_command' => $uninstall['windows'],
            'socks_link' => YamabikoService::nodeSocksLink($node),
            'clash_yaml' => YamabikoService::nodeClashSnippet($node),
        ])->header('Cache-Control', 'no-store');
    }

    public function deleteNode(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $id = (int) $data['id'];
        $aliases = DB::table('v2_onenew_yamabiko_nodes')->where('alias_of', $id)->pluck('name')->all();
        if (!empty($aliases)) {
            return response()->json(['message' => '请先删除复用此节点的别名：' . implode('、', $aliases)], 422);
        }
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->delete();
        if ($node) {
            if (!empty($node->alias_of)) {
                $target = DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $node->alias_of)->first();
                if ($target) {
                    YamabikoService::notifyServerPeers((int) $target->server_id, (int) $target->id);
                }
            } else {
                YamabikoService::notifyServerSync((int) $node->server_id, $id, 'node_deleted');
            }
        }
        return response()->json(['ok' => true]);
    }

    public function toggleNode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'enabled' => 'required|boolean',
        ]);
        $id = (int) $data['id'];
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->update([
            'enabled' => (bool) $data['enabled'],
            'updated_at' => now(),
        ]);
        $targetServerId = null;
        if ($node) {
            if (!empty($node->alias_of)) {
                $target = DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $node->alias_of)->first();
                if ($target) {
                    $targetServerId = (int) $target->server_id;
                    YamabikoService::notifyServerPeers($targetServerId, (int) $target->id);
                }
            } else {
                $targetServerId = (int) $node->server_id;
                YamabikoService::notifyServerSync($targetServerId, $id, 'node_toggled');
            }
        }
        $wantedRev = $targetServerId ? (int) \Illuminate\Support\Facades\Cache::get('onenew:ymbk:server_wanted_rev:' . $targetServerId, 0) : 0;
        return response()->json(['ok' => true, 'id' => $id, 'server_id' => $targetServerId, 'wanted_rev' => $wantedRev]);
    }

    public function suggestPort(int $id): JsonResponse
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $id)->first();
        if (!$server) {
            return response()->json(['message' => '服务器不存在'], 404);
        }
        $ranges = $this->collectUsedPortRanges($server);
        [$udpStart, $udpEnd] = $this->pickFreeUdpRange($ranges);
        $tcpPort = $this->pickFreeSinglePort($ranges, $udpStart);
        return response()->json([
            'server_id' => (int) $server->id,
            'host' => (string) $server->host,
            'udp_port_start' => $udpStart,
            'udp_port_end' => $udpEnd,
            'tcp_listen_port' => $tcpPort,
            'look_mode' => (string) ($server->look_mode ?? 'quic'),
            'look_site' => (string) ($server->look_site ?? YamabikoService::DEFAULT_LOOK_SITE),
            'look_name' => (string) ($server->look_name ?? YamabikoService::DEFAULT_LOOK_NAME),
        ])->header('Cache-Control', 'no-store');
    }

    public function syncServer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'all' => 'nullable|boolean',
        ]);
        $serverIds = [];
        if (!empty($data['all'])) {
            $serverIds = DB::table('v2_onenew_yamabiko_servers')
                ->where('enabled', true)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($v) => (int) $v)
                ->all();
        } else {
            if (empty($data['id'])) {
                return response()->json(['message' => '请指定要同步的服务器 ID 或开启 all'], 422);
            }
            $sid = (int) $data['id'];
            $exists = DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->exists();
            if (!$exists) {
                return response()->json(['message' => '服务器不存在'], 404);
            }
            $serverIds = [$sid];
        }
        $wantedRevs = [];
        foreach ($serverIds as $sid) {
            YamabikoService::notifyServerSync($sid, null, 'manual_sync');
            $wantedRevs[$sid] = (int) \Illuminate\Support\Facades\Cache::get('onenew:ymbk:server_wanted_rev:' . $sid, 0);
        }
        return response()->json([
            'ok' => true,
            'synced_ids' => $serverIds,
            'wanted_revs' => $wantedRevs,
        ]);
    }

    /**
     * Collect port ranges already occupied by Yamabiko nodes on this server and,
     * when linked to a unified v2_server_machine row, by Xboard/Caddy nodes on that machine.
     *
     * @return array<int, array{0:int, 1:int}>
     */
    private function collectUsedPortRanges(object $server, ?int $excludeNodeId = null): array
    {
        $existingRanges = [];
        $otherNodes = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $server->id)
            ->when($excludeNodeId !== null && $excludeNodeId > 0, fn ($q) => $q->where('id', '!=', $excludeNodeId))
            ->get(['udp_port_start', 'udp_port_end', 'kcp_public_port', 'port', 'tcp_listen_port']);
        foreach ($otherNodes as $on) {
            if (!empty($on->udp_port_start) && !empty($on->udp_port_end)) {
                $existingRanges[] = [(int) $on->udp_port_start, (int) $on->udp_port_end];
            }
            foreach (['kcp_public_port', 'port', 'tcp_listen_port'] as $pf) {
                if (!empty($on->$pf)) {
                    $existingRanges[] = [(int) $on->$pf, (int) $on->$pf];
                }
            }
        }
        $machineId = isset($server->machine_id) && $server->machine_id !== null ? (int) $server->machine_id : 0;
        if ($machineId > 0 && \Illuminate\Support\Facades\Schema::hasTable('v2_server')) {
            try {
                $xboardNodes = DB::table('v2_server')
                    ->where('machine_id', $machineId)
                    ->get(['port', 'server_port']);
                foreach ($xboardNodes as $xn) {
                    foreach (['port', 'server_port'] as $pf) {
                        $raw = trim((string) ($xn->$pf ?? ''));
                        if ($raw === '') {
                            continue;
                        }
                        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $raw, $m)) {
                            $a = (int) $m[1];
                            $b = (int) $m[2];
                            if ($a > 0 && $b > 0) {
                                $existingRanges[] = [min($a, $b), max($a, $b)];
                            }
                        } elseif (ctype_digit($raw)) {
                            $p = (int) $raw;
                            if ($p > 0 && $p <= 65535) {
                                $existingRanges[] = [$p, $p];
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignore optional cross-table inspection errors on partial schemas.
            }
        }
        return $existingRanges;
    }

    /**
     * @param array<int, array{0:int, 1:int}> $existingRanges
     * @return array{0:int, 1:int}
     */
    private function pickFreeUdpRange(array $existingRanges): array
    {
        $picked = 0;
        for ($try = 0; $try < 200; $try++) {
            $candStart = random_int(20000, 54990);
            $candEnd = $candStart + 9;
            $conflict = false;
            foreach ($existingRanges as [$rs, $re]) {
                if ($candStart <= $re && $candEnd >= $rs) {
                    $conflict = true;
                    break;
                }
            }
            if (!$conflict) {
                $picked = $candStart;
                break;
            }
        }
        if ($picked <= 0) {
            $picked = 20000;
            usort($existingRanges, fn ($a, $b) => $a[0] <=> $b[0]);
            foreach ($existingRanges as [$rs, $re]) {
                if ($picked + 9 < $rs) {
                    break;
                }
                if ($re >= $picked) {
                    $picked = $re + 1;
                }
            }
        }
        $udpStart = max(1, min(65526, $picked));
        return [$udpStart, $udpStart + 9];
    }

    /**
     * @param array<int, array{0:int, 1:int}> $existingRanges
     */
    private function pickFreeSinglePort(array $existingRanges, int $preferred = 0): int
    {
        $isFree = static function (int $p) use ($existingRanges): bool {
            if ($p < 1 || $p > 65535) {
                return false;
            }
            foreach ($existingRanges as [$rs, $re]) {
                if ($p >= $rs && $p <= $re) {
                    return false;
                }
            }
            return true;
        };
        if ($preferred > 0 && $isFree($preferred)) {
            return $preferred;
        }
        for ($try = 0; $try < 200; $try++) {
            $cand = random_int(20000, 55000);
            if ($isFree($cand)) {
                return $cand;
            }
        }
        for ($cand = 20000; $cand <= 65535; $cand++) {
            if ($isFree($cand)) {
                return $cand;
            }
        }
        return 8443;
    }

    public function reorderNodes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'required|integer|min:1',
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        DB::transaction(function () use ($ids) {
            foreach ($ids as $index => $nodeId) {
                DB::table('v2_onenew_yamabiko_nodes')
                    ->where('id', $nodeId)
                    ->update(['sort' => $index]);
            }
        });
        return response()->json(['ok' => true]);
    }

    public function userLinks(Request $request, int $userId): JsonResponse
    {
        $user = DB::table('v2_user')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['message' => '用户不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $subPath = trim((string) admin_setting('subscribe_path', 's'), '/');
        $formalSubUrl = $panelUrl . '/' . $subPath . '/' . (string) $user->token;
        $yamabikoSubUrl = $panelUrl . '/api/onenew/yamabiko/sub/' . (string) $user->token;
        $status = YamabikoService::userPeerStatus($user);

        $nodes = YamabikoService::nodesForUser($user);
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = empty($serverIds)
            ? []
            : DB::table('v2_onenew_yamabiko_servers')->whereIn('id', $serverIds)->get()->keyBy('id')->all();

        $nodeItems = [];
        $ipMapCache = [];
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $isKcp = (string) $n->channel === 'kcp';
            $effSrv = $isKcp ? $srv : YamabikoService::effectiveNodeServer($srv, $n);
            $peer = null;
            $clientIp = null;
            if (!$isKcp) {
                $isAlias = !empty($n->alias_of);
                $primaryTarget = $isAlias
                    ? DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $n->alias_of)->first()
                    : $n;
                $mapKey = $primaryTarget !== null ? ('n' . (int) $primaryTarget->id) : ('s' . (int) $srv->id);
                if (!isset($ipMapCache[$mapKey])) {
                    $ipMapCache[$mapKey] = YamabikoService::resolveNodePeerIpMap($srv, $primaryTarget);
                }
                $ipInfo = $ipMapCache[$mapKey];
                $assigned = $ipInfo['users'][(int) $user->id]
                    ?? YamabikoService::userTunnelIp((object) array_merge((array) $effSrv, ['tun_addr' => $ipInfo['tun_addr']]), (int) $user->id);
                $clientIp = explode('/', $assigned, 2)[0] . '/' . $ipInfo['mask'];
                $peer = YamabikoService::buildBoundPeerObject($effSrv, $user, $n, $clientIp);
            }
            $nodeItems[] = [
                'id' => (int) $n->id,
                'name' => (string) $n->name,
                'channel' => (string) $n->channel,
                'server_name' => (string) $srv->name,
                'host' => (string) $n->host,
                'port' => (int) $n->port,
                'socks_link' => YamabikoService::nodeSocksLink($n),
                'clash_yaml' => YamabikoService::nodeClashSnippet($n),
                'tsubasa_link' => $isKcp ? '' : (YamabikoService::renderTsubasaUri($effSrv, $peer, (string) $n->name, false, $clientIp) ?? ''),
                'install_command' => $isKcp
                    ? YamabikoService::renderNodeClientInstallCommand($srv, $n, $panelUrl)
                    : YamabikoService::renderBoundUserInstallCommand($srv, $user, $panelUrl),
                'config_content' => $isKcp
                    ? ''
                    : YamabikoService::renderClientToml($effSrv, $peer),
            ];
        }

        $rawScope = UserNodeScope::rawForUser($userId);

        return response()->json([
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'status' => $status,
                'is_active' => $status === 'active',
                'expires_at' => ($user->expired_at !== null && (int) $user->expired_at > 0) ? (int) $user->expired_at : null,
                'subscribe_url' => $formalSubUrl,
                'yamabiko_sub_url' => $yamabikoSubUrl,
                'tsubasa_sub_url' => $yamabikoSubUrl . '?format=tsubasa',
                'mihomo_sub_url' => $yamabikoSubUrl . '?format=mihomo',
                'kcp_sync_command' => '',
                'node_scope' => [
                    'enabled' => $rawScope['enabled'],
                    'caddy_count' => count($rawScope['caddy_node_ids']),
                    'yamabiko_count' => count($rawScope['yamabiko_node_ids']),
                ],
            ],
            'nodes' => $nodeItems,
        ])->header('Cache-Control', 'no-store');
    }

    public function machineDeployCommands(Request $request, int $machineId): JsonResponse
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('v2_server_machine')) {
            return response()->json(['message' => '服务器表不存在'], 404);
        }
        $machine = DB::table('v2_server_machine')->where('id', $machineId)->first();
        if (!$machine) {
            return response()->json(['message' => '服务器不存在'], 404);
        }
        $srv = \Illuminate\Support\Facades\Schema::hasColumn('v2_onenew_yamabiko_servers', 'machine_id')
            ? DB::table('v2_onenew_yamabiko_servers')->where('machine_id', $machineId)->orderBy('id')->first()
            : null;
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());

        $caddyInstallCmd = '';
        if (!empty($machine->token) && class_exists(\App\Onenew\NodeInstallCommand::class)) {
            try {
                $caddyInstallCmd = \App\Onenew\NodeInstallCommand::make($panelUrl, (string) $machine->token, (int) $machine->id);
            } catch (\Throwable) {
                $caddyInstallCmd = '';
            }
        }

        $suggestedHost = '';
        if ($srv && !empty($srv->host)) {
            $suggestedHost = (string) $srv->host;
        } elseif (\Illuminate\Support\Facades\Schema::hasTable('v2_server')) {
            try {
                $h = DB::table('v2_server')
                    ->where('machine_id', $machineId)
                    ->whereNotNull('host')
                    ->where('host', '!=', '')
                    ->orderBy('id')
                    ->value('host');
                if (is_string($h) && trim($h) !== '') {
                    $suggestedHost = trim($h);
                }
            } catch (\Throwable) {
                // Ignore optional lookup error.
            }
        }
        if ($suggestedHost === '' && !empty($machine->notes) && preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', (string) $machine->notes, $m)) {
            $suggestedHost = $m[0];
        }

        $ymbkInstallCmd = $srv ? YamabikoService::renderServerMasterInstallCommand($srv, $panelUrl) : '';
        $combinedCmd = $srv ? YamabikoService::renderCombinedInstallCommand($caddyInstallCmd, $srv, $panelUrl) : '';

        return response()->json([
            'machine_id' => (int) $machine->id,
            'machine_name' => (string) ($machine->name ?? ('#' . $machine->id)),
            'linked' => $srv !== null,
            'suggested_host' => $suggestedHost,
            'server' => $srv ? [
                'id' => (int) $srv->id,
                'name' => (string) $srv->name,
                'host' => (string) $srv->host,
                'enabled' => (bool) $srv->enabled,
                'ws_online' => (bool) \Illuminate\Support\Facades\Cache::get('ymbk_ws_alive:' . (int) $srv->id),
            ] : null,
            'combined_install_command' => $combinedCmd,
            'caddy_install_command' => $caddyInstallCmd,
            'yamabiko_install_command' => $ymbkInstallCmd,
            'caddy_uninstall_command' => YamabikoService::renderCaddyUninstallCommand(),
            'yamabiko_uninstall_command' => YamabikoService::renderServerUninstallCommand(),
        ])->header('Cache-Control', 'no-store');
    }

    public function enableMachineYamabiko(Request $request, int $machineId): JsonResponse
    {
        $data = $request->validate([
            'host' => 'required|string|max:255',
            'name' => 'nullable|string|max:100',
        ]);
        if (!\Illuminate\Support\Facades\Schema::hasTable('v2_server_machine')) {
            return response()->json(['message' => '服务器表不存在'], 404);
        }
        $machine = DB::table('v2_server_machine')->where('id', $machineId)->first();
        if (!$machine) {
            return response()->json(['message' => '服务器不存在'], 404);
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_onenew_yamabiko_servers', 'machine_id')) {
            return response()->json(['message' => '数据库尚未迁移 machine_id 字段'], 500);
        }

        $host = trim((string) $data['host']);
        $name = trim((string) ($data['name'] ?? ''));
        $existing = DB::table('v2_onenew_yamabiko_servers')->where('machine_id', $machineId)->orderBy('id')->first();
        if ($existing) {
            $update = [
                'host' => $host,
                'enabled' => true,
                'updated_at' => now(),
            ];
            if ($name !== '') {
                $update['name'] = $name;
            }
            DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $existing->id)->update($update);
            $sid = (int) $existing->id;
        } else {
            $sid = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
                'machine_id' => $machineId,
                'name' => $name !== '' ? $name : (string) ($machine->name ?? ('machine-' . $machineId)),
                'host' => $host,
                'udp_port_start' => 15300,
                'udp_port_end' => 15331,
                'tcp_listen_port' => 443,
                'look_mode' => 'quic',
                'look_site' => YamabikoService::DEFAULT_LOOK_SITE,
                'look_name' => YamabikoService::DEFAULT_LOOK_NAME,
                'tun_addr' => '10.9.0.1/24',
                'hop_interval' => '10m',
                'paths' => 4,
                'streams_tcp' => true,
                'sync_token' => bin2hex(random_bytes(24)),
                'kcp_psk' => bin2hex(random_bytes(24)),
                'enabled' => true,
                'remarks' => '统一服务器管理自动关联',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        YamabikoService::notifyServerSync($sid, null, 'server_saved');

        return $this->machineDeployCommands($request, $machineId);
    }

    public function getUserNodeScope(int $userId): JsonResponse
    {
        $user = DB::table('v2_user')->where('id', $userId)->first(['id', 'email', 'group_id']);
        if (!$user) {
            return response()->json(['message' => '用户不存在'], 404);
        }
        $gid = (int) ($user->group_id ?? 0);
        $groupName = $gid > 0
            ? (string) (DB::table('v2_server_group')->where('id', $gid)->value('name') ?? ('#' . $gid))
            : '未分配权限组';

        $scope = UserNodeScope::rawForUser($userId);

        $caddyNodes = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_server')) {
            $rows = DB::table('v2_server')
                ->orderBy('sort')
                ->orderBy('id')
                ->get(['id', 'name', 'type', 'host', 'port', 'show', 'group_ids']);
            foreach ($rows as $r) {
                $gids = YamabikoService::parseGroupIds($r->group_ids ?? null);
                $caddyNodes[] = [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'type' => (string) $r->type,
                    'host' => (string) ($r->host ?? ''),
                    'port' => (string) ($r->port ?? ''),
                    'show' => (bool) ($r->show ?? false),
                    'in_user_group' => $gid > 0 && in_array($gid, $gids, true),
                ];
            }
        }

        $yamabikoNodes = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            $srvNames = DB::table('v2_onenew_yamabiko_servers')->pluck('name', 'id')->all();
            $rows = DB::table('v2_onenew_yamabiko_nodes')
                ->orderBy('sort')
                ->orderBy('id')
                ->get(['id', 'name', 'channel', 'server_id', 'enabled', 'group_ids']);
            foreach ($rows as $r) {
                $gids = YamabikoService::parseGroupIds($r->group_ids ?? null);
                $yamabikoNodes[] = [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'channel' => (string) ($r->channel ?? 'yamabiko'),
                    'server_name' => (string) ($srvNames[(int) $r->server_id] ?? ('#' . (int) $r->server_id)),
                    'enabled' => (bool) ($r->enabled ?? false),
                    'in_user_group' => $gid > 0 && in_array($gid, $gids, true),
                ];
            }
        }

        return response()->json([
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'group_id' => $gid > 0 ? $gid : null,
                'group_name' => $groupName,
            ],
            'scope' => $scope,
            'caddy_nodes' => $caddyNodes,
            'yamabiko_nodes' => $yamabikoNodes,
        ])->header('Cache-Control', 'no-store');
    }

    public function saveUserNodeScope(Request $request, int $userId): JsonResponse
    {
        if (!DB::table('v2_user')->where('id', $userId)->exists()) {
            return response()->json(['message' => '用户不存在'], 404);
        }
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'caddy_node_ids' => 'nullable|array',
            'caddy_node_ids.*' => 'integer|min:1',
            'yamabiko_node_ids' => 'nullable|array',
            'yamabiko_node_ids.*' => 'integer|min:1',
        ]);
        $result = UserNodeScope::save(
            $userId,
            (bool) $data['enabled'],
            $data['caddy_node_ids'] ?? [],
            $data['yamabiko_node_ids'] ?? []
        );
        return response()->json([
            'ok' => true,
            'scope' => $result['scope'],
            'sync' => $result['sync'],
        ]);
    }
}
