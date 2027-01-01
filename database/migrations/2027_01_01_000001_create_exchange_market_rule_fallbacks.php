<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exchange_market_rule_fallbacks', function (Blueprint $table): void {
            $table->id();
            $table->string('exchange', 48);
            $table->string('symbol', 100);
            $table->string('rule', 32);
            $table->decimal('value', 36, 18)->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['exchange', 'symbol', 'rule'], 'exchange_market_rule_unique');
            $table->index(['value', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_market_rule_fallbacks');
    }
};
