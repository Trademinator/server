<?php

use App\Domain\MarketData\TickerHistoryCache;
use App\Repositories\TickerRepository;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;

// Exercise real commits outside RefreshDatabase's enclosing transaction.
beforeEach(function () {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.history' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'archive.enabled' => false, 'market_data.history_cache.enabled' => true, 'market_data.history_cache.store' => 'array']);
    DB::setDefaultConnection('history');
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    (require database_path('migrations/2025_11_28_135552_create_tickers_table.php'))->up();
});

afterEach(function () {
    DB::setDefaultConnection($this->previousConnection);
    DB::purge('history');
});

it('reuses bounded decoded OHLCV ranges and invalidates them after writes', function () {
    config([
        'archive.enabled' => false,
        'market_data.history_cache.enabled' => true,
        'market_data.history_cache.store' => 'array',
        'market_data.history_cache.ttl_seconds' => 30,
        'market_data.history_cache.max_rows' => 2000,
    ]);

    $repository = app(TickerRepository::class);
    $from = 1_700_000_000_000;
    $repository->saveTickers('kraken', 'BTC/USD', '1m', [
        ['microtimestamp' => $from, 'open' => '100', 'high' => '102', 'low' => '99', 'close' => '101', 'volume' => '5'],
        ['microtimestamp' => $from + 60000, 'open' => '101', 'high' => '103', 'low' => '100', 'close' => '102', 'volume' => '6'],
    ]);

    $first = iterator_to_array(
        $repository->streamHistory('kraken', 'BTC/USD', '1m', $from, $from + 60000),
        true
    );
    expect($first[$from]['close'])->toBe('101');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $cached = iterator_to_array(
        $repository->streamHistory('kraken', 'BTC/USD', '1m', $from, $from + 60000),
        true
    );
    expect($cached)->toBe($first)
        ->and(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();
    $repository->saveTickers('kraken', 'BTC/USD', '1m', [
        ['microtimestamp' => $from, 'open' => '100', 'high' => '104', 'low' => '99', 'close' => '103', 'volume' => '7'],
    ]);

    $corrected = iterator_to_array(
        $repository->streamHistory('kraken', 'BTC/USD', '1m', $from, $from + 60000),
        true
    );
    expect($corrected[$from]['close'])->toBe('103');
});

it('does not materialize oversized history ranges into the shared cache', function () {
    config([
        'market_data.history_cache.enabled' => true,
        'market_data.history_cache.store' => 'array',
        'market_data.history_cache.max_rows' => 2,
    ]);

    expect(app(TickerHistoryCache::class)->shouldCacheRange('1m', 0, 180000))->toBeFalse();
});

it('keys timestamp pages by their upper time boundary', function () {
    config([
        'archive.enabled' => false,
        'market_data.history_cache.enabled' => true,
        'market_data.history_cache.store' => 'array',
        'market_data.history_cache.ttl_seconds' => 30,
    ]);

    $repository = app(TickerRepository::class);
    $first = 1_700_000_000_000;
    $second = $first + 60000;
    $repository->saveTickers('kraken', 'BTC/USD', '1m', [
        ['microtimestamp' => $first, 'open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => '1'],
        ['microtimestamp' => $second, 'open' => '100', 'high' => '102', 'low' => '99', 'close' => '101', 'volume' => '1'],
    ]);

    expect($repository->pageTimestamps('kraken', 'BTC/USD', '1m', 'latest', null, $first, 10))
        ->toBe([$first]);
    expect($repository->pageTimestamps('kraken', 'BTC/USD', '1m', 'latest', null, $second, 10))
        ->toBe([$first, $second]);
});

it('fences late cache fills across a shared market correction', function (string $scope) {
    $cache = app(TickerHistoryCache::class);
    $key = fn () => $cache->key('kraken', 'BTC/USD', '1m', $scope);
    $old = $key();
    expect($old)->toBeString();
    $cache->invalidate('kraken', 'BTC/USD', '1m');
    $fresh = $key();
    $cache->write($fresh, 2);
    $cache->write($old, 1);
    expect($cache->read($key()))->toBe(2);
})->with(['latest', 'page:fixture', 'range:0:60000']);

it('bypasses transactional snapshots and rotates only on commit', function () {
    $cache = app(TickerHistoryCache::class);
    $key = fn () => $cache->key('kraken', 'BTC/USD', '1m', 'latest');
    $initial = $key();
    DB::beginTransaction();
    $cache->invalidate('kraken', 'BTC/USD', '1m');
    expect($key())->toBeNull();
    DB::rollBack();
    expect($key())->toBe($initial);
    DB::transaction(fn () => $cache->invalidate('kraken', 'BTC/USD', '1m'));
    expect($key())->not->toBe($initial);
});

it('streams exact keyset pages with a missing cache store and gaps', function () {
    config(['market_data.history_cache.store' => 'offline']);
    $repository = app(TickerRepository::class);
    $rows = [];
    for ($i = 0; $i < 1001; $i++) {
        $ms = 1700000000000 + 120000 * $i;
        $rows[$ms] = ['microtimestamp' => $ms, 'close' => (string) $i];
    }
    $repository->saveTickers('kraken', 'BTC/USD', '1m', array_values($rows));
    expect(iterator_to_array($repository->streamHistory('kraken', 'BTC/USD', '1m')))->toBe($rows)
        ->and($repository->latestTimestamp('kraken', 'BTC/USD', '1m'))->toBe($ms);
});

it('never caches partial or unexpectedly dense candle ranges', function () {
    $repository = app(TickerRepository::class);
    $cache = app(TickerHistoryCache::class);
    $repository->saveTickers('kraken', 'BTC/USD', '1m', [
        ['microtimestamp' => 60000, 'close' => '1'], ['microtimestamp' => 90000, 'close' => '2'], ['microtimestamp' => 120000, 'close' => '3'],
    ]);
    $key = $cache->key('kraken', 'BTC/USD', '1m', 'range:60000:120000');
    $stream = fn () => $repository->streamHistory('kraken', 'BTC/USD', '1m', 60000, 120000);
    expect($stream()->current()['close'])->toBe('1')->and($cache->read($key))->toBeNull();
    config(['market_data.history_cache.max_rows' => 2]);
    expect(iterator_to_array($stream()))->toHaveCount(3)->and($cache->read($key))->toBeNull();
    config(['market_data.history_cache.max_rows' => 3]);
    expect(iterator_to_array($stream()))->toBe($cache->read($key));
});
