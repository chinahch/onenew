<?php

namespace App\Onenew\Yamabiko;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class YamabikoSyncController extends Controller
{
    public function peersToml(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response('Unauthorized', 403);
        }

        $tunOverride = null;
        $node = null;
        $nodeId = (int) $request->query('node', 0);
        if ($nodeId > 0) {
            $node = DB::table('v2_onenew_yamabiko_nodes')
                ->where('id', $nodeId)
                ->where('server_id', (int) $server->id)
                ->first();
            if ($node) {
                $tunOverride = YamabikoService::nodeTunAddr($server, $node);
            }
        }
        $rendered = YamabikoService::renderPeersToml($server, null, $tunOverride, $node);
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $server->id)->update([
            'last_sync_at' => time(),
            'last_peer_count' => $rendered['active_count'],
        ]);

        return response($rendered['toml'], 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function serverInstallScript(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response('Unauthorized', 403);
        }

        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $script = YamabikoService::renderServerInstallScript($server, $panelUrl);

        return response($script, 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function nodeServerInstallScript(Request $request, int $id): Response
    {
        $resolved = $this->authenticateNode($request, $id);
        if (!$resolved) {
            return response('Unauthorized', 403);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        return response(
            YamabikoService::renderNodeServerInstallScript($resolved['server'], $resolved['node'], $panelUrl),
            200,
            ['Content-Type' => 'text/x-shellscript; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }

    public function nodeClientInstallScript(Request $request, int $id): Response
    {
        $resolved = $this->authenticateNode($request, $id);
        if (!$resolved) {
            return response('Write-Error "Unauthorized"', 403, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        return response(
            YamabikoService::renderNodeClientInstallScript($resolved['server'], $resolved['node'], $panelUrl),
            200,
            ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }

    /**
     * @return array{server: object, node: object}|null
     */
    private function authenticateNode(Request $request, int $id): ?array
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        if (!$node || !((bool) $node->enabled)) {
            return null;
        }
        $server = $this->authenticateServer($request, (int) $node->server_id);
        if (!$server) {
            return null;
        }
        return ['server' => $server, 'node' => $node];
    }

    public function clientInstallScript(Request $request, string $installToken): Response
    {
        $resolved = $this->resolveActivePeer($installToken);
        if ($resolved['error'] !== null) {
            return response('Write-Error "' . $resolved['error'] . '"', $resolved['status'], [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $script = YamabikoService::renderClientInstallScript($resolved['server'], $resolved['peer'], $panelUrl);

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function clientToml(string $installToken): Response
    {
        $resolved = $this->resolveActivePeer($installToken);
        if ($resolved['error'] !== null) {
            return response($resolved['error'], $resolved['status'], [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response(YamabikoService::renderClientToml($resolved['server'], $resolved['peer']), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function userSubscription(Request $request, string $token): Response
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/i', $token)) {
            return response('Unauthorized', 403);
        }
        $user = DB::table('v2_user')->where('token', $token)->first();
        if (!$user) {
            return response('Not found', 404);
        }
        $ua = strtolower((string) $request->userAgent());
        $userInfoHeader = YamabikoService::subscriptionUserInfoHeader($user);
        $flag = strtolower((string) $request->query('format', $request->query('flag', '')));
        if ($flag === 'yamabiko-ios' || $flag === 'yamabiko-ios-all' || $flag === 'yamabiko-ios-primary') {
            $includeAllUdp = ($flag !== 'yamabiko-ios-primary');
            $body = YamabikoService::renderUserYamabikoIosSubscription($user, $includeAllUdp);
            return response($body, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'subscription-userinfo' => $userInfoHeader,
                'profile-update-interval' => '1',
            ]);
        }
        if ($flag === 'nekobox-tsubasa' || $flag === 'nekobox-tsubasa-b64') {
            $body = YamabikoService::renderUserNekoboxTsubasaSubscription($user, $flag === 'nekobox-tsubasa-b64');
            return response($body, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'subscription-userinfo' => $userInfoHeader,
                'profile-update-interval' => '1',
            ]);
        }
        if ($flag === 'tsubasa' || $flag === 'tsubasa-b64') {
            $isV2rayN = str_contains($ua, 'v2rayn');
            $includeExtended = $isV2rayN || str_contains($ua, 'nekobox');
            $body = YamabikoService::renderUserTsubasaSubscription(
                $user,
                $flag === 'tsubasa-b64',
                $isV2rayN,        // includeFaketcp
                $isV2rayN,        // includeInfoNodes
                true,             // includeClientIp (v2rayN ignores unknown ip= param; iOS/Android/VergeTsubasa accept it)
                $includeExtended  // includeExtendedParams (paths/hop/max-rate/window/fec-target/streams)
            );
            return response($body, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'Vary' => 'User-Agent',
                'subscription-userinfo' => $userInfoHeader,
                'profile-update-interval' => '1',
            ]);
        }
        if (in_array($flag, ['mihomo', 'clash-tsubasa', 'mihomo-tsubasa', 'mihomo-alpha'], true)) {
            $subsHost = (string) $request->getHost();
            $body = YamabikoService::renderUserMihomoSubscription($user, $subsHost);
            $appName = function_exists('admin_setting') ? (trim((string) admin_setting('app_name', '')) ?: 'Yamabiko') : 'Yamabiko';
            $fileName = rawurlencode($appName . '-Tsubasa.yaml');
            return response($body, 200, [
                'Content-Type' => 'text/yaml; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'subscription-userinfo' => $userInfoHeader,
                'profile-update-interval' => '1',
                'Content-Disposition' => "attachment;filename*=UTF-8''{$fileName}",
            ]);
        }
        $asClash = str_contains($flag, 'clash') || str_contains($flag, 'mihomo') || str_contains($flag, 'stash')
            || str_contains($ua, 'clash') || str_contains($ua, 'mihomo') || str_contains($ua, 'stash');

        $body = YamabikoService::renderUserSocksSubscription($user, $asClash);
        return response($body, 200, [
            'Content-Type' => $asClash ? 'text/yaml; charset=UTF-8' : 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'subscription-userinfo' => $userInfoHeader,
            'profile-update-interval' => '1',
        ]);
    }

    public function boundUserInstallScript(Request $request, int $serverId, int $userId, string $sig): Response
    {
        $resolved = $this->resolveBoundUser($serverId, $userId, $sig);
        if ($resolved['error'] !== null) {
            return response('Write-Error "' . $resolved['error'] . '"', $resolved['status'], [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        return response(
            YamabikoService::renderBoundUserClientInstallScript($resolved['server'], $resolved['user'], $panelUrl),
            200,
            ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }

    public function boundUserToml(int $serverId, int $userId, string $sig): Response
    {
        $resolved = $this->resolveBoundUser($serverId, $userId, $sig);
        if ($resolved['error'] !== null) {
            return response($resolved['error'], $resolved['status'], [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $node = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $resolved['server']->id)
            ->where('channel', 'yamabiko')
            ->where('enabled', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->first();
        $peer = YamabikoService::buildBoundPeerObject($resolved['server'], $resolved['user'], $node);
        return response(YamabikoService::renderClientToml($resolved['server'], $peer), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @return array{server: ?object, user: ?object, error: ?string, status: int}
     */
    private function resolveBoundUser(int $serverId, int $userId, string $sig): array
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $serverId)->first();
        if (!$server || !((bool) $server->enabled)) {
            return ['server' => null, 'user' => null, 'error' => '节点不存在或已停用', 'status' => 404];
        }
        $user = DB::table('v2_user')->where('id', $userId)->first();
        if (!$user) {
            return ['server' => null, 'user' => null, 'error' => '用户不存在', 'status' => 404];
        }
        $expected = YamabikoService::userInstallSig($server, $user);
        if (!hash_equals($expected, strtolower($sig))) {
            return ['server' => null, 'user' => null, 'error' => '链接无效或已重置', 'status' => 403];
        }
        $nodes = YamabikoService::nodesForUser($user);
        $allowed = false;
        foreach ($nodes as $n) {
            if ((int) $n->server_id === $serverId && (string) $n->channel === 'yamabiko') {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return ['server' => null, 'user' => null, 'error' => '用户所在权限组未绑定此服务器', 'status' => 403];
        }
        $status = YamabikoService::userPeerStatus($user);
        if ($status === 'banned') {
            return ['server' => null, 'user' => null, 'error' => '用户已被封禁', 'status' => 403];
        }
        if ($status === 'expired') {
            return ['server' => null, 'user' => null, 'error' => '用户已过期', 'status' => 410];
        }
        if ($status === 'over_quota') {
            return ['server' => null, 'user' => null, 'error' => '用户流量已用尽', 'status' => 403];
        }
        return ['server' => $server, 'user' => $user, 'error' => null, 'status' => 200];
    }

    public function serverMasterSyncScript(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response("echo 'ERROR: Unauthorized' >&2\nexit 1\n", 403, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        return response(YamabikoService::renderServerMasterSyncScript($server, $panelUrl), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function serverSyncManifest(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response(json_encode(['ok' => false, 'nodes' => []]), 403, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $server->id)->update(['last_sync_at' => time()]);
        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        $includeBridges = ((string) $request->query('v', '') === '2');
        $nodes = YamabikoService::buildServerSyncManifest($server, $panelUrl, $includeBridges);
        if ((string) $request->query('format', '') === 'txt') {
            $lines = [];
            foreach ($nodes as $n) {
                $lines[] = $n['id'] . ' ' . $n['channel'] . ' ' . $n['sha256'];
            }
            return response(implode("\n", $lines) . ($lines ? "\n" : ''), 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        return response(json_encode(['ok' => true, 'nodes' => $nodes], JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function serverTsubasaBridgeInstallScript(Request $request, int $id, int $landingId): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response("echo 'ERROR: Unauthorized' >&2\nexit 1\n", 403, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        $bridges = YamabikoService::referencedTsubasaLandingsForServer($server);
        if (!isset($bridges[$landingId])) {
            return response("echo 'ERROR: Bridge landing not referenced by server' >&2\nexit 1\n", 404, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        return response(
            YamabikoService::renderTsubasaBridgeInstallScript($server, $landingId, $bridges[$landingId]['payload']),
            200,
            ['Content-Type' => 'text/x-shellscript; charset=UTF-8', 'Cache-Control' => 'no-store']
        );
    }

    public function nodeMeterUsers(Request $request, int $id): Response
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        if (!$node || !((bool) $node->enabled)) {
            return response(json_encode(['ok' => false, 'users' => []]), 404, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        $server = $this->authenticateServer($request, (int) $node->server_id);
        if (!$server) {
            return response(json_encode(['ok' => false, 'users' => []]), 403, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $server->id)->update(['last_sync_at' => time()]);
        $users = YamabikoService::buildNodeMeterUsers($node);
        return response(json_encode(['ok' => true, 'users' => $users], JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function nodeTrafficReport(Request $request, int $id): Response
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        if (!$node) {
            return response(json_encode(['ok' => false, 'message' => 'node not found']), 404, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        $server = $this->authenticateServer($request, (int) $node->server_id);
        if (!$server) {
            return response(json_encode(['ok' => false, 'message' => 'unauthorized']), 403, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $server->id)->update(['last_sync_at' => time()]);
        $items = $request->input('users', []);
        if (!is_array($items)) {
            return response(json_encode(['ok' => false, 'message' => 'invalid payload']), 422, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        $rawBatchId = trim((string) $request->input('batch_id', ''));
        $batchId = ($rawBatchId !== '' && preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $rawBatchId)) ? $rawBatchId : '';
        $updated = 0;
        $dedup = false;
        $maxChunk = 100 * 1024 * 1024 * 1024; // 100 GB sanity cap per single 60s report
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rawU = (int) ($item['u'] ?? 0);
            $rawD = (int) ($item['d'] ?? 0);
            if ($rawU > $maxChunk || $rawD > $maxChunk) {
                return response(json_encode(['ok' => false, 'message' => 'delta exceeds per-batch limit']), 422, [
                    'Content-Type' => 'application/json; charset=UTF-8',
                ]);
            }
        }
        $nowTs = time();
        if ($request->has('online_count') && is_numeric($request->input('online_count'))) {
            \Illuminate\Support\Facades\Cache::put('onenew:ymbk:node_online:' . $id, [
                'online_count' => max(0, (int) $request->input('online_count')),
                'updated_at' => $nowTs,
            ], 600);
        }
        $recordAt = now()->startOfDay()->timestamp;
        DB::transaction(function () use ($id, $batchId, $items, $maxChunk, $nowTs, $recordAt, &$updated, &$dedup) {
            if ($batchId !== '') {
                $exists = DB::table('v2_onenew_yamabiko_traffic_batches')
                    ->where('node_id', $id)
                    ->where('batch_id', $batchId)
                    ->exists();
                if ($exists) {
                    $dedup = true;
                    return;
                }
                try {
                    DB::table('v2_onenew_yamabiko_traffic_batches')->insert([
                        'node_id' => $id,
                        'batch_id' => $batchId,
                        'created_at' => $nowTs,
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Only treat as duplicate if the (node_id, batch_id) row genuinely exists.
                    // Any other write error (disk full, locked DB, etc.) must roll back and retry.
                    $nowExists = false;
                    try {
                        $nowExists = DB::table('v2_onenew_yamabiko_traffic_batches')
                            ->where('node_id', $id)
                            ->where('batch_id', $batchId)
                            ->exists();
                    } catch (\Throwable) {
                        throw $e;
                    }
                    if ($nowExists) {
                        $dedup = true;
                        return;
                    }
                    throw $e;
                }
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $uid = (int) ($item['user_id'] ?? 0);
                $u = max(0, min($maxChunk, (int) ($item['u'] ?? 0)));
                $d = max(0, min($maxChunk, (int) ($item['d'] ?? 0)));
                if ($uid <= 0 || ($u === 0 && $d === 0)) {
                    continue;
                }
                $affected = DB::table('v2_user')
                    ->where('id', $uid)
                    ->update([
                        'u' => DB::raw('COALESCE(u, 0) + ' . $u),
                        'd' => DB::raw('COALESCE(d, 0) + ' . $d),
                        't' => $nowTs,
                    ]);
                if ($affected > 0) {
                    $updated++;
                    $stat = DB::table('v2_stat_user')
                        ->where('user_id', $uid)
                        ->where('record_at', $recordAt)
                        ->where('record_type', 'd')
                        ->where('server_rate', 1)
                        ->first(['id']);
                    if ($stat) {
                        DB::table('v2_stat_user')->where('id', $stat->id)->update([
                            'u' => DB::raw('COALESCE(u, 0) + ' . $u),
                            'd' => DB::raw('COALESCE(d, 0) + ' . $d),
                            'updated_at' => $nowTs,
                        ]);
                    } else {
                        DB::table('v2_stat_user')->insert([
                            'user_id' => $uid,
                            'server_rate' => 1,
                            'u' => $u,
                            'd' => $d,
                            'record_type' => 'd',
                            'record_at' => $recordAt,
                            'created_at' => $nowTs,
                            'updated_at' => $nowTs,
                        ]);
                    }
                }
            }
        });
        if ($batchId !== '' && random_int(1, 100) === 1) {
            try {
                DB::table('v2_onenew_yamabiko_traffic_batches')
                    ->where('created_at', '<', $nowTs - 7 * 86400)
                    ->delete();
            } catch (\Throwable) {
            }
        }
        return response(json_encode(['ok' => true, 'updated' => $updated, 'dedup' => $dedup]), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    public function nodeLandingHealthReport(Request $request, int $id): Response
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $id)->first();
        if (!$node) {
            return response(json_encode(['ok' => false, 'message' => 'node not found']), 404, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        $server = $this->authenticateServer($request, (int) $node->server_id);
        if (!$server) {
            return response(json_encode(['ok' => false, 'message' => 'unauthorized']), 403, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        $groups = $request->input('groups');
        if (!is_array($groups) || count($groups) > 25) {
            return response(json_encode(['ok' => false, 'message' => 'invalid groups']), 422, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }
        $clean = [];
        foreach ($groups as $key => $g) {
            if (!is_string($key) || !preg_match('/^(global|rule_[0-9]{1,2})$/', $key) || !is_array($g)) {
                continue;
            }
            $active = (string) ($g['active'] ?? 'primary');
            if (!in_array($active, ['primary', 'backup', 'direct'], true)) {
                $active = 'primary';
            }
            $clean[$key] = [
                'active' => $active,
                'primary_id' => max(0, (int) ($g['primary_id'] ?? 0)),
                'backup_id' => max(0, (int) ($g['backup_id'] ?? 0)),
                'primary_ok' => array_key_exists('primary_ok', $g) && $g['primary_ok'] !== null ? (bool) $g['primary_ok'] : null,
                'primary_ms' => isset($g['primary_ms']) && is_numeric($g['primary_ms']) ? max(0, min(60000, (int) $g['primary_ms'])) : null,
                'backup_ok' => array_key_exists('backup_ok', $g) && $g['backup_ok'] !== null ? (bool) $g['backup_ok'] : null,
                'backup_ms' => isset($g['backup_ms']) && is_numeric($g['backup_ms']) ? max(0, min(60000, (int) $g['backup_ms'])) : null,
                'fail_streak' => max(0, (int) ($g['fail_streak'] ?? 0)),
                'ok_streak' => max(0, (int) ($g['ok_streak'] ?? 0)),
            ];
        }
        \Illuminate\Support\Facades\Cache::put('onenew:ymbk:landing_health:' . $id, [
            'updated_at' => now()->timestamp,
            'groups' => $clean,
        ], 86400);
        return response(json_encode(['ok' => true, 'count' => count($clean)]), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    private function authenticateServer(Request $request, int $id): ?object
    {
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $id)->first();
        if (!$server || !((bool) $server->enabled)) {
            return null;
        }
        $provided = (string) ($request->bearerToken() ?: $request->query('token', ''));
        if ($provided === '' || !hash_equals((string) $server->sync_token, $provided)) {
            return null;
        }
        return $server;
    }

    /**
     * @return array{server: ?object, peer: ?object, error: ?string, status: int}
     */
    private function resolveActivePeer(string $installToken): array
    {
        if (!preg_match('/^[a-f0-9]{32,64}$/i', $installToken)) {
            return ['server' => null, 'peer' => null, 'error' => '无效的安装链接', 'status' => 403];
        }
        $peer = DB::table('v2_onenew_yamabiko_peers')->where('install_token', $installToken)->first();
        if (!$peer) {
            return ['server' => null, 'peer' => null, 'error' => '账号不存在或链接已失效', 'status' => 404];
        }
        if (!((bool) $peer->enabled)) {
            return ['server' => null, 'peer' => null, 'error' => '该账号已被禁用', 'status' => 403];
        }
        if ($peer->expires_at !== null && (int) $peer->expires_at <= time()) {
            return ['server' => null, 'peer' => null, 'error' => '该账号已过期', 'status' => 410];
        }
        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $peer->server_id)->first();
        if (!$server || !((bool) $server->enabled)) {
            return ['server' => null, 'peer' => null, 'error' => '所属节点已停用', 'status' => 403];
        }
        return ['server' => $server, 'peer' => $peer, 'error' => null, 'status' => 200];
    }
}
