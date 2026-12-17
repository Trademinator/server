<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_campaigns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code', 64)->unique();
            $t->string('name', 100);
            $t->unsignedInteger('credits');
            $t->unsignedInteger('global_limit');
            $t->unsignedInteger('user_limit');
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->boolean('new_only');
            $t->uuid('actor_id');
            $t->string('reason', 500);
            $t->dateTime('created_at');
            $t->dateTime('disabled_at')->nullable();
            $t->uuid('disabled_by')->nullable();
            $t->string('disable_reason', 500)->nullable();
        });
        Schema::create('commercial_redemptions', function (Blueprint $t) {
            $t->foreignUuid('campaign_id')->constrained('commercial_campaigns');
            $t->uuid('user_id');
            $t->uuid('request_id');
            $t->foreignUuid('entry_id')->unique()->constrained('commercial_credit_entries');
            $t->dateTime('created_at');
            $t->primary(['campaign_id', 'user_id', 'request_id']);
        });
        Schema::table('commercial_credit_entries', fn (Blueprint $t) => $t->index(['user_id', 'created_at'], 'statement_date'));
    }

    public function down(): void
    {
        Schema::table('commercial_credit_entries', fn (Blueprint $t) => $t->dropIndex('statement_date'));
        Schema::dropIfExists('commercial_redemptions');
        Schema::dropIfExists('commercial_campaigns');
    }
};
