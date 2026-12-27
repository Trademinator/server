<?php

use App\Domain\News\Intake;
use App\Domain\News\NewsCapacity;
use App\Domain\News\NewsFeatures;
use App\Domain\News\NewsPlanner;
use App\Domain\News\NewsWindows;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

it('profiles synthetic learners without enabling an unmeasured worker and freezes a complete baseline only', function () {
    // Keep the baseline count independent of quarter-hour and hourly rollups.
    $this->travelTo('2026-12-27 12:07:00 UTC');
    config(['news.mode' => 'off']);
    expect(NewsCapacity::available('naive_bayes', 100, 100))->toBeFalse();
    $this->artisan('trademinator:news-benchmark --status')->assertSuccessful();
    $this->artisan('trademinator:news-benchmark --algorithm=naive_bayes --size=XS --child')->assertSuccessful();
    $this->artisan('trademinator:news-baseline')->assertSuccessful();
    $this->artisan('trademinator:news-baseline --freeze --minutes=2')->assertFailed();
    $this->artisan('trademinator:news-baseline --freeze --minutes=1')->assertSuccessful();
    $this->artisan('trademinator:news-readiness --snapshot')->assertSuccessful();
    $this->artisan('trademinator:storage-audit')->assertSuccessful();
    $this->assertDatabaseCount('news_metrics', 3);
    $this->assertDatabaseCount('news_profiles', 0);
});

it('protects feed configuration and review from ordinary subscribers', function () {
    $owner = User::factory()->create();
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $body = ['operation' => 'add', 'family' => 'publication', 'url' => 'https://news.example/atom'];
    $this->actingAs($user)->get('/owner/news')->assertForbidden();
    $this->post('/owner/news', $body)->assertForbidden();
    $this->actingAs($owner)->post('/owner/news', $body)->assertRedirect();
    $this->get('/owner/news')->assertOk()->assertSee('news.example')->assertSee('News Intelligence');
    $this->post('/owner/news', ['operation' => 'source', 'id' => DB::table('news_endpoints')->value('id'), 'enabled' => 0])->assertRedirect();
    $this->assertDatabaseHas('news_endpoints', ['enabled' => false]);
});

it('discovers native periods offline and trains only from clean, mature sparse ranges', function () {
    config(['news.mode' => 'observe', 'news.downloads' => false, 'queue.default' => 'sync']);
    $this->travelTo('2026-12-21 10:15:00 UTC');
    $base = now()->subMinutes(15)->getTimestampMs();
    $market = marketHoursSubscription(User::factory()->create(), 'BTC/USD', 'kraken')->market_id;
    $periods = NewsWindows::periods('kraken');
    expect($periods)->toHaveKeys(['30m', '1h', '4h', '1d', '1w'])->not->toHaveKey('15m');
    $catalogue = ['3600000:0' => ['kraken' => ['1h']]];
    $intake = app(Intake::class);
    $url = 'https://publisher.example';
    $source = DB::table('news_endpoints')->find($intake->register($url, 'project', true));
    $intake->ingest($source, ['title' => 'Ethereum upgrade released', 'url' => $url.'/1', 'time' => $base + 60000]);
    $windows = app(NewsWindows::class);
    $windows->analyze($catalogue, 10);
    $window = DB::table('news_windows')->firstOrFail();
    expect($window->mask)->toBe(15);
    for ($i = -20; $i < 2; $i++) {
        $bar = ['open' => '100', 'high' => '110', 'low' => '95', 'close' => (string) (100 + abs($i % 5)), 'volume' => '100'];
        $t = $base + 3600000 * $i;
        if ($i < 0) {
            DB::table('tickers')->insert(['ticker_id' => (string) Str::uuid(), 'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1h',
                'microtimestamp' => $t, 'payload' => json_encode($bar)]);
        } else {
            DB::table('news_candles')->insert(['market_id' => $market, 'period' => '1h', 'open_ms' => $t, 'bar' => json_encode($bar)]);
        }
    }
    $planner = app(NewsPlanner::class);
    expect($planner->plan($catalogue, 10, false))->toBe(1);
    $obs = DB::table('news_observations')->firstOrFail();
    expect($obs->t1)->toBeNull()->and($obs->t2)->toBeNull()->and(app(NewsFeatures::class)->extract($obs, 'T1'))->not->toBeEmpty();
    $this->travel(46)->minutes();
    expect($planner->plan($catalogue, 10, false))->toBe(1);
    $obs = DB::table('news_observations')->first();
    expect($obs->t1)->toBe('neutral')->and($obs->t2)->toBeNull()->and(app(NewsFeatures::class)->extract($obs, 'T4'))->not->toBeEmpty();
    $this->travel(60)->minutes();
    expect($planner->plan($catalogue, 10, false))->toBe(1);
    $this->assertDatabaseHas('news_observations', ['id' => $obs->id, 't2' => 'neutral', 't3' => 'neutral']);
    $intake->ingest($source, ['title' => 'Kraken adds new spot markets on Monday', 'url' => $url.'/2', 'time' => $base + 3700000]);
    $windows->analyze($catalogue, 10);
    $this->assertDatabaseHas('news_observations', ['id' => $obs->id, 'mask' => 1]);
    $this->assertDatabaseCount('tickers', 20);
    $this->assertDatabaseCount('news_candles', 2);
    $this->assertDatabaseCount('news_gaps', 0);
    $this->artisan('trademinator:news-outcomes estimate')->assertSuccessful();
    $this->artisan('trademinator:news-eligibility coverage')->assertSuccessful();
});

it('learns a different weekly boundary from consecutive exchange rows without reconstructing prices', function () {
    $step = 604800000;
    $phase = 345600000;
    $base = 2600 * $step + $phase;
    $id = (string) Str::uuid();
    DB::table('news_events')->insert(['id' => $id, 'published_ms' => $base, 'first_seen_ms' => $base, 'ref_article' => 1, 'title' => 'Weekly event', 'coverage' => 'verified']);
    $window = (object) ['event_id' => $id, 'step_ms' => $step, 'phase_ms' => $phase, 'c0_ms' => $base];
    $rows = [];
    foreach ([5, 4, 3] as $i) {
        $rows[] = ['microtimestamp' => $base - $phase - $i * $step, 'open' => '99', 'high' => '102', 'low' => '95', 'close' => '101', 'volume' => '35'];
    }
    expect(NewsWindows::confirmGrid('kraken', '1w', $window, array_slice($rows, 0, 2)))->toBeFalse()
        ->and(NewsWindows::confirmGrid('kraken', '1w', $window, $rows))->toBeTrue()
        ->and(NewsWindows::periods('kraken')['1w'])->toBe([$step, 0]);
    $this->assertDatabaseHas('news_dirty', ['event_id' => $id]);
    $this->assertDatabaseCount('news_candles', 0);
});
