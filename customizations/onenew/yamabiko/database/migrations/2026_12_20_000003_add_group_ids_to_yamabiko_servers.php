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
            if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'group_ids')) {
                $table->text('group_ids')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
            if (Schema::hasColumn('v2_onenew_yamabiko_servers', 'group_ids')) {
                $table->dropColumn('group_ids');
            }
        });
    }
};
