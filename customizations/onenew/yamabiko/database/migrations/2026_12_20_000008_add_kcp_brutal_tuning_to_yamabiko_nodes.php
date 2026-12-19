<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_auto_tune')) {
                $table->boolean('kcp_auto_tune')->nullable()->after('kcp_auto_fec');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_brutal_max_loss')) {
                $table->decimal('kcp_brutal_max_loss', 4, 2)->nullable()->after('kcp_auto_tune');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_brutal_max_loss')) {
                $table->dropColumn('kcp_brutal_max_loss');
            }
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_auto_tune')) {
                $table->dropColumn('kcp_auto_tune');
            }
        });
    }
};
