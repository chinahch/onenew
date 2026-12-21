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
            if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ip_prefer')) {
                $table->string('ip_prefer', 16)->nullable()->after('landing_id');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
            if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'ip_prefer')) {
                $table->dropColumn('ip_prefer');
            }
        });
    }
};
