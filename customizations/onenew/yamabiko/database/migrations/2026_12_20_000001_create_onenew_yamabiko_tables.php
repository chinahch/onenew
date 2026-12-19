<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            Schema::create('v2_onenew_yamabiko_servers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 100);
                $table->string('host', 255);
                $table->unsignedInteger('udp_port_start')->default(15300);
                $table->unsignedInteger('udp_port_end')->default(15331);
                $table->unsignedInteger('tcp_listen_port')->nullable()->default(443);
                $table->string('look_mode', 16)->default('quic');
                $table->string('look_site', 255)->default('www.cloudflare.com:443');
                $table->string('look_name', 255)->default('www.cloudflare.com');
                $table->string('tun_addr', 64)->default('10.9.0.1/24');
                $table->string('hop_interval', 16)->default('10m');
                $table->unsignedTinyInteger('paths')->default(4);
                $table->boolean('streams_tcp')->default(true);
                $table->string('sync_token', 64)->unique();
                $table->unsignedBigInteger('last_sync_at')->nullable();
                $table->unsignedInteger('last_peer_count')->default(0);
                $table->boolean('enabled')->default(true);
                $table->text('remarks')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('v2_onenew_yamabiko_peers')) {
            Schema::create('v2_onenew_yamabiko_peers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('server_id');
                $table->string('name', 64);
                $table->string('label', 100)->nullable();
                $table->string('password', 128);
                $table->string('tunnel_ip', 64);
                $table->unsignedInteger('local_socks_port')->default(1080);
                $table->unsignedInteger('local_control_port')->default(9301);
                $table->unsignedBigInteger('expires_at')->nullable();
                $table->boolean('enabled')->default(true);
                $table->string('install_token', 64)->unique();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->unique(['server_id', 'name'], 'onenew_yamabiko_server_peer_unique');
                $table->index('server_id', 'onenew_yamabiko_peer_server_idx');
                $table->foreign('server_id')
                    ->references('id')
                    ->on('v2_onenew_yamabiko_servers')
                    ->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_onenew_yamabiko_peers');
        Schema::dropIfExists('v2_onenew_yamabiko_servers');
    }
};
