<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_user', 'onenew_no_traffic_reset')) {
            Schema::table('v2_user', function (Blueprint $table): void {
                $table->boolean('onenew_no_traffic_reset')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_user', 'onenew_no_traffic_reset')) {
            Schema::table('v2_user', function (Blueprint $table): void {
                $table->dropColumn('onenew_no_traffic_reset');
            });
        }
    }
};
