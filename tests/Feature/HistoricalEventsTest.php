<?php

use App\Domain\MarketData\HistoryChanges;
use App\Domain\News\EventArchive;
use App\Domain\News\HistoricalSources;
use App\Domain\News\HistoricalStudy;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-27 00:00:00 UTC');
    $this->archive = app(EventArchive::class);
    $this->n = ['id' => 'dao', 'title' => 'Event', 'url' => 'https://blog.ethereum.org/example', 'category' => 'chain_split', 'date' => '2026-12-25T00:00:00Z', 'assets' => ['ETH']];
});
it('seeds once without publishing historical notices', function () {
    config(['history_backfill.enabled' => true]);
    $this->artisan('trademinator:event-history seed')->assertSuccessful();
    $count = DB::table('sei_events')->count();
    $this->artisan('trademinator:event-history seed')->assertSuccessful();
    expect($count)->toBeGreaterThan(400)->and(DB::table('sei_events')->count())->toBe($count)->and(DB::table('scheduled_revisions')->count())->toBe(0);
});
it('uses only evidence available by the anchor', function () {
    expect(fn () => $this->archive->save(['url' => 'https://example.org'] + $this->n))->toThrow(InvalidArgumentException::class);
    $this->archive->save($this->n);
    $get = fn () => $this->archive->windows(json_decode(DB::table('sei_events')->value('evidence'), true));
    expect($get())->toHaveKey('post5')->not->toHaveKey('pre5');
    $this->archive->save($this->n, strtotime('2026-12-24 UTC'));
    expect($get())->toHaveKey('pre1440')->not->toHaveKey('pre2880');
    $this->archive->save(['cancelled' => true] + $this->n);
    expect(DB::table('sei_events')->count())->toEqual(0);
});
it('requires historical headers for height countdowns', function () {
    $n = ['height' => 1920000, 'executed' => true] + $this->n;
    $this->archive->save($n, strtotime('2026-12-23 UTC'));
    $get = fn () => $this->archive->windows(json_decode(DB::table('sei_events')->value('evidence'), true));
    expect($get())->not->toHaveKey('pre60');
    $at = strtotime('2026-12-24 22:51 UTC');
    $this->archive->save(['checkpoints' => [60 => ['time' => $at]]] + $n, strtotime('2026-12-23 UTC'));
    expect($get()['pre60'][0])->toBe($at);
});
it('measures closed candles once for active markets and refreshes on correction', function () {
    $m = MarketSignal::factory()->create()->market;
    MarketFeed::query()->create(['market_id' => $m->getKey(), 'selected_period' => '5m', 'status' => 'active']);
    MarketSubscription::query()->create(['market_id' => $m->getKey(), 'active' => true, 'user_id' => User::factory()->create()->getKey()]);
    $anchor = strtotime($this->n['date']);
    foreach ([-300 => 100, 0 => 110, 300 => 150] as $delta => $price) {
        Ticker::query()->create(['exchange' => $m->exchange->class, 'symbol' => $m->symbol, 'period' => '5m', 'microtimestamp' => ($anchor + $delta) * 1000, 'payload' => json_encode(['open' => 100, 'high' => 150, 'low' => 99, 'close' => $price, 'volume' => 10])]);
    }
    $this->archive->save($this->n);
    $study = app(HistoricalStudy::class);
    $study->plan();
    $study->plan();
    expect($study->run(false))->toBeTrue()->and($study->run(false))->toBeFalse()->and((float) DB::table('sei_samples')->where('phase', 'post5')->value('change'))->toEqual(0.1);
    app(HistoryChanges::class)->record($m->getKey(), '5m', $anchor * 1000, $anchor * 1000);
    $study->plan();
    expect($study->run(false))->toBeTrue()->and(DB::table('sei_samples')->where('phase', 'post5')->count())->toBe(1);
});

it('checks mainnet before accepting an archived Ethereum header and resumes after failure', function () {
    DB::table('sei_sources')->insert(['source' => 'ETH:1920000', 'due' => 0, 'checkpoint' => '{}']);
    config(['scheduled.chains.ETH' => 'https://example.org']);
    $header = ['number' => '0x1d4c00', 'timestamp' => '0x'.dechex(1469020840), 'hash' => '0x'.str_repeat('a', 64)];
    Http::fakeSequence()->push(['id' => 1, 'result' => '0x2'])->push(['id' => 1, 'result' => '0x1'])->push(['id' => 1, 'result' => $header]);
    $source = app(HistoricalSources::class);
    $source->advance();
    expect(DB::table('sei_sources')->value('error'))->not->toBeNull();
    $this->travel(25)->hours();
    $source->advance();
    expect(json_decode(DB::table('sei_sources')->value('checkpoint'), true)['headers'][0]['height'])->toBe(1920000)->and(DB::table('sei_events')->count())->toBe(0);
});
it('excludes a superseded date and never projects its replacement backwards', function () {
    $time = strtotime($this->n['date']);
    $old = ['start' => $time - 86400, 'known' => $time - 604800] + $this->n;
    $new = ['start' => $time, 'known' => $time - 3600] + $this->n;
    $this->archive->save($this->n, $new['known'], [$old, $new]);
    $windows = $this->archive->windows(json_decode(DB::table('sei_events')->value('evidence'), true));
    expect($windows)->toHaveKey('pre60')->not->toHaveKey('pre1440');
});
