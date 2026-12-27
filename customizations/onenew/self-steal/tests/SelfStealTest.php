<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Onenew\SelfSteal\SelfStealService;
use App\Services\AuthService;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SelfStealTest extends TestCase
{
    use RefreshDatabase;

    private function adminHeaders(): array
    {
        $u = new User();
        $u->email = 'admin-ss-' . Str::random(6) . '@example.test';
        $u->password = password_hash('password', PASSWORD_DEFAULT);
        $u->uuid = (string) Str::uuid();
        $u->token = Str::random(32);
        $u->is_admin = true;
        $u->save();
        return ['Authorization' => (new AuthService($u))->generateAuthData()['auth_data']];
    }

    private function machine(): ServerMachine
    {
        $m = new ServerMachine();
        $m->name = 'ss-node';
        $m->token = Str::random(40);
        $m->is_active = true;
        $m->onenew_identity = (string) Str::uuid();
        $m->save();
        return $m;
    }

    public function test_reality_self_steal_injects_loopback_dest_without_mutating_sni(): void
    {
        $node = new Server();
        $node->name = 'US-SelfSteal';
        $node->type = 'vless';
        $node->host = '198.51.100.10';
        $node->port = '25001';
        $node->server_port = 25001;
        $node->rate = '1';
        $node->group_ids = [1];
        $node->show = true;
        $node->protocol_settings = [
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'network' => 'tcp',
            'reality_settings' => [
                'server_name' => 'blog.example.com',
                'server_port' => 8443,
                'public_key' => 'pub',
                'private_key' => 'priv',
                'short_id' => '1234',
                'self_steal' => true,
            ],
        ];
        $node->save();

        $cfg = ServerService::buildNodeConfig($node);
        self::assertSame('blog.example.com', $cfg['tls_settings']['server_name']);
        self::assertSame('127.0.0.1:8443', $cfg['tls_settings']['dest']);

        // When self_steal is false, dest is not overridden
        $off = SelfStealService::applyRealityDest([
            'server_name' => 'addons.mozilla.org',
            'server_port' => 443,
            'self_steal' => false,
        ]);
        self::assertArrayNotHasKey('dest', $off);

        // ServerSave validation must accept reality_settings.self_steal
        $req = new \App\Http\Requests\Admin\ServerSave(['type' => 'vless']);
        $rules = $req->rules();
        self::assertArrayHasKey('protocol_settings.reality_settings.self_steal', $rules);
    }

    public function test_self_steal_agent_poll_dispatch_and_status_lifecycle(): void
    {
        $headers = $this->adminHeaders();
        $m = $this->machine();
        $mHeaders = ['Authorization' => 'Bearer ' . $m->token];

        // Agent announces capability
        $this->getJson('/api/v3/server/self-steal/poll?machine_id=' . $m->id . '&arch=amd64&installed=0&running=0&domain=&port=0&version=&assistant_version=v0.1.20', $mHeaders)
            ->assertOk()
            ->assertJsonPath('job', null);

        // Admin dispatches install job
        $jobId = $this->postJson('/api/onenew/admin/self-steal/' . $m->id, [
            'action' => 'install',
            'domain' => 'Blog.Example.COM',
            'port' => 8443,
        ], $headers)->assertOk()->assertJsonPath('state', 'pending')->assertJsonPath('domain', 'blog.example.com')->json('id');

        // Agent polls and receives leased job
        $poll = $this->getJson('/api/v3/server/self-steal/poll?machine_id=' . $m->id . '&arch=amd64&installed=0&running=0&domain=&port=0&version=&assistant_version=v0.1.20', $mHeaders)
            ->assertOk()
            ->assertJsonPath('job.id', $jobId)
            ->assertJsonPath('job.action', 'install')
            ->assertJsonPath('job.domain', 'blog.example.com')
            ->assertJsonPath('job.port', 8443);
        $lease = $poll->json('job.lease');

        // Agent reports succeeded
        $this->postJson('/api/v3/server/self-steal/' . $jobId . '/status', [
            'machine_id' => $m->id,
            'lease' => $lease,
            'state' => 'succeeded',
            'installed' => true,
            'running' => true,
            'domain' => 'blog.example.com',
            'port' => 8443,
            'version' => '2.9.1',
            'error_code' => '',
        ], $mHeaders)->assertOk();

        // Admin sees active site in both show() and index()
        $this->getJson('/api/onenew/admin/self-steal/' . $m->id, $headers)
            ->assertOk()
            ->assertJsonPath('installed', true)
            ->assertJsonPath('running', true)
            ->assertJsonPath('domain', 'blog.example.com')
            ->assertJsonPath('port', 8443);

        $this->getJson('/api/onenew/admin/self-steal', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.machine_id', $m->id)
            ->assertJsonPath('data.0.domain', 'blog.example.com')
            ->assertJsonPath('data.0.port', 8443);
    }

    public function test_server_model_persists_reality_self_steal_flag(): void
    {
        $server = new \App\Models\Server();
        $server->type = \App\Models\Server::TYPE_VLESS;
        $server->protocol_settings = [
            'tls' => 2,
            'network' => 'tcp',
            'reality_settings' => [
                'server_name' => 'blog.example.com',
                'server_port' => '8443',
                'public_key' => 'pub',
                'private_key' => 'priv',
                'short_id' => 'abcd',
                'allow_insecure' => false,
                'self_steal' => true,
            ],
        ];

        $this->assertTrue($server->protocol_settings['reality_settings']['self_steal'] ?? false);
        $applied = SelfStealService::applyRealityDest($server->protocol_settings['reality_settings']);
        $this->assertSame('127.0.0.1:8443', $applied['dest'] ?? null);
    }

    public function test_ws_early_data_query_param_is_normalized_for_node_and_singbox(): void
    {
        $raw = [
            'path' => '/25002?ed=2048',
            'headers' => ['Host' => 'cdn.example.com'],
        ];
        $nodeNet = SelfStealService::normalizeWsNetworkSettings('ws', $raw);
        $this->assertSame('/25002', $nodeNet['path']);
        $this->assertSame(2048, $nodeNet['max_early_data']);
        $this->assertSame('Sec-WebSocket-Protocol', $nodeNet['early_data_header_name']);

        $sb = SelfStealService::buildSingBoxWsTransport([
            'network' => 'ws',
            'network_settings' => $raw,
        ]);
        $this->assertSame('/25002', $sb['path']);
        $this->assertSame(2048, $sb['max_early_data']);
        $this->assertSame('Sec-WebSocket-Protocol', $sb['early_data_header_name']);
        $this->assertSame(['Host' => 'cdn.example.com'], $sb['headers']);

        $node = new \App\Models\Server([
            'name' => 'WS ED',
            'type' => \App\Models\Server::TYPE_VLESS,
            'host' => '8.138.255.100',
            'port' => '25001',
            'server_port' => 25002,
            'rate' => 1,
            'enabled' => true,
            'protocol_settings' => [
                'tls' => 1,
                'network' => 'ws',
                'tls_settings' => ['server_name' => 'cdn.example.com'],
                'network_settings' => $raw,
            ],
        ]);
        $user = new \App\Models\User(['uuid' => '11111111-1111-1111-1111-111111111111']);
        $probe = app(\App\Onenew\ProbeOutboundBuilder::class)->build($node, $user);
        $transport = $probe['outbound']['settings']['transport'] ?? [];
        $this->assertSame('/25002', $transport['path'] ?? null);
        $this->assertSame(2048, $transport['max_early_data'] ?? null);
        $this->assertSame('Sec-WebSocket-Protocol', $transport['early_data_header_name'] ?? null);
    }

    public function test_self_steal_xhttp_validation_and_lifecycle(): void
    {
        $headers = $this->adminHeaders();
        $m = $this->machine();
        $mHeaders = ['Authorization' => 'Bearer ' . $m->token];

        $this->getJson('/api/v3/server/self-steal/poll?machine_id=' . $m->id . '&arch=amd64&installed=0&running=0&domain=&port=0&version=&assistant_version=v0.1.20', $mHeaders)
            ->assertOk();

        // Reject partial pair
        $this->postJson('/api/onenew/admin/self-steal/' . $m->id, [
            'action' => 'install',
            'domain' => 'xh.example.com',
            'port' => 443,
            'xhttp_path' => '/edge',
        ], $headers)->assertStatus(422);

        // Reject invalid path and colliding port
        foreach ([
            ['/', 10088],
            ['/../secret', 10088],
            ['/bad path', 10088],
            ['/edge', 80],
            ['/edge', 443],
        ] as [$badPath, $badPort]) {
            $this->postJson('/api/onenew/admin/self-steal/' . $m->id, [
                'action' => 'install',
                'domain' => 'xh.example.com',
                'port' => 443,
                'xhttp_path' => $badPath,
                'xhttp_port' => $badPort,
            ], $headers)->assertStatus(422);
        }

        // Valid XHTTP install round-trip
        $jobId = $this->postJson('/api/onenew/admin/self-steal/' . $m->id, [
            'action' => 'install',
            'domain' => 'xh.example.com',
            'port' => 443,
            'xhttp_path' => '/edge-xh',
            'xhttp_port' => 10088,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('xhttp_path', '/edge-xh')
            ->assertJsonPath('xhttp_port', 10088)
            ->json('id');

        $poll = $this->getJson('/api/v3/server/self-steal/poll?machine_id=' . $m->id . '&arch=amd64&installed=0&running=0&domain=&port=0&version=&assistant_version=v0.1.20', $mHeaders)
            ->assertOk()
            ->assertJsonPath('job.id', $jobId)
            ->assertJsonPath('job.xhttp_path', '/edge-xh')
            ->assertJsonPath('job.xhttp_port', 10088);

        $this->postJson('/api/v3/server/self-steal/' . $jobId . '/status', [
            'machine_id' => $m->id,
            'lease' => $poll->json('job.lease'),
            'state' => 'succeeded',
            'installed' => true,
            'running' => true,
            'domain' => 'xh.example.com',
            'port' => 443,
            'xhttp_path' => '/edge-xh',
            'xhttp_port' => 10088,
            'version' => '2.9.1',
            'error_code' => '',
        ], $mHeaders)->assertOk();

        $this->getJson('/api/onenew/admin/self-steal/' . $m->id, $headers)
            ->assertOk()
            ->assertJsonPath('xhttp_path', '/edge-xh')
            ->assertJsonPath('xhttp_port', 10088);

        $this->getJson('/api/onenew/admin/self-steal', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.xhttp_path', '/edge-xh')
            ->assertJsonPath('data.0.xhttp_port', 10088);
    }
}
