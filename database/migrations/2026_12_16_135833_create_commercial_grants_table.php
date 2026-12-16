<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users', 'user_id')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->nullable()->constrained('commercial_plan_versions')->restrictOnDelete();
            $table->string('type', 16);
            $table->unsignedInteger('market_slots')->nullable();
            $table->unsignedInteger('monthly_onboardings')->nullable();
            $table->boolean('unlimited_slots')->default(false);
            $table->boolean('unlimited_onboardings')->default(false);
            $table->boolean('live_trading')->nullable();
            $table->uuid('granted_by');
            $table->string('reason', 500);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->json('original_markets')->nullable();
            $table->dateTime('week_notice_at')->nullable();
            $table->dateTime('day_notice_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->string('revocation_reason', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['user_id', 'finished_at', 'starts_at']);
            $table->index(['finished_at', 'starts_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_grants')->exists()) {
            throw new RuntimeException('Preserve complimentary grant history. Use a forward migration.');
        }

        Schema::dropIfExists('commercial_grants');
    }
};
