<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_renewal_evidence', function (Blueprint $t) {
            $t->uuid('term_id')->primary();
            $t->string('access_state', 20);
            $t->uuid('subscription_id');
            $t->uuid('instance_id');
            $t->dateTime('executed_at', 6);
            $t->dateTime('last_seen_at', 6);
            $t->dateTime('previous_end', 6)->nullable();
            $t->boolean('continuous');
            $t->unsignedInteger('position');
            $t->unsignedBigInteger('opening');
            $t->unsignedBigInteger('policy_revision');
            $t->boolean('fallback');
            $t->unsignedInteger('bonus_window');
            $t->unsignedInteger('offline_grace');
        });
        Schema::create('commercial_diagnostics', function (Blueprint $t) {
            $t->char('id', 64)->primary();
            $t->uuid('user_id')->nullable()->index();
            $t->string('category', 24);
            $t->string('code', 12);
            $t->string('severity', 20);
            $t->string('status', 20);
            $t->string('reference', 190);
            $t->json('details');
            $t->unsignedInteger('occurrences');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('retry_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'updated_at']);
            $t->index(['user_id', 'category']);
        });
        Schema::create('commercial_monitor', function (Blueprint $t) {
            $t->string('name', 120)->primary();
            $t->dateTime('seen_at');
            $t->string('value', 120)->nullable();
        });
        Schema::create('commercial_repairs', function (Blueprint $t) {
            $t->id();
            $t->uuid('user_id')->index();
            $t->string('action', 60);
            $t->string('reference', 190);
            $t->json('details');
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        foreach (['commercial_repairs', 'commercial_monitor', 'commercial_diagnostics', 'commercial_renewal_evidence'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
