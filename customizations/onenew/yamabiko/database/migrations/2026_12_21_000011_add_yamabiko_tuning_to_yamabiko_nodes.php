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
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ymbk_transport')) {
                $table->string('ymbk_transport', 24)->nullable()->after('streams_tcp');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ymbk_max_rate')) {
                $table->string('ymbk_max_rate', 16)->nullable()->after('ymbk_transport');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ymbk_window')) {
                $table->string('ymbk_window', 32)->nullable()->after('ymbk_max_rate');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ymbk_fec_target')) {
                $table->decimal('ymbk_fec_target', 6, 4)->nullable()->after('ymbk_window');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ymbk_tail_repair')) {
                $table->boolean('ymbk_tail_repair')->nullable()->after('ymbk_fec_target');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            foreach (['ymbk_tail_repair', 'ymbk_fec_target', 'ymbk_window', 'ymbk_max_rate', 'ymbk_transport'] as $col) {
                if (Schema::hasColumn('v2_onenew_yamabiko_nodes', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
