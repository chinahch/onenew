<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('onenew_ai_renewals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('trade_no', 36)->nullable();
            $table->char('image_sha256', 64);
            $table->char('payment_fingerprint', 64);
            $table->string('payment_time_beijing', 32);
            $table->unsignedBigInteger('payment_time_at');
            $table->unsignedBigInteger('amount_cents');
            $table->string('channel', 32)->nullable();
            $table->string('transaction_id', 128)->nullable();
            $table->string('period', 32);
            $table->string('status', 16);
            $table->string('ai_summary', 255)->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unique('image_sha256', 'onenew_ai_renewals_image_unique');
            $table->unique('payment_fingerprint', 'onenew_ai_renewals_payment_unique');
            $table->index(['user_id', 'created_at'], 'onenew_ai_renewals_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onenew_ai_renewals');
    }
};
