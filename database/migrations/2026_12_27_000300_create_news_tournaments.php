<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_tournaments', function (Blueprint $table) {
            $table->id();
            $table->uuid('market_id');
            $table->string('period', 16);
            $table->string('target', 2);
            $table->bigInteger('cutoff_ms');
            $table->bigInteger('expires_ms');
            $table->char('sample', 64);
            $table->longText('manifest');
            $table->string('status', 24);
            $table->string('leader')->nullable();
            $table->string('benchmark')->nullable();
            $table->longText('report')->nullable();
            $table->bigInteger('shadow_ms')->nullable();
            $table->unsignedBigInteger('incumbent_id')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();
            $table->unique(['market_id', 'period', 'target', 'cutoff_ms'], 'news_run_key');
            $table->index(['status', 'expires_ms']);
        });
        Schema::create('news_inputs', function (Blueprint $table) {
            $table->unsignedBigInteger('observation_id');
            $table->boolean('revised');
            $table->char('version', 64);
            $table->longText('payload');
            $table->timestamps();
            $table->primary(['observation_id', 'revised']);
        });
        Schema::create('news_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('news_tournaments')->cascadeOnDelete();
            $table->string('name', 64);
            $table->unsignedTinyInteger('step')->default(0);
            $table->longText('evidence')->nullable();
            $table->longText('artifact')->nullable();
            $table->unique(['run_id', 'name']);
        });
        Schema::create('news_predictions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('observation_id');
            $table->char('version', 64);
            $table->string('target', 2);
            $table->string('mode', 16);
            $table->bigInteger('predicted_ms');
            $table->string('outcome', 24)->nullable();
            $table->double('confidence')->nullable();
            $table->boolean('qualified');
            $table->boolean('valid')->default(true);
            $table->json('evidence');
            $table->unique(['run_id', 'observation_id']);
            $table->index(['observation_id', 'target', 'valid']);
            $table->index(['valid', 'qualified', 'predicted_ms']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news_predictions');
        Schema::dropIfExists('news_inputs');
        Schema::dropIfExists('news_candidates');
        Schema::dropIfExists('news_tournaments');
    }
};
