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

        $rendered = YamabikoService::renderPeersToml($server);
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

    public function kcpServerInstallScript(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response('Unauthorized', 403);
        }

        return response(YamabikoService::renderKcpServerInstallScript($server), 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function kcpClientInstallScript(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response('Write-Error "Unauthorized"', 403, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $panelUrl = YamabikoService::panelUrl($request->getSchemeAndHttpHost());
        return response(YamabikoService::renderKcpClientInstallScript($server, $panelUrl), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function kcpClientYaml(Request $request, int $id): Response
    {
        $server = $this->authenticateServer($request, $id);
        if (!$server) {
            return response('Unauthorized', 403);
        }

        return response(YamabikoService::renderKcpClientYaml($server), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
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
