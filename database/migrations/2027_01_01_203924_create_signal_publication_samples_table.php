<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signal_publication_samples', function (Blueprint $table): void {
            $table->uuid('market_id');
            $table->foreign('market_id')->references('market_id')->on('markets')->cascadeOnDelete();
            $table->string('period', 4);
            $table->unsignedBigInteger('decision_at_ms');
            $table->unsignedBigInteger('delay_ms');
            $table->primary(['market_id', 'period', 'decision_at_ms'], 'signal_sample_candle');
            $table->index(['period', 'decision_at_ms'], 'signal_sample_pool');
            $table->index('decision_at_ms', 'signal_sample_retention');
            $table->index(['market_id', 'period', 'delay_ms', 'decision_at_ms'], 'signal_sample_rank');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signal_publication_samples');
    }
};
