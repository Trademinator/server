<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('exchange_market_rule_fallbacks', function (Blueprint $table) {
            $table->boolean('quantity_only')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exchange_market_rule_fallbacks', function (Blueprint $table) {
            $table->dropColumn('quantity_only');
        });
    }
};
