<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_endpoints', function (Blueprint $t) {
            $t->id();
            $t->text('url');
            $t->char('digest', 64)->unique();
            $t->string('family', 32)->index();
            $t->string('kind', 24);
            $t->string('status', 32)->default('discovered');
            $t->unsignedInteger('failures')->default(0);
            $t->boolean('enabled')->default(true);
            $t->boolean('history')->default(false);
            $t->boolean('live')->default(true);
            $t->boolean('trusted')->default(false);
            $t->bigInteger('next_ms')->default(0);
            $t->bigInteger('oldest_ms')->nullable();
            $t->bigInteger('latest_ms')->nullable();
            $t->json('state');
            $t->timestamps();
            $t->index(['enabled', 'next_ms']);
            $t->index(['kind', 'status']);
        });
        Schema::create('news_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title', 512);
            $t->bigInteger('published_ms')->index();
            $t->bigInteger('first_seen_ms');
            $t->unsignedBigInteger('ref_article');
            $t->boolean('active')->default(true);
            $t->unsignedInteger('precision_ms')->default(1);
            $t->unsignedBigInteger('revision')->default(1);
            $t->string('coverage', 16);
            $t->timestamps(3);
            $t->index(['active', 'published_ms']);
            $t->index('updated_at');
        });
        Schema::create('news_articles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('endpoint_id')->index();
            $t->text('url');
            $t->char('url_hash', 64)->index();
            $t->char('digest', 64)->unique();
            $t->string('title', 512);
            $t->string('language', 12);
            $t->bigInteger('published_ms')->nullable()->index();
            $t->bigInteger('known_ms');
            $t->bigInteger('available_ms');
            $t->unsignedInteger('precision_ms');
            $t->string('label', 20);
            $t->double('score')->nullable();
            $t->boolean('manual')->default(false);
            $t->boolean('historical');
            $t->uuid('event_id')->nullable()->index();
            $t->unsignedBigInteger('report_id')->nullable();
            $t->json('meta');
            $t->json('evidence')->nullable();
            $t->longText('content')->nullable();
            $t->timestamps(3);
            $t->index(['language', 'label', 'id']);
            $t->index(['event_id', 'available_ms']);
        });
        Schema::create('news_match_keys', function (Blueprint $t) {
            $t->uuid('event_id');
            $t->char('term', 40);
            $t->bigInteger('at');
            $t->primary(['event_id', 'term']);
            $t->index(['term', 'at']);
        });
        Schema::create('news_memberships', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('article_id')->index();
            $t->uuid('event_id')->nullable()->index();
            $t->unsignedBigInteger('report_id')->nullable();
            $t->bigInteger('recorded_ms');
            $t->json('decision');
        });
        Schema::create('news_pertinence', function (Blueprint $t) {
            $t->id();
            $t->string('language', 12);
            $t->string('scope', 12);
            $t->json('metrics');
            $t->longText('model');
            $t->timestamps();
            $t->unique(['language', 'scope']);
        });
        Schema::create('news_intake_state', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->longText('value');
        });
        DB::table('news_intake_state')->insert([['key' => 'serial', 'value' => '1'], ['key' => 'paused', 'value' => '0']]);
    }

    public function down(): void
    {
        foreach (['news_intake_state', 'news_pertinence', 'news_memberships', 'news_match_keys', 'news_articles', 'news_events', 'news_endpoints'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
