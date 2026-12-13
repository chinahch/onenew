<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('onenew_user_discounts')) {
            Schema::create('onenew_user_discounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('code', 32);
                $table->string('type', 16); // percent (1..99) | amount (cents)
                $table->unsignedInteger('value');
                $table->string('status', 16)->default('unused'); // unused | pending | used | revoked
                $table->unsignedBigInteger('expires_at')->nullable();
                $table->unsignedBigInteger('used_at')->nullable();
                $table->string('used_trade_no', 36)->nullable();
                $table->unsignedBigInteger('used_renewal_id')->nullable();
                $table->string('remark', 120)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('created_at');
                $table->unique('code', 'onenew_user_discounts_code_unique');
                $table->index(['user_id', 'status'], 'onenew_user_discounts_user_status_idx');
            });
        }

        if (Schema::hasTable('onenew_ai_renewals')) {
            Schema::table('onenew_ai_renewals', function (Blueprint $table) {
                if (!Schema::hasColumn('onenew_ai_renewals', 'discount_id')) {
                    $table->unsignedBigInteger('discount_id')->nullable()->after('expected_amount_cents');
                }
                if (!Schema::hasColumn('onenew_ai_renewals', 'discount_code')) {
                    $table->string('discount_code', 32)->nullable()->after('discount_id');
                }
                if (!Schema::hasColumn('onenew_ai_renewals', 'discount_amount_cents')) {
                    $table->unsignedBigInteger('discount_amount_cents')->nullable()->after('discount_code');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('onenew_ai_renewals')) {
            Schema::table('onenew_ai_renewals', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['discount_id', 'discount_code', 'discount_amount_cents'],
                    fn(string $c) => Schema::hasColumn('onenew_ai_renewals', $c)
                ));
                if ($cols) {
                    $table->dropColumn($cols);
                }
            });
        }
        Schema::dropIfExists('onenew_user_discounts');
    }
};
