<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_port')) {
                $table->unsignedInteger('kcp_port')->nullable()->default(40443);
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_ipv4')) {
                $table->string('kcp_ipv4', 64)->nullable();
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_sni')) {
                $table->string('kcp_sni', 255)->default('www.microsoft.com');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_psk')) {
                $table->string('kcp_psk', 128)->nullable();
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_local_port')) {
                $table->unsignedInteger('kcp_local_port')->default(1083);
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_bandwidth_mbps')) {
                $table->unsignedInteger('kcp_bandwidth_mbps')->default(250);
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'kcp_auto_fec')) {
                $table->boolean('kcp_auto_fec')->default(false);
            }
        });

        // Backfill random PSKs for existing servers
        $rows = DB::table('v2_onenew_yamabiko_servers')->whereNull('kcp_psk')->orWhere('kcp_psk', '')->get();
        foreach ($rows as $row) {
            DB::table('v2_onenew_yamabiko_servers')
                ->where('id', $row->id)
                ->update(['kcp_psk' => bin2hex(random_bytes(24))]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
            foreach (['kcp_port', 'kcp_ipv4', 'kcp_sni', 'kcp_psk', 'kcp_local_port', 'kcp_bandwidth_mbps', 'kcp_auto_fec'] as $col) {
                if (Schema::hasColumn('v2_onenew_yamabiko_servers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
