<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tournament_comparison_cohorts', function (Blueprint $table): void {
            $table->char('cohort_sha256', 64)->primary();
            $table->uuid('dataset_id')->index();
            $table->char('market_key', 64)->index();
            // Exact canonical JSON bytes: hashing is independent of DB JSON normalization.
            $table->longText('payload');
            $table->timestamp('created_at');
        });
        Schema::create('intelligence_tournament_runs', function (Blueprint $table): void {
            $table->uuid('run_id')->primary();
            $table->uuid('dataset_id');
            $table->char('market_key', 64)->index();
            $table->char('cohort_sha256', 64)->nullable()->index();
            $table->string('status', 16);
            $table->char('manifest_sha256', 64);
            $table->longText('manifest');
            $table->char('report_sha256', 64)->nullable();
            $table->longText('report')->nullable();
            $table->text('failure')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['dataset_id', 'created_at']);
            $table->foreign('cohort_sha256')->references('cohort_sha256')->on('tournament_comparison_cohorts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intelligence_tournament_runs');
        Schema::dropIfExists('tournament_comparison_cohorts');
    }
};
