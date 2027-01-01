<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_user_node_scopes')) {
            Schema::create('v2_onenew_user_node_scopes', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->boolean('enabled')->default(false)->index();
                $table->text('caddy_node_ids')->nullable();
                $table->text('yamabiko_node_ids')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_onenew_user_node_scopes');
    }
};
