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
                return [
                    'id' => (int) $s->id,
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
                    'group_ids' => YamabikoService::parseGroupIds($s->group_ids ?? null),
                    'kcp_port' => $s->kcp_port !== null ? (int) $s->kcp_port : 40443,
                    'kcp_ipv4' => (string) ($s->kcp_ipv4 ?? ''),
                    'kcp_sni' => (string) ($s->kcp_sni ?? 'www.microsoft.com'),
                    'kcp_local_port' => (int) ($s->kcp_local_port ?? 1083),
                    'kcp_bandwidth_mbps' => (int) ($s->kcp_bandwidth_mbps ?? 250),
                    'kcp_auto_fec' => (bool) ($s->kcp_auto_fec ?? false),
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

        $allGroupIds = [];
        foreach ($servers as $srv) {
            foreach ($srv['group_ids'] as $gid) {
                $allGroupIds[$gid] = true;
            }
        }
        $groupUsersByGid = [];
        if (!empty($allGroupIds)) {
            $v2Users = DB::table('v2_user')
                ->whereIn('group_id', array_keys($allGroupIds))
                ->orderBy('id')
                ->get(['id', 'email', 'group_id', 'banned', 'expired_at', 'u', 'd', 'transfer_enable']);
            foreach ($v2Users as $u) {
                $gid = (int) $u->group_id;
                $status = YamabikoService::userPeerStatus($u, $now);
                $groupUsersByGid[$gid][] = [
                    'id' => (int) $u->id,
                    'peer_name' => YamabikoService::userPeerName($u),
                    'email' => (string) $u->email,
                    'group_id' => $gid,
                    'banned' => (bool) $u->banned,
                    'expires_at' => ($u->expired_at !== null && (int) $u->expired_at > 0) ? (int) $u->expired_at : null,
                    'used_bytes' => (int) ($u->u ?? 0) + (int) ($u->d ?? 0),
                    'transfer_enable' => (int) ($u->transfer_enable ?? 0),
                    'status' => $status,
                    'is_active' => $status === 'active',
                ];
            }
        }

        $serverGroupUsers = [];
        foreach ($servers as $srv) {
            $list = [];
            foreach ($srv['group_ids'] as $gid) {
                foreach ($groupUsersByGid[$gid] ?? [] as $entry) {
                    $list[] = $entry;
                }
            }
            $serverGroupUsers[(string) $srv['id']] = $list;
        }

        return response()->json([
            'servers' => $servers,
            'peers' => $peers,
            'groups' => $groups,
            'group_users' => $serverGroupUsers,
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
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'integer|min:1',
            'kcp_port' => 'nullable|integer|min:1|max:65535',
            'kcp_ipv4' => 'nullable|string|max:64',
            'kcp_sni' => 'nullable|string|max:255',
            'kcp_local_port' => 'nullable|integer|min:1|max:65535',
            'kcp_bandwidth_mbps' => 'nullable|integer|min:1|max:10000',
            'kcp_auto_fec' => 'nullable|boolean',
            'enabled' => 'nullable|boolean',
            'remarks' => 'nullable|string|max:1000',
        ]);

        if ((int) $data['udp_port_end'] < (int) $data['udp_port_start']) {
            return response()->json(['message' => '结束端口不能小于起始端口'], 422);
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
            'look_site' => trim((string) ($data['look_site'] ?? '')) ?: 'www.cloudflare.com:443',
            'look_name' => trim((string) ($data['look_name'] ?? '')) ?: 'www.cloudflare.com',
            'tun_addr' => trim((string) ($data['tun_addr'] ?? '')) ?: '10.9.0.1/24',
            'hop_interval' => trim((string) ($data['hop_interval'] ?? '10m')),
            'paths' => max(1, min(8, (int) ($data['paths'] ?? 4))),
            'streams_tcp' => array_key_exists('streams_tcp', $data) ? (bool) $data['streams_tcp'] : true,
            'group_ids' => json_encode(YamabikoService::parseGroupIds($data['group_ids'] ?? [])),
            'kcp_port' => isset($data['kcp_port']) && (int) $data['kcp_port'] > 0 ? (int) $data['kcp_port'] : 40443,
            'kcp_ipv4' => trim((string) ($data['kcp_ipv4'] ?? '')) ?: null,
            'kcp_sni' => trim((string) ($data['kcp_sni'] ?? '')) ?: 'www.microsoft.com',
            'kcp_local_port' => isset($data['kcp_local_port']) && (int) $data['kcp_local_port'] > 0 ? (int) $data['kcp_local_port'] : 1083,
            'kcp_bandwidth_mbps' => isset($data['kcp_bandwidth_mbps']) && (int) $data['kcp_bandwidth_mbps'] > 0 ? (int) $data['kcp_bandwidth_mbps'] : 250,
            'kcp_auto_fec' => array_key_exists('kcp_auto_fec', $data) ? (bool) $data['kcp_auto_fec'] : false,
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
            'remarks' => trim((string) ($data['remarks'] ?? '')),
            'updated_at' => now(),
        ];

        $id = $data['id'] ?? null;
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
        return response()->json([
            'command' => YamabikoService::renderServerInstallCommand($server, $panelUrl),
            'uninstall_command' => YamabikoService::renderServerUninstallCommand(),
            'sync_url' => $panelUrl . '/api/onenew/yamabiko/server/' . (int) $server->id . '/peers.toml',
        ])->header('Cache-Control', 'no-store');
    }

    public function kcpExport(Request $request, int $id): JsonResponse
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $id)->first();
        if (!$server) {
            return response()->json(['message' => '节点不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $host = YamabikoService::kcpListenHost($server);
        $port = YamabikoService::kcpPort($server);
        $localPort = max(1, min(65535, (int) ($server->kcp_local_port ?? 1083)));
        $displayName = trim((string) $server->name) . '-KCP';
        $socksLink = 'socks://Og@127.0.0.1:' . $localPort . '#' . rawurlencode($displayName);
        $yamlName = str_replace(['"', "\r", "\n"], ['\\"', '', ''], $displayName);
        $clashYaml = "- name: \"{$yamlName}\"\n  type: socks5\n  server: 127.0.0.1\n  port: {$localPort}";

        return response()->json([
            'name' => (string) $server->name,
            'kcp_listen' => "{$host}:{$port}",
            'server_command' => YamabikoService::renderKcpServerInstallCommand($server, $panelUrl),
            'server_uninstall_command' => YamabikoService::renderKcpServerUninstallCommand(),
            'client_command' => YamabikoService::renderKcpClientInstallCommand($server, $panelUrl),
            'client_uninstall_command' => YamabikoService::renderKcpClientUninstallCommand($server),
            'client_yaml' => YamabikoService::renderKcpClientYaml($server),
            'socks_link' => $socksLink,
            'clash_yaml' => $clashYaml,
            'is_ipv6_host' => str_contains($host, ':'),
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

        return response()->json(['ok' => true, 'id' => (int) $id]);
    }

    public function deletePeer(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->delete();
        return response()->json(['ok' => true]);
    }

    public function togglePeer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'enabled' => 'required|boolean',
        ]);
        DB::table('v2_onenew_yamabiko_peers')->where('id', (int) $data['id'])->update([
            'enabled' => (bool) $data['enabled'],
            'updated_at' => now(),
        ]);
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
            'toml' => YamabikoService::renderClientToml($server, $peer),
            'ps_command' => YamabikoService::renderClientInstallCommand($peer, $panelUrl),
            'ps_uninstall_command' => YamabikoService::renderClientUninstallCommand($peer),
            'expires_at' => $peer->expires_at !== null ? (int) $peer->expires_at : null,
            'is_active' => YamabikoService::isPeerActive($peer),
        ])->header('Cache-Control', 'no-store');
    }

    public function exportBoundUser(Request $request, int $serverId, int $userId): JsonResponse
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $serverId)->first();
        if (!$server) {
            return response()->json(['message' => '节点不存在'], 404);
        }
        $user = DB::table('v2_user')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['message' => '用户不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $peer = YamabikoService::buildBoundPeerObject($server, $user);
        $displayName = trim((string) $server->name);
        $socksLink = 'socks://Og@127.0.0.1:' . (int) $peer->local_socks_port . '#' . rawurlencode($displayName);
        $yamlName = str_replace(['"', "\r", "\n"], ['\\"', '', ''], $displayName);
        $clashYaml = "- name: \"{$yamlName}\"\n  type: socks5\n  server: 127.0.0.1\n  port: " . (int) $peer->local_socks_port;
        $status = YamabikoService::userPeerStatus($user);

        return response()->json([
            'name' => $peer->name,
            'email' => (string) $user->email,
            'server_name' => (string) $server->name,
            'status' => $status,
            'is_active' => $status === 'active',
            'expires_at' => $peer->expires_at,
            'socks_link' => $socksLink,
            'clash_yaml' => $clashYaml,
            'toml' => YamabikoService::renderClientToml($server, $peer),
            'ps_command' => YamabikoService::renderBoundUserInstallCommand($server, $user, $panelUrl),
            'ps_uninstall_command' => YamabikoService::renderClientUninstallCommand($peer),
        ])->header('Cache-Control', 'no-store');
    }

    public function userLinks(Request $request, int $userId): JsonResponse
    {
        $user = DB::table('v2_user')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['message' => '用户不存在'], 404);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $gid = (int) ($user->group_id ?? 0);
        $status = YamabikoService::userPeerStatus($user);
        $subPath = trim((string) admin_setting('subscribe_path', 's'), '/');
        $subscribeUrl = $panelUrl . '/' . $subPath . '/' . (string) $user->token;

        $servers = DB::table('v2_onenew_yamabiko_servers')
            ->where('enabled', true)
            ->orderBy('id')
            ->get();

        $matched = [];
        foreach ($servers as $server) {
            $gids = YamabikoService::parseGroupIds($server->group_ids ?? null);
            if ($gid <= 0 || !in_array($gid, $gids, true)) {
                continue;
            }
            $peer = YamabikoService::buildBoundPeerObject($server, $user);
            $ymbkName = trim((string) $server->name);
            $kcpName = $ymbkName . '-KCP';
            $kcpPort = max(1, min(65535, (int) ($server->kcp_local_port ?? 1083)));
            $matched[] = [
                'server_id' => (int) $server->id,
                'server_name' => $ymbkName,
                'host' => (string) $server->host,
                'yamabiko' => [
                    'socks_link' => 'socks://Og@127.0.0.1:' . (int) $peer->local_socks_port . '#' . rawurlencode($ymbkName),
                    'ps_command' => YamabikoService::renderBoundUserInstallCommand($server, $user, $panelUrl),
                    'toml' => YamabikoService::renderClientToml($server, $peer),
                ],
                'kcp' => [
                    'socks_link' => 'socks://Og@127.0.0.1:' . $kcpPort . '#' . rawurlencode($kcpName),
                    'client_command' => YamabikoService::renderKcpClientInstallCommand($server, $panelUrl),
                ],
            ];
        }

        return response()->json([
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'group_id' => $gid,
                'subscribe_url' => $subscribeUrl,
                'status' => $status,
                'is_active' => $status === 'active',
                'expires_at' => ($user->expired_at !== null && (int) $user->expired_at > 0) ? (int) $user->expired_at : null,
            ],
            'servers' => $matched,
        ])->header('Cache-Control', 'no-store');
    }
}
