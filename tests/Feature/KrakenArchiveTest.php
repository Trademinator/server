<?php

use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-04-05 00:00:00 UTC');
    $this->app->useStoragePath(sys_get_temp_dir().'/test-kraken-'.Str::uuid());
    File::ensureDirectoryExists(storage_path());
    config(['archive.enabled' => false]);
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    foreach (['BTC/CAD', 'ETH/CAD'] as $symbol) {
        $market = Market::query()->create(['exchange_id' => $exchange->exchange_id, 'symbol' => $symbol, 'tick_size' => '0.01']);
        MarketSubscription::query()->create(['user_id' => User::factory()->create()->user_id, 'market_id' => $market->market_id, 'active' => $symbol === 'BTC/CAD']);
        MarketFeed::query()->create(['market_id' => $market->market_id, 'selected_period' => '4h']);
    }
    $this->archive = function ($rows) {
        $zip = new ZipArchive;
        $file = storage_path('fixture.zip');
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('XBTCAD_240.csv', $rows);
        $zip->addFromString('ETHCAD_240.csv', $rows);
        $zip->addFromString('XBTCAD_60.csv', $rows);
        $zip->close();

        return file_get_contents($file);
    };
});
afterEach(function () {
    File::deleteDirectory(storage_path());
});

it('imports only active selected feeds, preserves overlaps and replays without revisions', function () {
    $full = ($this->archive)("1767225600,10,12,9,11,1,3\n");
    $quarter = ($this->archive)("1767225600,10,12,9,12,1,3\n1767240000,11,13,10,12,1,3\n");
    $file = 'Kraken_OHLCVT_Full.zip.part00';
    Http::fake(['*SHA256SUMS.txt' => Http::response(hash('sha256', $full).'  '.$file), '*part00' => Http::response($full), '*2026Q1.zip' => Http::response($quarter)]);
    $this->artisan('trademinator:kraken-history')->assertSuccessful();
    expect(Ticker::count())->toBe(2)
        ->and(Ticker::where('symbol', 'BTC/CAD')->where('period', '4h')->count())->toBe(2)
        ->and((float) json_decode(Ticker::orderBy('microtimestamp')->value('payload'))->close)->toBe(11.0);
    $this->artisan('trademinator:kraken-history --retry')->assertSuccessful();
    expect(DB::table('market_history_changes')->count())->toBe(2);
    Http::assertSentCount(3);
});

it('does no network work without active demand', function () {
    MarketSubscription::query()->update(['active' => false]);
    Http::fake();
    $this->artisan('trademinator:kraken-history')->assertSuccessful();
    Http::assertNothingSent();
});

it('rejects corrupt parts and retries unpublished quarters', function () {
    Http::fake(['*SHA256SUMS.txt' => Http::response(str_repeat('0', 64).'  Kraken_OHLCVT_Full.zip.part00'), '*part00' => Http::response('bad'), '*2026Q1.zip' => Http::response('', 404)]);
    $this->artisan('trademinator:kraken-history')->assertFailed();
    expect(Ticker::count())->toBe(0);
    Http::assertSentCount(3);
});
