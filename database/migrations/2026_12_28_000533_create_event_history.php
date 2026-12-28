<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sei_events', function (Blueprint $t) {
            $t->id();
            $t->char('family', 64)->unique();
            $t->string('category', 40);
            $t->bigInteger('at')->index();
            $t->bigInteger('known')->nullable();
            $t->char('digest', 64);
            $t->longText('evidence');
            $t->bigInteger('collected');
        });
        Schema::create('sei_work', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('sei_events')->cascadeOnDelete();
            $t->uuid('market_id');
            $t->unique(['market_id', 'event_id']);
            $t->string('period', 8);
            $t->bigInteger('revision')->default(0);
            $t->bigInteger('due');
            $t->index(['due', 'id']);
            $t->string('state', 24)->default('pending');
            $t->integer('attempts')->default(0);
            $t->integer('missing')->default(0);
        });
        Schema::create('sei_samples', function (Blueprint $t) {
            $t->foreignId('work_id')->constrained('sei_work')->cascadeOnDelete();
            $t->string('phase', 24);
            $t->primary(['work_id', 'phase']);
            $t->string('category', 40);
            $t->string('symbol');
            $t->string('venue');
            $t->bigInteger('anchor');
            $t->bigInteger('available');
            $t->index(['category', 'phase', 'available']);
            $t->text('features');
            $t->double('change');
        });
        Schema::create('sei_sources', function (Blueprint $t) {
            $t->string('source', 120)->primary();
            $t->bigInteger('due')->index();
            $t->text('checkpoint');
            $t->string('error')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['sei_sources', 'sei_samples', 'sei_work', 'sei_events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
