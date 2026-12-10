<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tournament_evaluated_fits', function (Blueprint $table): void {
            $table->uuid('step_id')->primary();
            $table->uuid('run_id')->index();
            $table->char('artifact_sha256', 64);
            $table->longText('artifact_base64');
            $table->timestamp('created_at');
            $table->foreign('step_id')->references('step_id')->on('tournament_evaluation_steps')->cascadeOnDelete();
        });
        Schema::create('fair_shadow_sessions', function (Blueprint $table): void {
            $table->uuid('session_id')->primary();
            $table->uuid('run_id')->index();
            $table->char('market_key', 64);
            $table->char('active_key', 64)->nullable()->unique();
            $table->string('status', 16)->index();
            $table->string('target', 16);
            $table->uuid('fit_step_id');
            $table->char('manifest_sha256', 64);
            $table->longText('manifest');
            $table->unsignedBigInteger('next_decision_ms');
            $table->unsignedBigInteger('last_decision_ms');
            $table->unsignedBigInteger('score_until_ms');
            $table->unsignedBigInteger('label_build_as_of_ms')->nullable();
            $table->unsignedBigInteger('next_label_build_ms')->default(0);
            $table->timestamps();
            $table->foreign('run_id')->references('run_id')->on('intelligence_tournament_runs')->cascadeOnDelete();
        });
        Schema::create('fair_shadow_observations', function (Blueprint $table): void {
            $table->uuid('session_id');
            $table->unsignedBigInteger('decision_at_ms');
            $table->unsignedBigInteger('recorded_at_ms');
            $table->string('status', 16);
            $table->string('reason', 160)->nullable();
            $table->char('evidence_sha256', 64);
            $table->longText('evidence');
            $table->primary(['session_id', 'decision_at_ms']);
            $table->foreign('session_id')->references('session_id')->on('fair_shadow_sessions')->cascadeOnDelete();
        });
        Schema::create('fair_shadow_labels', function (Blueprint $table): void {
            $table->uuid('session_id');
            $table->unsignedBigInteger('decision_at_ms');
            $table->string('status', 16);
            $table->unsignedBigInteger('available_at_ms');
            $table->unsignedBigInteger('scored_at_ms');
            $table->char('evidence_sha256', 64);
            $table->longText('evidence');
            $table->primary(['session_id', 'decision_at_ms']);
            $table->foreign('session_id')->references('session_id')->on('fair_shadow_sessions')->cascadeOnDelete();
        });
        Schema::create('fair_shadow_paper_bars', function (Blueprint $table): void {
            $table->uuid('session_id');
            $table->unsignedBigInteger('decision_at_ms');
            $table->unsignedBigInteger('recorded_at_ms');
            $table->char('evidence_sha256', 64);
            $table->longText('evidence');
            $table->primary(['session_id', 'decision_at_ms']);
            $table->foreign('session_id')->references('session_id')->on('fair_shadow_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fair_shadow_paper_bars');
        Schema::dropIfExists('fair_shadow_labels');
        Schema::dropIfExists('fair_shadow_observations');
        Schema::dropIfExists('fair_shadow_sessions');
        Schema::dropIfExists('tournament_evaluated_fits');
    }
};
