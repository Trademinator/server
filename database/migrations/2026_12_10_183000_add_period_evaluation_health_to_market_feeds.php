<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_feeds', function (Blueprint $table) {
            $table->unsignedBigInteger('selection_evaluation_cutoff_ms')->nullable();
            $table->string('selection_health', 16)->default('unverified');
            $table->string('selection_health_reason', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('market_feeds', function (Blueprint $table) {
            $table->dropColumn(['selection_evaluation_cutoff_ms', 'selection_health', 'selection_health_reason']);
        });
    }
};
