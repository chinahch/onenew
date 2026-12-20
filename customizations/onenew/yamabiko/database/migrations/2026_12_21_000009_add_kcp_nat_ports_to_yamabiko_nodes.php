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
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_public_port')) {
                $table->unsignedInteger('kcp_public_port')->nullable()->after('port');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_listen_port')) {
                $table->unsignedInteger('kcp_listen_port')->nullable()->after('kcp_public_port');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_listen_port')) {
                $table->dropColumn('kcp_listen_port');
            }
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_public_port')) {
                $table->dropColumn('kcp_public_port');
            }
        });
    }
};
