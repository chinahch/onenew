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
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_ipv4')) {
                $table->string('kcp_ipv4', 64)->nullable()->after('port');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_sni')) {
                $table->string('kcp_sni', 255)->nullable()->after('kcp_ipv4');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_bandwidth_mbps')) {
                $table->unsignedInteger('kcp_bandwidth_mbps')->nullable()->after('kcp_sni');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_auto_fec')) {
                $table->boolean('kcp_auto_fec')->nullable()->after('kcp_bandwidth_mbps');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'kcp_psk')) {
                $table->string('kcp_psk', 128)->nullable()->after('kcp_auto_fec');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'udp_port_start')) {
                $table->unsignedInteger('udp_port_start')->nullable()->after('kcp_psk');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'udp_port_end')) {
                $table->unsignedInteger('udp_port_end')->nullable()->after('udp_port_start');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'tcp_listen_port')) {
                $table->unsignedInteger('tcp_listen_port')->nullable()->after('udp_port_end');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'look_mode')) {
                $table->string('look_mode', 16)->nullable()->after('tcp_listen_port');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'look_site')) {
                $table->string('look_site', 255)->nullable()->after('look_mode');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'look_name')) {
                $table->string('look_name', 255)->nullable()->after('look_site');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'hop_interval')) {
                $table->string('hop_interval', 32)->nullable()->after('look_name');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'paths')) {
                $table->unsignedInteger('paths')->nullable()->after('hop_interval');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'streams_tcp')) {
                $table->boolean('streams_tcp')->nullable()->after('paths');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            $cols = [
                'kcp_ipv4', 'kcp_sni', 'kcp_bandwidth_mbps', 'kcp_auto_fec', 'kcp_psk',
                'udp_port_start', 'udp_port_end', 'tcp_listen_port', 'look_mode',
                'look_site', 'look_name', 'hop_interval', 'paths', 'streams_tcp',
            ];
            foreach ($cols as $col) {
                if (Schema::hasColumn('v2_onenew_yamabiko_nodes', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
