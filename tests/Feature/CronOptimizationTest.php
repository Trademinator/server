<?php

use App\Domain\Intelligence\SignalJournal;
use App\Domain\MarketData\HistoryChanges;
use App\Domain\MarketData\MarketHistoryBackfill;
use App\Jobs\RecordMarketSignal;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('paces older history without an age cutoff', function () {
    $this->travelTo('2026-12-18 12:00:00 UTC');
    foreach ([0 => 5, 1 => 15, 7 => 30, 31 => 60, 93 => 120, 185 => 240, 365 => 480, 732 => 960, 1462 => 1440] as $days => $minutes) {
        expect(MarketHistoryBackfill::intervalMinutes(now()->subDays($days)->getTimestampMs()))->toBe($minutes);
    }
});

it('ignores observation metadata and decimal padding but detects corrections', function () {
    $bar = ['open' => '1', 'high' => '2', 'low' => '0.5', 'close' => '1.5', 'volume' => '10'];
    expect(HistoryChanges::sameBar($bar, ['close' => '1.50', 'updated_at' => 99] + $bar))->toBeTrue()
        ->and(HistoryChanges::sameBar($bar, ['volume' => '10.00000000001'] + $bar))->toBeFalse();
});

it('skips an unchanged shared signal and recovers a changed period', function () {
    config(['queue.default' => 'database', 'intelligence.signals.connection' => null]);
    Queue::fake();
    $fixture = MarketSignal::factory()->create();
    $market = $fixture->market;
    $fixture->delete();
    $feed = MarketFeed::create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    MarketSubscription::create(['user_id' => User::factory()->create()->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    (new RecordMarketSignal($market->getKey()))->handle(app(SignalJournal::class));
    $this->artisan('trademinator:dispatch-market-signals')->assertSuccessful();
    Queue::assertNotPushed(RecordMarketSignal::class);
    $feed->update(['selected_period' => '1h']);
    $this->artisan('trademinator:dispatch-market-signals')->assertSuccessful();
    Queue::assertPushed(RecordMarketSignal::class, 1);
});
