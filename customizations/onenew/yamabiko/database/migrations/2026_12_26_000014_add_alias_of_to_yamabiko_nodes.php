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
        if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'alias_of')) {
            Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
                $table->unsignedBigInteger('alias_of')->nullable()->after('server_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'alias_of')) {
            Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
                $table->dropColumn('alias_of');
            });
        }
    }
};
