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
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'landing_enabled')) {
                $table->boolean('landing_enabled')->default(false)->after('streams_tcp');
            }
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'landing_id')) {
                $table->unsignedBigInteger('landing_id')->nullable()->after('landing_enabled');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'landing_id')) {
                $table->dropColumn('landing_id');
            }
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'landing_enabled')) {
                $table->dropColumn('landing_enabled');
            }
        });
    }
};
