<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\User;
use App\Onenew\Traffic\NodeTrafficLedger;
use App\Services\AuthService;
use App\Services\DeviceStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NodeUsersTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $admin = false, string $email = ''): User
    {
        $u = new User();
        $u->email = $email ?: Str::lower(Str::random(8)) . '@example.test';
        $u->password = password_hash('password', PASSWORD_DEFAULT);
        $u->uuid = (string) Str::uuid();
        $u->token = Str::random(32);
        $u->is_admin = $admin;
        $u->save();
        return $u;
    }

    private function headers(User $user): array
    {
        return ['Authorization' => (new AuthService($user))->generateAuthData()['auth_data']];
    }

    private function node(string $name = 'JP-AI'): Server
    {
        $n = new Server();
        $n->name = $name;
        $n->type = 'vless';
        $n->host = '1.2.3.4';
        $n->port = '443';
        $n->server_port = 443;
        $n->rate = '1';
        $n->group_ids = [1];
        $n->show = true;
        $n->onenew_identity = (string) Str::uuid();
        $n->save();
        return $n;
    }

    public function test_admin_only_access(): void
    {
        $node = $this->node();
        $regular = $this->user(false);
        $this->getJson('/api/onenew/admin/traffic/node-users?server_id=' . $node->id)->assertStatus(403);
        $this->getJson('/api/onenew/admin/traffic/node-users?server_id=' . $node->id, $this->headers($regular))->assertStatus(403);
    }

    public function test_returns_merged_online_users_and_daily_usage_breakdown(): void
    {
        $admin = $this->user(true, 'admin@example.test');
        $alice = $this->user(false, 'alice@example.test');
        $bob = $this->user(false, 'bob@example.test');
        $charlie = $this->user(false, 'charlie@example.test');
        $node = $this->node('JP-Home');

        $tz = config('app.timezone', 'UTC');
        $today = Carbon::now($tz)->startOfDay();
        $yesterday = $today->copy()->subDay();

        // Mock DeviceStateService returning alice with 2 IPs and charlie with a stale IP (charlie has no recent >=64KiB push)
        $mock = $this->mock(DeviceStateService::class);
        $mock->shouldReceive('getNodeDevices')->with($node->id)->andReturn([
            $alice->id => ['183.14.22.91', '112.96.48.10'],
            $charlie->id => ['198.51.100.7'],
        ]);

        // Record a traffic batch for alice and bob (>= 64 KiB each, so both are in the unified 3-minute active window)
        app(NodeTrafficLedger::class)->applyBatch(
            (string) Str::uuid(),
            ['id' => $node->id, 'name' => $node->name, 'rate' => 1, 'onenew_identity' => $node->onenew_identity],
            [$alice->id => [30000, 40000], $bob->id => [20000, 50000]],
            'vless',
            $today->timestamp,
            fn () => null
        );

        // Insert additional today traffic for alice (2nd rate row to test grouping) and charlie (offline / stale IP only)
        DB::table('v2_onenew_user_node_traffic')->insert([
            [
                'user_id' => $alice->id, 'server_id' => $node->id, 'node_identity' => $node->onenew_identity,
                'server_type' => 'vless', 'node_name' => $node->name, 'record_at' => $today->timestamp,
                'server_rate' => '2.00000000', 'raw_u' => 1000, 'raw_d' => 2000, 'u' => 2000, 'd' => 4000,
                'created_at' => time(), 'updated_at' => time(),
            ],
            [
                'user_id' => $charlie->id, 'server_id' => $node->id, 'node_identity' => $node->onenew_identity,
                'server_type' => 'vless', 'node_name' => $node->name, 'record_at' => $today->timestamp,
                'server_rate' => '1.00000000', 'raw_u' => 3000, 'raw_d' => 6000, 'u' => 3000, 'd' => 6000,
                'created_at' => time(), 'updated_at' => time(),
            ],
            // Yesterday traffic for charlie
            [
                'user_id' => $charlie->id, 'server_id' => $node->id, 'node_identity' => $node->onenew_identity,
                'server_type' => 'vless', 'node_name' => $node->name, 'record_at' => $yesterday->timestamp,
                'server_rate' => '1.00000000', 'raw_u' => 100, 'raw_d' => 200, 'u' => 100, 'd' => 200,
                'created_at' => time(), 'updated_at' => time(),
            ],
            // Different node_identity (old deleted node with same ID) must be excluded
            [
                'user_id' => $charlie->id, 'server_id' => $node->id, 'node_identity' => 'stale-identity',
                'server_type' => 'vless', 'node_name' => 'Old', 'record_at' => $today->timestamp,
                'server_rate' => '1.00000000', 'raw_u' => 999999, 'raw_d' => 999999, 'u' => 999999, 'd' => 999999,
                'created_at' => time(), 'updated_at' => time(),
            ],
        ]);

        // Server::$online must match the modal online count identically
        self::assertSame(2, $node->online);

        $res = $this->getJson('/api/onenew/admin/traffic/node-users?server_id=' . $node->id, $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('node.id', $node->id)
            ->assertJsonPath('node.online', 2)
            ->assertJsonPath('daily.summary.active_users', 3)
            ->assertJsonPath('daily.summary.total', 155000);

        $online = $res->json('online_users');
        self::assertCount(2, $online);
        self::assertSame($alice->id, $online[0]['user_id']);
        self::assertSame(['183.14.22.91', '112.96.48.10'], $online[0]['ips']);
        self::assertSame(2, $online[0]['device_count']);
        self::assertSame(76000, $online[0]['today_total']);

        self::assertSame($bob->id, $online[1]['user_id']);
        self::assertSame([], $online[1]['ips']);
        self::assertSame(70000, $online[1]['today_total']);

        $daily = $res->json('daily.data');
        self::assertCount(3, $daily);
        self::assertSame([$alice->id, $bob->id, $charlie->id], array_column($daily, 'user_id'));
        self::assertTrue($daily[0]['is_online']);
        self::assertTrue($daily[1]['is_online']);
        self::assertFalse($daily[2]['is_online']);

        // Query yesterday
        $this->getJson('/api/onenew/admin/traffic/node-users?server_id=' . $node->id . '&date=' . $yesterday->format('Y-m-d'), $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('daily.summary.active_users', 1)
            ->assertJsonPath('daily.summary.total', 300)
            ->assertJsonPath('daily.data.0.user_id', $charlie->id);

        Cache::forget(NodeTrafficLedger::ACTIVE_USERS_PREFIX . $node->id);
    }

    public function test_excludes_dedicated_probe_accounts_from_online_and_daily_stats(): void
    {
        $admin = $this->user(true, 'admin2@example.test');
        $probe = $this->user(false, '节点探针@qq.com');
        $pinger = $this->user(false, 'pinger@example.test');
        $real = $this->user(false, 'real@example.test');
        $node = $this->node('SG-AI');
        $today = Carbon::now(config('app.timezone', 'UTC'))->startOfDay();

        $mock = $this->mock(DeviceStateService::class);
        $mock->shouldReceive('getNodeDevices')->with($node->id)->andReturn([
            $probe->id => ['127.0.0.1'],
            $real->id => ['203.0.113.5'],
        ]);

        app(NodeTrafficLedger::class)->applyBatch(
            (string) Str::uuid(),
            ['id' => $node->id, 'name' => $node->name, 'rate' => 1, 'onenew_identity' => $node->onenew_identity],
            [$probe->id => [100000, 100000], $pinger->id => [1000, 2000], $real->id => [30000, 50000]],
            'vless',
            $today->timestamp,
            fn () => null
        );

        // Probe account and <64 KiB ping traffic are excluded from online user count; only $real counts.
        self::assertSame(1, \App\Onenew\ProbeAccount::countRealUsers([
            $probe->id => [100000, 100000],
            $pinger->id => [1000, 2000],
            $real->id => [30000, 50000],
        ]));

        $this->getJson('/api/onenew/admin/traffic/node-users?server_id=' . $node->id, $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('node.online', 1)
            ->assertJsonPath('online_users.0.user_id', $real->id)
            // $pinger still has daily traffic recorded, just not marked online
            ->assertJsonPath('daily.summary.active_users', 2)
            ->assertJsonPath('daily.data.0.user_id', $real->id)
            ->assertJsonPath('daily.data.1.user_id', $pinger->id)
            ->assertJsonPath('daily.data.1.is_online', false);

        Cache::forget(NodeTrafficLedger::ACTIVE_USERS_PREFIX . $node->id);
    }

    public function test_multi_node_detects_users_active_across_multiple_nodes(): void
    {
        $admin = $this->user(true, 'multi-admin@example.test');
        $regular = $this->user(false, 'multi-regular@example.test');
        $this->getJson('/api/onenew/admin/traffic/multi-node')->assertStatus(403);
        $this->getJson('/api/onenew/admin/traffic/multi-node', $this->headers($regular))->assertStatus(403);
        $this->app['auth']->forgetGuards();

        $n1 = $this->node('US-1');
        $n2 = $this->node('JP-1');
        $n3 = $this->node('HK-1');
        $heavy = $this->user(false, 'heavy@example.test');
        $dual = $this->user(false, 'dual@example.test');
        $single = $this->user(false, 'single@example.test');

        \App\Onenew\ProbeAccount::recordTrafficPush($n1->id, [$heavy->id => [50000, 50000], $dual->id => [50000, 50000], $single->id => [50000, 50000]]);
        \App\Onenew\ProbeAccount::recordTrafficPush($n2->id, [$heavy->id => [50000, 50000], $dual->id => [50000, 50000]]);
        \App\Onenew\ProbeAccount::recordTrafficPush($n3->id, [$heavy->id => [50000, 50000]]);

        $this->getJson('/api/onenew/admin/traffic/multi-node?min_nodes=2', $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('active_users', 3)
            ->assertJsonPath('multi_node_users', 2)
            ->assertJsonPath('data.0.user_id', $heavy->id)
            ->assertJsonPath('data.0.node_count', 3)
            ->assertJsonPath('data.1.user_id', $dual->id)
            ->assertJsonPath('data.1.node_count', 2);

        $this->getJson('/api/onenew/admin/traffic/multi-node?min_nodes=3', $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('active_users', 3)
            ->assertJsonPath('multi_node_users', 1)
            ->assertJsonPath('data.0.user_id', $heavy->id);

        foreach ([$n1, $n2, $n3] as $n) {
            Cache::forget(\App\Onenew\ProbeAccount::ACTIVE_USERS_PREFIX . $n->id);
            Cache::forget(\App\Onenew\ProbeAccount::LIVE_BW_PREFIX . $n->id);
            Cache::forget(\App\Onenew\ProbeAccount::LIVE_BW_TS_PREFIX . $n->id);
        }
    }

    public function test_top_bandwidth_returns_top_three_users_with_nodes(): void
    {
        $admin = $this->user(true, 'bw-admin@example.test');
        $regular = $this->user(false, 'bw-regular@example.test');
        $this->getJson('/api/onenew/admin/traffic/top-bandwidth')->assertStatus(403);
        $this->getJson('/api/onenew/admin/traffic/top-bandwidth', $this->headers($regular))->assertStatus(403);
        $this->app['auth']->forgetGuards();

        $n1 = $this->node('BW-US');
        $n2 = $this->node('BW-HK');
        $u1 = $this->user(false, 'top1@example.test');
        $u2 = $this->user(false, 'top2@example.test');
        $u3 = $this->user(false, 'top3@example.test');
        $u4 = $this->user(false, 'top4@example.test');

        \App\Onenew\ProbeAccount::recordTrafficPush($n1->id, [
            $u1->id => [1000000, 9000000],
            $u2->id => [500000, 4500000],
            $u3->id => [200000, 1800000],
            $u4->id => [100000, 100000],
        ]);
        \App\Onenew\ProbeAccount::recordTrafficPush($n2->id, [
            $u1->id => [500000, 2500000],
        ]);

        $this->getJson('/api/onenew/admin/traffic/top-bandwidth?limit=3', $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('active_users', 4)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.user_id', $u1->id)
            ->assertJsonPath('data.0.nodes.0.server_id', $n1->id)
            ->assertJsonPath('data.0.nodes.1.server_id', $n2->id)
            ->assertJsonPath('data.1.user_id', $u2->id)
            ->assertJsonPath('data.2.user_id', $u3->id);

        foreach ([$n1, $n2] as $n) {
            Cache::forget(\App\Onenew\ProbeAccount::ACTIVE_USERS_PREFIX . $n->id);
            Cache::forget(\App\Onenew\ProbeAccount::LIVE_BW_PREFIX . $n->id);
            Cache::forget(\App\Onenew\ProbeAccount::LIVE_BW_TS_PREFIX . $n->id);
            Cache::forget(\App\Onenew\ProbeAccount::REALTIME_BW_PREFIX . $n->id);
        }

        // Realtime 5s push from machine overrides 60s push and clears on empty flush.
        $machine = \App\Models\ServerMachine::create([
            'name' => 'RT-Machine',
            'token' => 'rt-secret-token-12345',
            'is_active' => true,
        ]);
        $n1->machine_id = $machine->id;
        $n1->save();

        $this->postJson('/api/v3/server/live-bandwidth', [
            'machine_id' => $machine->id,
            'nodes' => [['node_id' => $n1->id, 'users' => [(string) $u2->id => [100000, 9900000]]]],
        ], ['Authorization' => 'Bearer wrong-token'])->assertStatus(403);

        $this->postJson('/api/v3/server/live-bandwidth', [
            'machine_id' => $machine->id,
            'interval_sec' => 5,
            'nodes' => [['node_id' => $n1->id, 'users' => [(string) $u2->id => [100000, 9900000]]]],
        ], ['Authorization' => 'Bearer rt-secret-token-12345'])->assertOk()->assertJsonPath('accepted', true);

        $this->getJson('/api/onenew/admin/traffic/top-bandwidth?limit=3', $this->headers($admin))
            ->assertOk()
            ->assertJsonPath('realtime', true)
            ->assertJsonPath('data.0.user_id', $u2->id)
            ->assertJsonPath('data.0.total_bps', 10000000);

        $this->postJson('/api/v3/server/live-bandwidth', [
            'machine_id' => $machine->id,
            'interval_sec' => 5,
            'nodes' => [['node_id' => $n1->id, 'users' => []]],
        ], ['Authorization' => 'Bearer rt-secret-token-12345'])->assertOk();

        $this->getJson('/api/onenew/admin/traffic/top-bandwidth?limit=3', $this->headers($admin))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Cache::forget(\App\Onenew\ProbeAccount::REALTIME_BW_PREFIX . $n1->id);
    }
}
