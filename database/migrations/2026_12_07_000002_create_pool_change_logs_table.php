<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pool_change_logs', function (Blueprint $table) {
            $table->id();
            // restrictOnDelete: audit history must not vanish when a miner or user is deleted.
            $table->foreignId('miner_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('old_pool_url', 255);
            $table->string('new_pool_url', 255);
            $table->string('ip_address', 45);
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent(); // UTC (APP_TIMEZONE=UTC)

            $table->index(['miner_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pool_change_logs');
    }
};
