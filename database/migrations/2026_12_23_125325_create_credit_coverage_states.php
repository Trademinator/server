<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_coverage_states', function (Blueprint $table) {
            $table->uuid('user_id')->primary();
            $table->uuid('revision');
            $table->json('state');
            $table->dateTime('updated_at');
        });
        Schema::table('commercial_notice_preferences', function (Blueprint $table) {
            foreach (['credit_advisory', 'credit_warning', 'credit_restored'] as $key) {
                $table->boolean($key)->default(true);
            }
            $table->unsignedBigInteger('coverage_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('commercial_notice_preferences', fn (Blueprint $table) => $table->dropColumn(['credit_advisory', 'credit_warning', 'credit_restored', 'coverage_revision']));
        Schema::dropIfExists('commercial_coverage_states');
    }
};
