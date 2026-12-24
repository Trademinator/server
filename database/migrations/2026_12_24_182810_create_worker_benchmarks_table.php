<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_benchmarks', function (Blueprint $table) {
            $table->id();
            $table->string('hostname', 128);
            $table->string('signature', 64);
            $table->json('measurement');
            $table->timestamp('created_at');
            $table->index(['hostname', 'id']);
        });
        Schema::table('platform_nodes', fn (Blueprint $table) => $table->uuid('benchmark_request')->nullable());
        Schema::table('tournament_evaluation_steps', fn (Blueprint $table) => $table->string('effort_hint', 190)->nullable());
    }

    public function down(): void
    {
        Schema::table('tournament_evaluation_steps', fn (Blueprint $table) => $table->dropColumn('effort_hint'));
        Schema::table('platform_nodes', fn (Blueprint $table) => $table->dropColumn('benchmark_request'));
        Schema::dropIfExists('worker_benchmarks');
    }
};
