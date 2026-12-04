<?php

namespace Tests\Feature\Onenew;

use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NoTrafficResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_marked_no_traffic_reset_skips_auto_reset_and_clears_next_reset_at(): void
    {
        $group = ServerGroup::create(['name' => 'g1']);
        $plan = Plan::create([
            'name' => 'Monthly',
            'group_id' => $group->id,
            'transfer_enable' => 100,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
            'show' => true,
            'sell' => true,
        ]);
        $user = User::create([
            'email' => 'keep-usage@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan->id,
            'group_id' => $group->id,
            'transfer_enable' => 107374182400,
            'u' => 123456,
            'd' => 654321,
            'expired_at' => time() + 86400 * 30,
            'next_reset_at' => time() - 60,
            'banned' => 0,
        ]);

        $admin = User::create([
            'email' => 'reset-admin@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'is_admin' => true,
            'transfer_enable' => 1000,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]);
        Sanctum::actingAs($admin);
        \App\Services\Plugin\HookManager::reset();

        $this->postJson('/api/v2/admin/user/update', [
            'id' => $user->id,
            'onenew_no_traffic_reset' => true,
        ])->assertOk();

        $user->refresh();
        $this->assertTrue((bool) $user->onenew_no_traffic_reset);
        $this->assertNull($user->next_reset_at);
        $this->assertFalse($user->shouldResetTraffic());

        $service = app(TrafficResetService::class);
        $this->assertNull($service->calculateNextResetTime($user));
        $this->assertFalse($service->checkAndReset($user));
        $this->assertSame(123456, (int) $user->fresh()->u);

        // Even if next_reset_at were manually forced in DB, shouldResetTraffic still skips it.
        $user->forceFill(['next_reset_at' => time() - 60])->save();
        $this->assertFalse($user->fresh()->shouldResetTraffic());
        $this->assertFalse($service->checkAndReset($user->fresh()));

        // Re-enabling automatic reset restores next_reset_at calculation.
        $this->postJson('/api/v2/admin/user/update', [
            'id' => $user->id,
            'onenew_no_traffic_reset' => false,
        ])->assertOk();

        $user->refresh();
        $this->assertFalse((bool) $user->onenew_no_traffic_reset);
        $this->assertNotNull($user->next_reset_at);
    }
}
