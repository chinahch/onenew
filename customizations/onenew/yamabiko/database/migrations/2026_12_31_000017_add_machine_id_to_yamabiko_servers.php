<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        if (!Schema::hasColumn('v2_onenew_yamabiko_servers', 'machine_id')) {
            Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
                $table->unsignedBigInteger('machine_id')->nullable()->after('id')->index();
            });
        }
        if (Schema::hasTable('v2_server_machine')) {
            $machines = DB::table('v2_server_machine')->get(['id', 'name']);
            $byName = [];
            foreach ($machines as $m) {
                $key = mb_strtolower(trim((string) ($m->name ?? '')));
                if ($key === '') {
                    continue;
                }
                if (!array_key_exists($key, $byName)) {
                    $byName[$key] = (int) $m->id;
                } else {
                    // Mark ambiguous duplicate names so we never auto-link wrongly.
                    $byName[$key] = 0;
                }
            }
            $servers = DB::table('v2_onenew_yamabiko_servers')
                ->whereNull('machine_id')
                ->get(['id', 'name']);
            foreach ($servers as $s) {
                $key = mb_strtolower(trim((string) ($s->name ?? '')));
                if ($key !== '' && !empty($byName[$key])) {
                    DB::table('v2_onenew_yamabiko_servers')
                        ->where('id', (int) $s->id)
                        ->update(['machine_id' => $byName[$key]]);
                }
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
            return;
        }
        if (Schema::hasColumn('v2_onenew_yamabiko_servers', 'machine_id')) {
            Schema::table('v2_onenew_yamabiko_servers', function (Blueprint $table) {
                $table->dropIndex(['machine_id']);
                $table->dropColumn('machine_id');
            });
        }
    }
};
