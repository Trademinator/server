<?php

use App\Domain\News\EventSources;
use App\Domain\News\EventStudy;
use App\Domain\News\ScheduledEvents;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo('2026-01-01 00:00:00 UTC');
    $this->notice = ['id' => 'fork', 'title' => 'Mainnet hard fork', 'url' => 'https://blog.ethereum.org/news', 'assets' => ['ETH'], 'category' => 'protocol_hard_fork', 'date' => '2026-03-02T00:00:00Z'];
    $this->events = app(ScheduledEvents::class);
});
it('rejects unofficial announcements and invalid dates', function (): void {
    expect(fn () => $this->events->record(['url' => 'https://blog.ethereum.org.example.com/fake'] + $this->notice))->toThrow(InvalidArgumentException::class);
    expect(fn () => ScheduledEvents::range('2026-02-29'))->toThrow(InvalidArgumentException::class);
});
it('preserves the information available at each change and cancels future windows', function (): void {
    $id = $this->events->record($this->notice);
    expect($this->events->record($this->notice))->toBe($id);
    $windows = DB::table('scheduled_windows')->pluck('phase');
    expect($windows)->toContain('pre86400', 'post129600', 'notice5')->not->toContain('pre129600');
    $this->travel(1)->day();
    $later = ['date' => '2026-Q3', 'postponed' => true] + $this->notice;
    $this->events->record($later);
    $this->travel(1)->hour();
    $this->events->record(['cancelled' => true] + $later);
    $event = $this->events->calendar('market')[0];
    expect($event['state'])->toBe('cancelled')->and($event['revisions'])->toHaveCount(3)->and($event['revisions'][1]['precision'])->toBe('quarter');
    expect(DB::table('scheduled_windows')->whereNotNull('due')->where('phase', 'like', 'pre%')->count())->toBe(0);
});
it('does not treat estimated block dates as execution', function (): void {
    config(['scheduled.chains' => ['ETH' => 'https://rpc.example.com']]);
    $this->events->record(['height' => 100] + $this->notice);
    $block = fn (int $height, int $seconds): array => ['id' => 1, 'result' => ['hash' => '0x'.str_repeat('a', 64), 'number' => '0x'.dechex($height), 'timestamp' => '0x'.dechex(now()->timestamp + $seconds)]];
    $main = ['id' => 1, 'result' => '0x1'];
    Http::fakeSequence()->push($main)->push($block(90, 0))->push($main)->push($block(105, 180))->push($block(100, 120))->push($block(100, 120));
    app(EventSources::class)->blocks();
    $this->travel(3)->minutes();
    expect($this->events->calendar('m')[0]['state'])->toBe('scheduled');
    app(EventSources::class)->blocks();
    expect($this->events->calendar('m')[0]['state'])->toBe('executed');
});
it('extracts a confirmed fork and scheduled central bank dates', function (): void {
    $src = app(EventSources::class);
    $row = $src->article(['url' => $this->notice['url'], 'title' => 'Ethereum hard fork for 2026-03-02', 'body' => 'Holders will receive a new token', 'date' => '2025-12-31']);
    expect($row['date'])->toBe('2026-03-02')->and($row['category'])->toBe('chain_split');
    $dates = $src->fed('2026 FOMC Meetings<div class="fomc-meeting__month"><strong>January</strong></div><div class="fomc-meeting__date">26-27*</div>', 'https://www.federalreserve.gov/');
    expect($dates[0]['date'])->toBe('2026-01-27');
});
it('counts independent events and excludes the target from every training population', function (): void {
    $rows = [];
    $market = (object) ['symbol' => 'BTC/USD', 'venue' => 'kraken'];
    $x = ['trend' => 0, 'range' => 0, 'volume' => 1, 'direct' => true, 'exchange_match' => false];
    foreach (range(0, 10) as $i) {
        foreach (range(1, 4) as $j) {
            $rows[] = (object) ['anchor' => $i * 10, 'available' => $i * 10 + 2, 'symbol' => 'BTC/USD', 'venue' => 'kraken', 'features' => json_encode(['event_family' => (string) $i] + $x), 'change' => 0.05];
        }
    }
    $score = app(EventStudy::class)->tournament($rows, $market, ['event_family' => '10'] + $x);
    expect($score['history']['general']['events'])->toBe(10)->and($score['winner']['level'])->toBe('specific');
});
it('measures only closed candles for a subscribed market and isolates the API', function (): void {
    $user = User::factory()->create();
    $m = MarketSignal::factory()->create()->market;
    MarketFeed::query()->create(['market_id' => $m->getKey(), 'selected_period' => '5m', 'status' => 'active']);
    $sub = MarketSubscription::query()->create(['market_id' => $m->getKey(), 'active' => true, 'user_id' => $user->getKey()]);
    foreach ([-300 => 100, 0 => 110, 300 => 150] as $delta => $price) {
        Ticker::query()->create(['exchange' => $m->exchange->class, 'symbol' => $m->symbol, 'period' => '5m', 'microtimestamp' => (now()->timestamp + $delta) * 1000, 'payload' => json_encode(['open' => 100, 'high' => 150, 'low' => 99, 'close' => $price, 'volume' => 10])]);
    }
    $this->events->record($this->notice);
    $study = app(EventStudy::class);
    $study->run();
    $this->travel(5)->minutes();
    $study->run();
    expect((float) DB::table('scheduled_samples')->whereNotNull('available')->value('change'))->toEqual(0.1);
    $this->getJson('/api/v1/client/markets/'.$sub->getKey().'/scheduled-events')->assertUnauthorized();
    config(['client.enabled' => true]);
    $path = '/api/v1/client/markets/'.$sub->getKey().'/scheduled-events';
    foreach ([User::factory()->create(), $user] as $owner) {
        $key = 'tmk_'.Str::random(43);
        $owner->clientApiKeys()->create(['label' => 'events', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
        $response = $this->withToken($key)->getJson($path);
        if ($owner->is($user)) {
            $response->assertOk()->assertJsonPath('mode', 'shadow')->assertJsonPath('events.0.state', 'scheduled');
        } else {
            $response->assertNotFound();
        }
    }
});

it('uses official calendar precision without inventing announcement reactions or reimporting known dates', function (): void {
    $calendar = "BEGIN:VEVENT\r\nUID:ca-1\r\nDTSTART:20270127T144500Z\r\nSUMMARY:Interest Rate Announcement\r\nEND:VEVENT";
    $source = app(EventSources::class);
    $rows = $source->calendar($calendar, 'https://www.bankofcanada.ca/content_type/upcoming-events/?feed=ical');
    expect($rows[0]['category'])->toBe('rates')->and($rows[0]['date'])->toBe('2027-01-27T14:45:00+00:00');
    foreach ([1, 2] as $attempt) {
        $this->events->record(['calendar' => true] + $rows[0]);
    }
    expect(DB::table('scheduled_revisions')->count())->toBe(1)->and(DB::table('scheduled_windows')->count())->toBe(29);
    $this->travelTo('2027-01-27 14:45:01 UTC');
    expect($this->events->calendar('m')[0]['state'])->toBe('executed');
});
it('limits day precision and undated notices to supported windows', function (): void {
    $id = $this->events->record(['date' => '2026-07-01'] + $this->notice);
    $phases = DB::table('scheduled_windows')->where('revision_id', $id)->pluck('phase');
    expect($phases)->toContain('pre129600', 'post1440')->not->toContain('pre5', 'post15');
    $id = $this->events->record(['postponed' => true, 'date' => null] + $this->notice);
    expect($this->events->calendar('m')[0]['state'])->toBe('postponed')->and(DB::table('scheduled_windows')->where('revision_id', $id)->count())->toBe(14);
});

it('links an officially rescheduled named fork to its previous announcement', function (): void {
    $source = app(EventSources::class);
    $first = $source->article(['title' => 'Atlas mainnet upgrade on 2026-03-02', 'date' => '2025-12-28', 'url' => 'https://blog.ethereum.org/atlas']);
    $next = $source->article(['title' => 'Atlas mainnet upgrade on 2026-03-02 postponed until 2026-04-08', 'date' => '2025-12-29', 'url' => 'https://blog.ethereum.org/atlas-update']);
    $this->events->record($first);
    $this->events->record($next);
    $this->events->record($first);
    $calendar = $this->events->calendar('m');
    expect($calendar)->toHaveCount(1)->and($calendar[0]['date'])->toBe('2026-04-08')->and($calendar[0]['revisions'])->toHaveCount(2);
});
