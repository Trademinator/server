<?php

namespace Tests\Support;

use App\Domain\Commercial\MarketReadiness;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Adds the minimal commercial protocol dependencies to the isolated COM1 row-lock harness. */
final class MarketHoursDatabase
{
    public static function configure(Manager $database): void
    {
        $connection = $database->getConnection();
        $database->bootEloquent();
        $container = $database->getContainer();
        $container->instance('config', new Repository([
            'database' => ['default' => 'default'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'commercial' => ['cache_store' => 'array', 'heartbeat_seconds' => 900, 'offline_grace_seconds' => 3600, 'activation_bonus_window_seconds' => 86400],
        ]));
        $container->instance('cache', new CacheManager($container));
        // This standalone locking harness contains no ML model tables.
        $container->instance(MarketReadiness::class, \Mockery::mock(MarketReadiness::class)
            ->shouldReceive('ready')->andReturnTrue()->getMock());
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        Container::setInstance($container);
    }

    public static function schema(): void
    {
        Schema::create('commercial_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->timestamp('credits_started_at')->nullable();
        });
        DB::table('commercial_settings')->insert(['id' => 1, 'credits_started_at' => now('UTC')]);
        Schema::create('commercial_acceptances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('document', 40);
            $table->char('digest', 64);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dateTime('email_verified_at')->nullable();
        });
        Schema::create('exchanges', function (Blueprint $table): void {
            $table->uuid('exchange_id')->primary();
            $table->string('class');
        });
        Schema::create('markets', function (Blueprint $table): void {
            $table->uuid('market_id')->primary();
            $table->uuid('exchange_id');
            $table->string('symbol');
        });
        Schema::create('market_feeds', function (Blueprint $table): void {
            $table->uuid('market_id')->primary();
            $table->string('status');
        });
        Schema::create('market_subscriptions', function (Blueprint $table): void {
            $table->uuid('market_subscription_id')->primary();
            $table->uuid('user_id');
            $table->uuid('market_id');
            $table->boolean('active');
        });
        Schema::create('commercial_accounts', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->uuid('fallback_market_id')->nullable();
        });
        Schema::create('commercial_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('target_market_id');
        });
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_16_232720_create_commercial_market_hours.php';
        $migration->up();
    }
}
