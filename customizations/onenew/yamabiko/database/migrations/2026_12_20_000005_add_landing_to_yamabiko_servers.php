<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'landing_enabled')) {
                $table->boolean('landing_enabled')->default(false);
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'landing_id')) {
                $table->unsignedBigInteger('landing_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
            foreach (['landing_enabled', 'landing_id'] as $col) {
                if (Schema::hasColumn('v2_onenew_yamabiko_servers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
