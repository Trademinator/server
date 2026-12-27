<?php

use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('projects valid news predictions or matured measurements on initial and historical candles without mixing periods', function () {
    $this->travelTo('2026-12-27 12:00:00 UTC');
    $user = User::factory()->create();
    $market = MarketSignal::factory()->create()->market;
    $feed = MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1h', 'status' => 'active']);
    $sub = MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $day = 86400000;
    $hour = 3600000;
    $week = $day * 7;
    $base = 1797206400000; // 2026-12-14 00:00 UTC
    $event = function (int $at, string $title): string {
        $id = (string) Str::uuid();
        DB::table('news_events')->insert(['id' => $id, 'title' => $title, 'published_ms' => $at, 'first_seen_ms' => $at + 1000,
            'ref_article' => 1, 'coverage' => 'verified', 'precision_ms' => 1, 'active' => true, 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };
    $a = $event($base + 900000, 'First event');
    $b = $event($base + 4 * $day + 900000, 'Competing event');
    $observe = function (string $id, string $period, int $open, int $step, ?string $label, int $mask = 15) use ($market): int {
        return DB::table('news_observations')->insertGetId([
            'event_id' => $id, 'revision' => 1, 'market_id' => $market->getKey(), 'period' => $period,
            'published_ms' => $open + 900000, 'c0_ms' => $open, 'c1_ms' => $open + $step, 'c2_ms' => $open + 2 * $step,
            'mask' => $mask, 'version' => str_repeat('f', 64), 'features' => '{}', 't1' => $label,
            'available1_ms' => $label === null ? null : $open + $step, 'updated_at' => now(),
        ]);
    };
    $first = $observe($a, '1h', $base, $hour, 'bull');
    $observe($a, '1d', $base, $day, 'super_bull');
    $observe($a, '4h', $base, 4 * $hour, 'neutral');
    $observe($a, '1w', $base, $week, 'bear');
    $observe($a, '2h', $base, 2 * $hour, 'bear', 0);
    $observe($b, '1h', $base + 4 * $day, $hour, 'neutral');

    $predict = function (string $outcome, bool $valid, int $offset, bool $qualified = true) use ($first, $market, $base, $day): void {
        $run = DB::table('news_tournaments')->insertGetId(['market_id' => $market->getKey(), 'period' => '1h', 'target' => 'T1',
            'cutoff_ms' => $base - $offset, 'expires_ms' => $base + $day, 'sample' => str_repeat('a', 64),
            'manifest' => '{}', 'status' => 'retired', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('news_predictions')->insert(['run_id' => $run, 'observation_id' => $first, 'target' => 'T1',
            'predicted_ms' => $base + $offset, 'mode' => $qualified ? 'paper' : 'shadow', 'version' => str_repeat('e', 64),
            'qualified' => $qualified, 'valid' => $valid, 'outcome' => $outcome, 'evidence' => '{}']);
    };
    $predict('bear', true, 1800000);
    $predict('bull', false, 1900000);
    $predict('bull', true, 2000000, false);
    $predict('bull', true, $hour); // Too late to be a T1 prediction.
    foreach (['1h', '1d'] as $period) {
        foreach ([$base, $base + 4 * $day] as $open) {
            Ticker::query()->create(['exchange' => $market->exchange->class, 'symbol' => $market->symbol, 'period' => $period,
                'microtimestamp' => $open, 'payload' => json_encode(['open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => 10])]);
        }
    }

    $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('Show news intelligence')
        ->assertDontSee('Recorded signal journal')->assertDontSee('Latest 20 Server observations');
    $response = $this->getJson(route('dashboard.chart', $sub->getKey()))->assertOk()
        ->assertJsonCount(2, 'chart.news_markers')->assertJsonPath('chart.news_markers.0.id', $a)
        ->assertJsonPath('chart.news_markers.0.time', intdiv($base, 1000))
        ->assertJsonPath('chart.news_markers.0.action', 'sell')->assertJsonPath('chart.news_markers.0.source', 'prediction')
        ->assertJsonPath('chart.news_markers.0.mode', 'paper')->assertJsonPath('chart.news_markers.0.qualified', true)
        ->assertJsonPath('chart.news_markers.0.evaluations', [
            ['period' => '1h', 'action' => 'sell', 'source' => 'prediction', 'mode' => 'paper', 'qualified' => true],
            ['period' => '1d', 'action' => 'buy', 'source' => 'measured', 'mode' => null, 'qualified' => false],
        ])->assertJsonPath('chart.news_markers.1.action', 'hold')->assertJsonPath('chart.news_markers.1.evaluations', []);
    $history = $this->getJson(route('dashboard.chart.history', $sub->getKey()).'?'.http_build_query([
        'direction' => 'earliest', 'until_ms' => $response->json('chart.last_closed_at_ms'),
    ]))->assertOk();
    expect($history->json('chart.news_markers'))->toBe($response->json('chart.news_markers'));

    $feed->update(['selected_period' => '1d']);
    $this->getJson(route('dashboard.chart', $sub->getKey()))->assertOk()
        ->assertJsonCount(1, 'chart.news_markers')->assertJsonPath('chart.news_markers.0.action', 'buy')
        ->assertJsonPath('chart.news_markers.0.source', 'measured');

    $this->actingAs(User::factory()->create())->getJson(route('dashboard.chart', $sub->getKey()))->assertNotFound();
});
