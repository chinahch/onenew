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
            if (!Schema::hasColumn('onenew_ai_renewals', 'months')) {
                $table->unsignedSmallInteger('months')->nullable()->after('period');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'expected_amount_cents')) {
                $table->unsignedBigInteger('expected_amount_cents')->nullable()->after('amount_cents');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'mismatch_reason')) {
                $table->string('mismatch_reason', 255)->nullable()->after('ai_summary');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'reviewed_by')) {
                $table->unsignedBigInteger('reviewed_by')->nullable()->after('mismatch_reason');
            }
            if (!Schema::hasColumn('onenew_ai_renewals', 'reviewed_at')) {
                $table->unsignedBigInteger('reviewed_at')->nullable()->after('reviewed_by');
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
                ['months', 'expected_amount_cents', 'mismatch_reason', 'reviewed_by', 'reviewed_at'],
                fn(string $c) => Schema::hasColumn('onenew_ai_renewals', $c)
            ));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
