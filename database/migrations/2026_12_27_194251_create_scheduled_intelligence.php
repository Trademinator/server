<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_revisions', function (Blueprint $t): void {
            $t->id();
            $t->char('event_id', 64);
            $t->string('category', 40);
            $t->bigInteger('known');
            $t->bigInteger('start')->nullable();
            $t->bigInteger('end')->nullable();
            $t->json('notice');
            $t->char('digest', 64);
            $t->boolean('current')->index();
            $t->index(['event_id', 'known']);
            $t->index(['current', 'start']);
        });
        Schema::create('scheduled_windows', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('revision_id')->constrained('scheduled_revisions');
            $t->string('phase', 32);
            $t->bigInteger('anchor');
            $t->bigInteger('finish');
            $t->bigInteger('due')->nullable()->index();
            $t->uuid('cursor')->nullable();
            $t->unique(['revision_id', 'phase']);
        });
        Schema::create('scheduled_samples', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('window_id')->constrained('scheduled_windows');
            $t->uuid('market_id');
            $t->string('symbol', 80);
            $t->string('venue', 60);
            $t->string('period', 10);
            $t->json('features');
            $t->json('forecast');
            $t->double('change')->nullable();
            $t->bigInteger('available')->nullable();
            $t->unique(['window_id', 'market_id']);
            $t->index(['market_id', 'window_id']);
            $t->index('available');
        });
    }

    public function down(): void
    {
        foreach (['scheduled_samples', 'scheduled_windows', 'scheduled_revisions'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
