<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_tournament_cycles', function (Blueprint $table): void {
            $table->uuid('cycle_id')->primary();
            $table->date('week_start');
            $table->char('market_key', 64);
            $table->uuid('incumbent_id');
            $table->uuid('dataset_id');
            $table->unsignedBigInteger('as_of_ms');
            $table->uuid('run_id')->nullable()->unique();
            $table->uuid('session_id')->nullable()->unique();
            $table->uuid('activated_id')->nullable()->unique();
            $table->string('health', 32)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('state', 24);
            $table->index(['state', 'checked_at']);
            $table->string('reason', 160);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['market_key', 'week_start']);
            $table->index(['state', 'updated_at']);
        });
        Schema::create('weekly_tournament_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->foreignUuid('cycle_id')->constrained('weekly_tournament_cycles', 'cycle_id')->cascadeOnDelete();
            $table->string('state', 24);
            $table->string('reason', 160);
            $table->longText('evidence');
            $table->char('sha256', 64);
            $table->timestamp('created_at');
            $table->index(['cycle_id', 'event_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('weekly_tournament_cycles')->exists()) {
            throw new RuntimeException('Weekly decisions and their history must be retained.');
        }
        Schema::dropIfExists('weekly_tournament_events');
        Schema::dropIfExists('weekly_tournament_cycles');
    }
};
