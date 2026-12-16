<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('target_market_id');
            $table->uuid('current_market_id')->nullable();
            $table->string('kind', 16)->default('requested');
            $table->dateTime('ready_at')->nullable();
            $table->dateTime('deadline_at')->nullable();
            $table->dateTime('reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'target_market_id']);
            $table->unique(['user_id', 'current_market_id']);
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->foreign('target_market_id')->references('market_id')->on('markets')->cascadeOnDelete();
            $table->foreign('current_market_id')->references('market_id')->on('markets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_reservations');
    }
};
