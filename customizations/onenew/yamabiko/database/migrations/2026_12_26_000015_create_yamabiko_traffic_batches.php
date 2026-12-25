<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_onenew_yamabiko_traffic_batches')) {
            return;
        }
        Schema::create('v2_onenew_yamabiko_traffic_batches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('node_id');
            $table->string('batch_id', 64);
            $table->unsignedBigInteger('created_at')->index();
            $table->unique(['node_id', 'batch_id'], 'ymbk_traffic_node_batch_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_onenew_yamabiko_traffic_batches');
    }
};
