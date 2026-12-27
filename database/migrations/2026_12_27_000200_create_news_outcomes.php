<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_profiles', function (Blueprint $t) {
            $t->id();
            $t->string('node', 100);
            $t->string('signature', 64);
            $t->string('algorithm', 32);
            $t->unsignedInteger('samples');
            $t->unsignedInteger('dimensions');
            $t->boolean('passed');
            $t->json('details');
            $t->timestamp('created_at');
            $t->index(['node', 'signature', 'algorithm', 'created_at']);
        });
        Schema::create('news_metrics', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 48);
            $t->unsignedBigInteger('bucket');
            $t->json('data');
            $t->unique(['scope', 'bucket']);
        });
        Schema::create('news_dirty', function (Blueprint $t) {
            $t->uuid('event_id')->primary();
            $t->uuid('token');
            $t->unsignedBigInteger('priority')->index();
        });
        Schema::create('news_windows', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id');
            $t->unsignedInteger('revision');
            $t->unsignedBigInteger('published_ms')->index();
            $t->unsignedInteger('step_ms');
            $t->unsignedInteger('phase_ms');
            $t->unsignedBigInteger('c0_ms');
            $t->unsignedTinyInteger('mask');
            $t->string('reason', 40);
            $t->unsignedBigInteger('due_ms')->nullable()->index();
            $t->string('cursor', 100)->nullable();
            $t->timestamp('checked_at');
            $t->unique(['event_id', 'step_ms', 'phase_ms']);
        });
        Schema::create('news_candles', function (Blueprint $t) {
            $t->uuid('market_id');
            $t->string('period', 12);
            $t->unsignedBigInteger('open_ms');
            $t->json('bar');
            $t->primary(['market_id', 'period', 'open_ms']);
        });
        Schema::create('news_observations', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id');
            $t->unsignedInteger('revision')->default(1);
            $t->uuid('market_id');
            $t->string('period', 12);
            foreach (['published', 'c0', 'c1', 'c2'] as $field) {
                $t->unsignedBigInteger($field.'_ms');
            }
            $t->unsignedTinyInteger('mask');
            foreach (['t1', 't2', 't3'] as $field) {
                $t->string($field, 16)->nullable();
            }
            $t->json('features');
            $t->json('update_features')->nullable();
            $t->json('measurements')->nullable();
            $t->string('initial_hash', 64)->nullable();
            $t->string('update_hash', 64)->nullable();
            $t->string('version', 64);
            $t->unsignedBigInteger('available1_ms')->nullable();
            $t->unsignedBigInteger('available2_ms')->nullable();
            $t->timestamp('updated_at');
            $t->unique(['market_id', 'period', 'event_id']);
            $t->index(['market_id', 'period', 'published_ms']);
            $t->index(['event_id', 'mask']);
            $t->index('c2_ms');
            $t->index('updated_at');
        });
        Schema::create('news_gaps', function (Blueprint $t) {
            $t->id();
            $t->uuid('market_id');
            $t->string('period', 12);
            $t->uuid('event_id');
            $t->string('reason', 40);
            $t->unsignedSmallInteger('attempts');
            $t->unsignedBigInteger('retry_ms')->nullable()->index();
            $t->unique(['event_id', 'market_id', 'period']);
        });
        Schema::create('news_deliveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('subscription_id');
            $t->string('instance_id', 80);
            $t->string('mode', 8);
            $t->string('exchange', 64);
            $t->string('symbol', 100);
            $t->string('selected_period', 12);
            $t->unsignedBigInteger('execute_at_ms');
            $t->unsignedBigInteger('expires_at_ms')->index();
            $t->unsignedInteger('revision');
            $t->boolean('cancelled')->default(false);
            $t->boolean('acked')->default(false);
            $t->string('fingerprint', 64)->nullable();
            $t->json('reply')->nullable();
            $t->timestamps();
            $t->unique(['instance_id', 'subscription_id', 'mode', 'execute_at_ms'], 'news_delivery_once');
        });
    }

    public function down(): void
    {
        foreach (['deliveries', 'gaps', 'observations', 'candles', 'windows', 'dirty', 'metrics', 'profiles'] as $table) {
            Schema::dropIfExists('news_'.$table);
        }
    }
};
