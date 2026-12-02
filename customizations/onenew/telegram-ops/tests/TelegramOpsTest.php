<?php

namespace Tests\Feature\Onenew;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\Setting;
use App\Models\User;
use App\Onenew\ProbeStore;
use App\Onenew\TelegramOps\TelegramOpsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TelegramOpsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('onenew.health_store', 'array');
        admin_setting([
            'telegram_bot_enable' => 1,
            'telegram_bot_token' => 'test-bot-token-123',
        ]);
    }

    private function makeAdmin(int $tgId = 100001): User
    {
        return User::create([
            'email' => 'admin@example.com',
            'password' => bcrypt('secret'),
            'token' => Str::random(32),
            'uuid' => (string) Str::uuid(),
            'is_admin' => 1,
            'telegram_id' => $tgId,
        ]);
    }

    private function makeUser(string $email = 'member@example.com', int $balance = 500): User
    {
        return User::create([
            'email' => $email,
            'password' => bcrypt('secret'),
            'token' => Str::random(32),
            'uuid' => (string) Str::uuid(),
            'is_admin' => 0,
            'balance' => $balance,
        ]);
    }

    public function test_energy_request_notifies_admin_and_inline_callback_approves_atomically(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200)]);

        $admin = $this->makeAdmin(100001);
        $user = $this->makeUser('buyer@example.com', 500);

        $id = (string) Str::uuid();
        DB::table('onenew_energy_requests')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'request_hash' => hash('sha256', str_repeat('a', 32)),
            'amount_cents' => 2500,
            'status' => 'pending',
            'created_at' => time(),
            'note' => '',
        ]);
        $row = DB::table('onenew_energy_requests')->where('id', $id)->first();

        TelegramOpsService::notifyEnergyCreated($row, $user);

        Http::assertSent(function ($request) use ($id) {
            return str_contains($request->url(), '/sendMessage')
                && ($request['chat_id'] ?? null) === 100001
                && str_contains((string) ($request['text'] ?? ''), 'buyer@example.com')
                && ($request['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'en:a:' . $id;
        });

        // Non-admin callback must be rejected without mutating balance
        $handled = TelegramOpsService::handleCallbackQuery([
            'id' => 'cb-denied',
            'from' => ['id' => 999999],
            'data' => 'en:a:' . $id,
            'message' => ['chat' => ['id' => 999999], 'message_id' => 77],
        ]);
        $this->assertTrue($handled);
        $this->assertSame(500, (int) $user->fresh()->balance);
        $this->assertSame('pending', DB::table('onenew_energy_requests')->where('id', $id)->value('status'));

        // Admin callback approves and credits balance
        $handled = TelegramOpsService::handleCallbackQuery([
            'id' => 'cb-ok',
            'from' => ['id' => $admin->telegram_id],
            'data' => 'en:a:' . $id,
            'message' => ['chat' => ['id' => $admin->telegram_id], 'message_id' => 77],
        ]);
        $this->assertTrue($handled);
        $this->assertSame(3000, (int) $user->fresh()->balance);
        $this->assertSame('approved', DB::table('onenew_energy_requests')->where('id', $id)->value('status'));
        $this->assertSame($admin->id, (int) DB::table('onenew_energy_requests')->where('id', $id)->value('reviewer_id'));

        Http::assertSent(fn ($r) => str_contains($r->url(), '/editMessageText') && str_contains((string) ($r['text'] ?? ''), '已通过'));
    }

    public function test_health_alerts_debounce_node_faults_and_notify_recovery(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);

        $this->makeAdmin(200002);
        $machine = ServerMachine::create([
            'name' => 'HK-Edge',
            'token' => Str::random(32),
            'is_active' => true,
            'last_seen_at' => now()->timestamp - 600,
        ]);
        $server = Server::create([
            'name' => 'HK-VLESS',
            'type' => Server::TYPE_VLESS,
            'host' => '1.2.3.4',
            'port' => '443',
            'server_port' => 443,
            'rate' => 1,
            'show' => true,
            'enabled' => true,
            'machine_id' => $machine->id,
            'protocol_settings' => ['tls' => 2, 'network' => 'tcp'],
        ]);

        $store = app(ProbeStore::class);
        $store->save([
            'id' => (string) Str::uuid(),
            'node_id' => $server->id,
            'machine_id' => $machine->id,
            'state' => 'failed',
            'health_state' => 'node_fault',
            'error_code' => 'transport_failed',
            'created_at' => now()->timestamp - 10,
            'finished_at' => now()->timestamp - 5,
            'expires_at' => now()->timestamp + 60,
        ]);

        // 1st run: machine offline alert fires, node fault streak=1 (no node alert yet)
        Artisan::call('onenew:check-health-alerts');
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '服务器离线告警'));
        Http::assertNotSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '节点异常告警'));

        // Re-running with the SAME probe id must NOT trigger alert
        Artisan::call('onenew:check-health-alerts');
        Http::assertNotSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '节点异常告警'));

        // 2nd distinct failed probe: node fault streak=2 (still below threshold=3)
        $store->save([
            'id' => (string) Str::uuid(),
            'node_id' => $server->id,
            'machine_id' => $machine->id,
            'state' => 'failed',
            'health_state' => 'node_fault',
            'error_code' => 'transport_failed',
            'created_at' => now()->timestamp - 4,
            'finished_at' => now()->timestamp - 3,
            'expires_at' => now()->timestamp + 60,
        ]);
        Artisan::call('onenew:check-health-alerts');
        Http::assertNotSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '节点异常告警'));

        // 3rd distinct failed probe: node fault streak=3 -> node fault alert fires!
        $store->save([
            'id' => (string) Str::uuid(),
            'node_id' => $server->id,
            'machine_id' => $machine->id,
            'state' => 'failed',
            'health_state' => 'node_fault',
            'error_code' => 'transport_failed',
            'created_at' => now()->timestamp - 2,
            'finished_at' => now()->timestamp - 1,
            'expires_at' => now()->timestamp + 60,
        ]);
        Artisan::call('onenew:check-health-alerts');
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '节点异常告警') && str_contains((string) ($r['text'] ?? ''), 'HK-VLESS'));

        // Recovery: machine back online + node back online -> both recovery alerts fire
        $machine->update(['last_seen_at' => now()->timestamp]);
        $store->save([
            'id' => (string) Str::uuid(),
            'node_id' => $server->id,
            'machine_id' => $machine->id,
            'state' => 'succeeded',
            'health_state' => 'online',
            'error_code' => '',
            'created_at' => now()->timestamp,
            'finished_at' => now()->timestamp,
            'expires_at' => now()->timestamp + 60,
        ]);
        Artisan::call('onenew:check-health-alerts');
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '服务器恢复在线'));
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), '节点恢复在线'));

        // /history command shows recorded fault & recovery entries
        $admin = User::where('is_admin', 1)->firstOrFail();
        $this->assertTrue(TelegramOpsService::handleCommand(false, [(object) [
            'message_type' => 'message',
            'command' => '/history',
            'chat_id' => $admin->telegram_id,
        ]]));
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? null) === (int) $admin->telegram_id && str_contains((string) ($r['text'] ?? ''), '最近告警历史') && str_contains((string) ($r['text'] ?? ''), 'HK-VLESS'));
    }

    public function test_nodes_command_returns_summary_for_admin(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);

        $admin = $this->makeAdmin(300003);
        $handled = TelegramOpsService::handleCommand(false, [(object) [
            'message_type' => 'message',
            'command' => '/nodes',
            'chat_id' => $admin->telegram_id,
        ]]);
        $this->assertTrue($handled);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? null) === 300003 && str_contains((string) ($r['text'] ?? ''), '节点与服务器状态总览'));
    }

    public function test_pending_order_inline_cancel_callback_and_orders_command(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);

        $admin = $this->makeAdmin(400004);
        $user = $this->makeUser('order@example.com', 0);

        $order = \App\Models\Order::create([
            'user_id' => $user->id,
            'plan_id' => 1,
            'period' => 'month_price',
            'trade_no' => '20261201TESTORDER001',
            'total_amount' => 2000,
            'type' => 1,
            'status' => \App\Models\Order::STATUS_PENDING,
        ]);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && ($r['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'od:p:20261201TESTORDER001');

        // /orders command lists pending order with inline keyboard
        $this->assertTrue(TelegramOpsService::handleCommand(false, [(object) [
            'message_type' => 'message',
            'command' => '/orders',
            'chat_id' => $admin->telegram_id,
        ]]));

        // Admin clicks Cancel Order inline button
        $this->assertTrue(TelegramOpsService::handleCallbackQuery([
            'id' => 'cb-ord-cancel',
            'from' => ['id' => $admin->telegram_id],
            'data' => 'od:c:20261201TESTORDER001',
            'message' => ['chat' => ['id' => $admin->telegram_id], 'message_id' => 88],
        ]));
        $this->assertSame(\App\Models\Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/editMessageText') && str_contains((string) ($r['text'] ?? ''), '已取消订单'));
    }
}
