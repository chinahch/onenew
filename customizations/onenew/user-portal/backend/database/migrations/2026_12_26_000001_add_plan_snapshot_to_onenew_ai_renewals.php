<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('onenew_ai_renewals')) {
            return;
        }
        Schema::table('onenew_ai_renewals', function (Blueprint $table) {
            if (!Schema::hasColumn('onenew_ai_renewals', 'plan_id')) {
                $table->unsignedBigInteger('plan_id')->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'plan_name')) {
                $table->string('plan_name', 255)->nullable()->after('plan_id');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'period_price_cents')) {
                $table->unsignedBigInteger('period_price_cents')->nullable()->after('expected_amount_cents');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('onenew_ai_renewals')) {
            return;
        }
        Schema::table('onenew_ai_renewals', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['plan_id', 'plan_name', 'period_price_cents'],
                fn (string $c) => Schema::hasColumn('onenew_ai_renewals', $c)
            ));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
