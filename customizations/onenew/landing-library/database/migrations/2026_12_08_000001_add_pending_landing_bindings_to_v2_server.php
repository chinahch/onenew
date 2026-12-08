<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_server', 'onenew_pending_landing_bindings')) {
            Schema::table('v2_server', function (Blueprint $table) {
                $table->text('onenew_pending_landing_bindings')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_server', 'onenew_pending_landing_bindings')) {
            Schema::table('v2_server', function (Blueprint $table) {
                $table->dropColumn('onenew_pending_landing_bindings');
            });
        }
    }
};
