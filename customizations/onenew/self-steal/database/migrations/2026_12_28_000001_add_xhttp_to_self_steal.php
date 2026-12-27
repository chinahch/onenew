<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['v2_onenew_self_steal_agents', 'v2_onenew_self_steal_jobs'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (!Schema::hasColumn($table, 'xhttp_path')) {
                    $t->string('xhttp_path', 128)->default('')->after('port');
                }
                if (!Schema::hasColumn($table, 'xhttp_port')) {
                    $t->unsignedInteger('xhttp_port')->default(0)->after('xhttp_path');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['v2_onenew_self_steal_agents', 'v2_onenew_self_steal_jobs'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (Schema::hasColumn($table, 'xhttp_port')) {
                    $t->dropColumn('xhttp_port');
                }
                if (Schema::hasColumn($table, 'xhttp_path')) {
                    $t->dropColumn('xhttp_path');
                }
            });
        }
    }
};
