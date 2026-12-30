<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        if (!Schema::hasColumn('v2_onenew_yamabiko_nodes', 'route_ids')) {
            Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
                $table->text('route_ids')->nullable()->after('group_ids');
            });
        }
        if (Schema::hasTable('v2_server_route')) {
            $defaultIds = DB::table('v2_server_route')
                ->whereIn('remarks', ['新闻', '敏感', 'BT'])
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            if (!empty($defaultIds)) {
                DB::table('v2_onenew_yamabiko_nodes')
                    ->whereNull('alias_of')
                    ->whereNull('route_ids')
                    ->update(['route_ids' => json_encode($defaultIds)]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_onenew_yamabiko_nodes')) {
            return;
        }
        if (Schema::hasColumn('v2_onenew_yamabiko_nodes', 'route_ids')) {
            Schema::table('v2_onenew_yamabiko_nodes', function (Blueprint $table) {
                $table->dropColumn('route_ids');
            });
        }
    }
};
