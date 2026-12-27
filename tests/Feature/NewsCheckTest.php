<?php

use App\Domain\Commercial\MarketHours;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\News\NewsChecks;
use App\Domain\News\NewsMeasures;
use App\Domain\News\NewsWindows;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

function newsFixtureEvent(int $published, int $precision = 1): object
{
    $data = ['id' => (string) Str::uuid(), 'published_ms' => $published, 'first_seen_ms' => $published + 100, 'ref_article' => 1,
        'precision_ms' => $precision, 'title' => 'Event', 'coverage' => 'verified', 'active' => true, 'revision' => 1, 'updated_at' => now(), 'created_at' => now()];
    DB::table('news_events')->insert($data);

    return (object) $data;
}

function newsFixturePrediction(string $market, int $c0, string $target = 'T1', string $outcome = 'bull', ?int $obs = null): int
{
    $now = now()->getTimestampMs();
    if (! $obs) {
        $event = newsFixtureEvent($c0 + 900000);
        $obs = DB::table('news_observations')->insertGetId(['event_id' => $event->id, 'market_id' => $market, 'period' => '1h',
            'published_ms' => $event->published_ms, 'c0_ms' => $c0, 'c1_ms' => $c0 + 3600000, 'c2_ms' => $c0 + 7200000,
            'version' => str_repeat('e', 64), 'mask' => 15, 'features' => '{}', 'updated_at' => now()]);
    }
    $id = DB::table('news_tournaments')->insertGetId(['market_id' => $market, 'target' => $target, 'period' => '1h', 'cutoff_ms' => $c0 - 10000,
        'expires_ms' => $now + 86400000, 'status' => 'active', 'sample' => str_repeat('a', 64), 'manifest' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('news_predictions')->insert(['run_id' => $id, 'observation_id' => $obs, 'target' => $target, 'predicted_ms' => $now,
        'mode' => 'paper', 'version' => str_repeat('e', 64), 'qualified' => true, 'outcome' => $outcome, 'evidence' => '{}']);

    return $obs;
}

it('isolates half-open horizons and rejects imprecise and late competing events', function () {
    $s = 3600000;
    $base = 100 * $s;
    $a = newsFixtureEvent($base);
    expect(NewsWindows::evaluate($a, $s, 0))->toBe([$base, 15, 'clear']);
    $b = newsFixtureEvent($base + $s);
    expect(NewsWindows::evaluate($a, $s, 0))->toBe([$base, 1, 'overlap_second'])
        ->and(NewsWindows::evaluate($b, $s, 0))->toBe([$base + $s, 15, 'clear']);
    $c = newsFixtureEvent($base + $s - 500, 1000);
    expect(NewsWindows::evaluate($a, $s, 0)[1])->toBe(0)->and(NewsWindows::evaluate($c, $s, 0)[2])->toBe('ambiguous_time');
    NewsWindows::changed($c->id);
    app(NewsWindows::class)->analyze(['3600000:0' => ['kraken' => ['1h']]], 20);
    expect(DB::table('news_windows')->where('mask', '>', 0)->exists())->toBeFalse();
});

it('matures 22 native bars independently and never reads through the first close', function () {
    $s = 3600000;
    $base = 100 * $s;
    $w = (object) ['c0_ms' => $base, 'step_ms' => $s, 'published_ms' => $base + 900000, 'revision' => 1, 'mask' => 15];
    $bars = [];
    for ($i = -20; $i < 2; $i++) {
        $bars[$base + $s * $i] = ['open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => '10'];
    }
    $bars[$base]['close'] = $bars[$base]['high'] = '115';
    $bars[$base + $s]['close'] = $bars[$base + $s]['low'] = '92';
    $first = NewsMeasures::calculate($w, $bars, $base + $s);
    $all = NewsMeasures::calculate($w, $bars, $base + 2 * $s);
    expect($first['t1'])->toBe('super_bull')->and($first['t2'])->toBeNull()
        ->and($all['t2'])->toBe('super_bear')->and($all['t3'])->toBe('super_bear')
        ->and($all['features'])->toBe($first['features'])->and(json_decode($first['features'], true)['exposure'])->toBe(.75);
    unset($bars[$base]);
    $hole = NewsMeasures::calculate($w, $bars, $base + 2 * $s);
    expect($hole['t1'])->toBeNull()->and($hole['t2'])->toBe('super_bear')->and($hole['t3'])->toBeNull();
    $bars[$base - $s]['reconstruction'] = ['method' => 'no_trades'];
    expect(NewsMeasures::calculate($w, $bars, $base + 2 * $s))->toBeNull();
});

it('supersedes the continuation with a neutral update without cancelling a separate horizon', function () {
    $this->travelTo('2026-12-19 12:30:00 UTC');
    config(['news.mode' => 'paper']);
    $now = now()->getTimestampMs();
    $base = $now - 1800000;
    $m = (string) Str::uuid();
    $checks = app(NewsChecks::class);
    $id = newsFixturePrediction($m, $base, 'T3');
    $at = $base + 7205000;
    expect($checks->times([$m], $now))->toBe([$m => [$at => true]]);
    $this->travel(31)->minutes();
    newsFixturePrediction($m, $base, 'T4', 'neutral', $id);
    expect($checks->times([$m], now()->getTimestampMs()))->toBe([]);
    $this->travelTo('2026-12-19 12:30:00 UTC');
    newsFixturePrediction($m, $base, 'T2', 'bear', $id);
    expect($checks->times([$m], $now + 1860000))->toBe([$m => [$at => true]]);
    newsFixtureEvent($base + 5000000);
    expect($checks->times([$m], $now + 1860000))->toBe([]);
});

it('schedules an extra check, soft closes a 4h HOLD once and leaves market state and credits intact', function () {
    $this->travelTo('2024-02-12 00:30:00 UTC');
    $dir = sys_get_temp_dir().'/news-test-'.Str::uuid();
    config(['client.enabled' => true, 'news.mode' => 'paper', 'intelligence.path' => $dir, 'research.path' => $dir.'/research',
        'intelligence.max_signal_age_periods' => 2, 'intelligence.max_signal_age_seconds' => 86400]);
    try {
        $user = User::factory()->create();
        $key = 'tmk_'.Str::random(43);
        $user->clientApiKeys()->create(['label' => 'news', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
        $sub = marketHoursSubscription($user, 'BTC/USD', 'kraken');
        $id = $sub->getKey();
        $market = $sub->market_id;
        $instance = (string) Str::uuid();
        marketHoursFund($user, 3);
        app(MarketHours::class)->claim($user, $id, $instance);
        MarketFeed::query()->updateOrCreate(['market_id' => $market], ['selected_period' => '4h', 'status' => 'active']);
        $now = now()->getTimestampMs();
        $base = $now - 1800000;
        newsFixturePrediction($market, $base);
        $body = ['instance_id' => $instance, 'news' => ['version' => 1, 'instance_id' => $instance,
            'markets' => [['subscription_id' => $id, 'mode' => 'paper', 'next_regular_ms' => $base + 14400000]], 'acks' => []]];
        $path = '/api/v1/client/commercial/heartbeat';
        $this->withHeader('X-Trademinator-Instance', $instance)->withToken($key);
        $this->postJson($path, $body)->assertOk()->assertJsonCount(0, 'meta.news.instructions');
        config(['news.pilots' => [$id]]);
        $timer = $this->postJson($path, $body)->assertOk()->assertJsonCount(1, 'meta.news.instructions')
            ->assertJsonPath('meta.news.instructions.0.execute_at_ms', $base + 3605000)
            ->assertJsonPath('meta.news.instructions.0.selected_period', '4h')->assertJsonMissingPath('meta.news.instructions.0.outcome')
            ->json('meta.news.instructions.0');
        $body['news']['acks'][] = $timer['id'];
        $this->postJson($path, $body)->assertOk()->assertJsonCount(0, 'meta.news.instructions');
        $url = "/api/v1/client/markets/$id/signal-check";
        $request = ['instruction_id' => $timer['id'], 'revision' => 1, 'request_id' => bin2hex(random_bytes(16)), 'mode' => 'paper',
            'instance_id' => $instance, 'period' => '4h', 'observed_at_ms' => $timer['execute_at_ms'], 'partial_candle' => [$base, '100', '102', '99', '101', '40']];
        $this->postJson($url, $request)->assertStatus(409);
        $manifest = IntelligenceFixtures::snapshot(period: '4h');
        $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
        $model = $report['model_id'];
        DB::table('intelligence_heads')->updateOrInsert(['market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '4h')], ['model_id' => $model, 'updated_at' => now()]);
        $record = MarketSignal::query()->create(['market_id' => $market, 'snapshot_key' => hash('sha256', $model), 'period' => '4h',
            'model_id' => $model, 'decision_at_ms' => $base, 'recorded_at_ms' => $now, 'is_change' => true, 'action' => 'hold', 'reason' => 'supported',
            'payload' => ['confidence' => .8]]);
        for ($i = 1; $i <= 32; $i++) {
            DB::table('tickers')->insert(['ticker_id' => (string) Str::uuid(), 'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '4h', 'microtimestamp' => $base - $i * 14400000,
                'payload' => json_encode(['open' => '100', 'high' => '102', 'low' => '99', 'close' => '101', 'volume' => '40'])]);
        }
        $this->travelTo('2024-02-12 01:00:05 UTC');
        $bad = $request;
        $bad['partial_candle'][2] = '90';
        $this->postJson($url, $bad)->assertUnprocessable();
        $reply = $this->postJson($url, $request)->assertOk()->assertJsonPath('news_check_id', $timer['id'])
            ->assertJsonPath('market.signal.prediction_input_basis', 'soft_close')->assertJsonPath('market.signal.model_id', $model)
            ->assertJsonPath('market.signal.decision_at_ms', $timer['execute_at_ms'])->json('market.signal.id');
        $this->postJson($url, $request)->assertOk()->assertJsonPath('market.signal.id', $reply);
        $request['request_id'] = bin2hex(random_bytes(16));
        $this->postJson($url, $request)->assertStatus(409);
        config(['news.mode' => 'off']);
        $this->postJson($url, $request)->assertForbidden();
        expect($record->fresh()->action)->toBe('hold');
        $this->assertDatabaseCount('market_signals', 1);
        $this->assertDatabaseCount('tickers', 32);
        $this->assertDatabaseCount('commercial_market_terms', 1);
    } finally {
        File::deleteDirectory($dir);
    }
});
