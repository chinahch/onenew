<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            Schema::create('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 100);
                $table->string('channel', 16)->default('yamabiko');
                $table->unsignedBigInteger('server_id');
                $table->text('group_ids')->nullable();
                $table->string('host', 255)->default('127.0.0.1');
                $table->unsignedInteger('port')->default(1084);
                $table->boolean('enabled')->default(true);
                $table->integer('sort')->default(0);
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->index('server_id', 'onenew_yamabiko_node_server_idx');
                $table->foreign('server_id')
                    ->references('id')
                    ->on('v2_onenew_yamabiko_servers')
                    ->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_onenew_yamabiko_nodes');
    }
};
