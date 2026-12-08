<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tournament_distributed_runs', function (Blueprint $table): void {
            $table->uuid('run_id')->primary();
            $table->char('active_market_key', 64)->nullable()->unique();
            $table->uuid('market_id')->nullable()->index();
            $table->string('phase', 16);
            $table->unsignedBigInteger('requested_at');
            $table->timestamps();
            $table->foreign('run_id')->references('run_id')->on('intelligence_tournament_runs')->cascadeOnDelete();
        });
        Schema::create('tournament_evaluation_steps', function (Blueprint $table): void {
            $table->uuid('step_id')->primary();
            $table->uuid('run_id');
            $table->char('step_key', 64);
            $table->string('kind', 16);
            $table->string('target', 16)->nullable();
            $table->string('algorithm', 64)->nullable();
            $table->char('variant_id', 64)->nullable();
            $table->char('split_sha256', 64)->nullable();
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('dispatches')->default(0);
            $table->unsignedBigInteger('available_at');
            $table->uuid('lease_token')->nullable();
            $table->unsignedBigInteger('lease_until')->nullable();
            $table->string('worker_host', 255)->nullable();
            $table->unsignedBigInteger('started_at_ms')->nullable();
            $table->unsignedBigInteger('elapsed_ms')->nullable();
            $table->unsignedInteger('peak_memory_mib')->nullable();
            $table->text('last_error')->nullable();
            $table->string('result_status', 32)->nullable();
            $table->text('result_reason')->nullable();
            $table->longText('attempt_history')->nullable();
            $table->longText('result')->nullable();
            $table->char('result_sha256', 64)->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'step_key']);
            $table->index(['status', 'available_at']);
            $table->index(['status', 'lease_until']);
            $table->index(['run_id', 'kind', 'status']);
            $table->foreign('run_id')->references('run_id')->on('tournament_distributed_runs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tournament_evaluation_steps');
        Schema::dropIfExists('tournament_distributed_runs');
    }
};
