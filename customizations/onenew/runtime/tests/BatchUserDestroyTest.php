<?php

namespace Tests\Feature\Onenew;

use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BatchUserDestroyTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, bool $admin = false): User
    {
        return User::create([
            'email' => $email,
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'is_admin' => $admin,
            'transfer_enable' => 1000,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]);
    }

    public function test_batch_destroy_requires_admin_and_valid_ids(): void
    {
        $user = $this->makeUser('normal@example.test');
        $this->postJson('/api/onenew/admin/users/batch-destroy', ['user_ids' => [$user->id]])->assertForbidden();

        Sanctum::actingAs($user);
        $this->postJson('/api/onenew/admin/users/batch-destroy', ['user_ids' => [$user->id]])->assertForbidden();

        $admin = $this->makeUser('admin@example.test', true);
        Sanctum::actingAs($admin);
        $this->postJson('/api/onenew/admin/users/batch-destroy', ['user_ids' => []])->assertUnprocessable();
        $this->postJson('/api/onenew/admin/users/batch-destroy', ['user_ids' => [0]])->assertUnprocessable();
    }

    public function test_batch_destroy_deletes_selected_users_and_skips_admins(): void
    {
        $admin = $this->makeUser('admin@example.test', true);
        $u1 = $this->makeUser('u1@example.test');
        $u2 = $this->makeUser('u2@example.test');
        $keep = $this->makeUser('keep@example.test');

        Order::create([
            'user_id' => $u1->id,
            'plan_id' => 1,
            'period' => 'month_price',
            'trade_no' => '20261204BATCHDEL01',
            'total_amount' => 1000,
            'type' => 1,
            'status' => Order::STATUS_CANCELLED,
        ]);
        Ticket::create([
            'user_id' => $u2->id,
            'subject' => 'test',
            'level' => 0,
            'status' => 0,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/onenew/admin/users/batch-destroy', [
            'user_ids' => [$u1->id, $u2->id, $admin->id, 999999],
        ])->assertOk()->assertJsonPath('deleted', 2)->assertJsonPath('skipped_admins', 1);

        $this->assertNull(User::find($u1->id));
        $this->assertNull(User::find($u2->id));
        $this->assertNotNull(User::find($admin->id));
        $this->assertNotNull(User::find($keep->id));
        $this->assertSame(0, Order::where('user_id', $u1->id)->count());
        $this->assertSame(0, Ticket::where('user_id', $u2->id)->count());
    }
}
