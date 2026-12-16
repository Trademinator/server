<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_onboarding', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->dateTime('period_start');
            $table->uuid('market_id')->nullable();
            $table->uuid('pending_market_id')->nullable()->unique();
            $table->string('state', 16);
            $table->integer('adjustment')->default(0);
            $table->uuid('actor_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->index(['user_id', 'period_start']);
            $table->index(['user_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_onboarding')->exists()) {
            throw new RuntimeException('Preserve onboarding history. Use a forward migration.');
        }

        Schema::dropIfExists('commercial_onboarding');
    }
};
