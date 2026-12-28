<?php

use App\Domain\News\CryptoFeeds;
use App\Domain\News\EventSources;
use App\Domain\News\IntakeHttp;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo('2026-12-27 18:00:00 UTC');
    $this->feeds = [];
    $this->requested = [];
    $this->refresh = function (): array {
        $fetch = function (string $url): string {
            $this->requested[] = $url;

            return $this->feeds[$url] ?? throw new RuntimeException('Unavailable');
        };

        return app(CryptoFeeds::class)->collect($fetch, app(EventSources::class)->article(...));
    };
});

it('takes the schedule and assets only from the official migration notice and deduplicates calendar entries', function (): void {
    $link = 'https://www.icon.foundation/blog/2026/network';
    $desk = CryptoFeeds::DESK.'sunset-deadlines.json';
    $item = ['status' => 'upcoming', 'official_url' => $link, 'title' => 'Untrusted', 'deadline_at' => '2027-12-25T00:00:00Z', 'from_token' => 'FAKE'];
    $this->feeds[$desk] = json_encode(['dataset' => 'sunset-deadlines', 'rows' => [$item, $item, ['official_url' => 'https://www.icon.foundation.evil.example/blog/2026/network'] + $item]]);
    $this->feeds[$link] = '<html><h1>ICON Migration</h1><main>The final ICX → SODA migration deadline is December 31, 2026.</main></html>';
    $report = ($this->refresh)();
    expect($report[$desk]['confirmed'])->toBe(1)->and(array_count_values($this->requested)[$link])->toBe(1)->and(implode(' ', $this->requested))->not->toContain('evil.example');
    ($this->refresh)();
    expect(DB::table('scheduled_revisions')->count())->toBe(1);
    $notice = json_decode(DB::table('scheduled_revisions')->value('notice'), true);
    expect($notice['title'])->toBe('ICON Migration')->and($notice['date'])->toBe('2026-12-31')->and($notice['assets'])->toBe(['ICX', 'SODA'])->and($notice['url'])->toBe($link);
});
it('rejects unverified calendars, unavailable sources and testnet-only notices', function (): void {
    $desk = CryptoFeeds::DESK.'upgrades.json';
    $url = 'https://blog.ethereum.org/2026/09/17/upgrade';
    $this->feeds[$desk] = json_encode(['dataset' => 'upgrades', 'rows' => [['status' => 'scheduled', 'source_url' => $url, 'eta_at' => '2027-01-26'], ['status' => 'scheduled', 'source_url' => 'https://www.icon.foundation/blog/2026/missing'], ['status' => 'scheduled', 'source_url' => 'https://blog.ethereum.org/redirect?target=example']]]);
    $this->feeds[$url] = '<html><h1>Network hard fork</h1><main>Testnet activation on 2027-01-26. Mainnet is TBD.</main></html>';
    $report = ($this->refresh)();
    expect($report[$desk]['confirmed'])->toBe(0)->and($report['crypto_verification']['errors'])->toBe(1)->and(implode(' ', $this->requested))->not->toContain('redirect');
    $this->assertDatabaseCount('scheduled_revisions', 0);
});
it('reads scheduled Atom starts separately from update timestamps and ignores ordinary incidents', function (): void {
    $url = 'https://status.bitso.com/history.atom';
    $entry = '<entry><title>BTC maintenance</title><link href="https://status.bitso.com/incidents/abc"/><published>2027-01-05T22:30:00Z</published><updated>2026-12-23T01:00:00Z</updated><content>THIS IS A SCHEDULED EVENT</content></entry>';
    $this->feeds[$url] = '<feed>'.$entry.str_replace(['abc', 'THIS IS A SCHEDULED EVENT'], ['other', 'Unplanned incident'], $entry).'</feed>';
    ($this->refresh)();
    $notice = json_decode(DB::table('scheduled_revisions')->sole()->notice, true);
    expect($notice['exchange'])->toBe('bitso')->and($notice['start'])->toBe(strtotime('2027-01-05T22:30Z'))->and($notice['published'])->toBe(strtotime('2026-12-23T01:00Z'));
    $this->feeds[$url] = '<feed>'.str_replace('THIS IS A SCHEDULED EVENT', 'Cancelled - update', $entry).'</feed>';
    ($this->refresh)();
    expect(json_decode(DB::table('scheduled_revisions')->where('current', true)->sole()->notice, true)['cancelled'])->toBeTrue();
});
it('confirms a Binance time from matching official details and excludes derivatives', function (): void {
    $code = str_repeat('a', 32);
    $title = 'Binance Will Delist ABC';
    $item = ['title' => $title, 'code' => $code, 'releaseDate' => 1798000000000];
    $this->feeds[CryptoFeeds::BINANCE] = json_encode(['data' => ['catalogs' => [['catalogId' => 161, 'articles' => [$item, ['title' => 'Binance Futures Will Delist DEF', 'code' => str_repeat('b', 32)] + $item]]]]]);
    $url = 'https://www.binance.com/bapi/composite/v1/public/cms/article/detail/query?articleCode='.$code;
    $data = ['title' => $title, 'code' => $code, 'publishDate' => 1798000000000, 'body' => json_encode(['child' => [['text' => 'Binance will cease trading at 2027-01-01 03:00 (UTC).']]])];
    $this->feeds[$url] = json_encode(['data' => ['code' => 'wrong'] + $data]);
    ($this->refresh)();
    $this->assertDatabaseCount('scheduled_revisions', 0);
    $this->feeds[$url] = json_encode(['data' => $data]);
    ($this->refresh)();
    expect(DB::table('scheduled_revisions')->sole()->start)->toBe(strtotime('2027-01-01T03:00Z'))->and(implode(' ', $this->requested))->not->toContain(str_repeat('b', 32));
});

it('respects query-only exclusions on official feeds without appending an empty query', function (): void {
    $rules = "User-agent: *\nAllow: /\nDisallow: /*?\nDisallow: /api/";
    expect(IntakeHttp::allowsPath('https://ndax.io/blog/feed.xml', $rules))->toBeTrue()
        ->and(IntakeHttp::allowsPath('https://ndax.io/blog/feed.xml?x=1', $rules))->toBeFalse()
        ->and(IntakeHttp::allowsPath('https://ndax.io/api/private', $rules))->toBeFalse();
});
it('does not invent assets or intraday times for date-only Bybit announcements', function (): void {
    $link = 'https://announcements.bybit.com/en-US/article/bybit-token-removal/';
    $this->feeds[CryptoFeeds::BYBIT] = json_encode(['retCode' => 0, 'result' => ['list' => [['url' => $link, 'title' => 'Bybit to Delist 2 Token(s) on Dec 31, 2026', 'publishTime' => 1798000000000]]]]);
    $this->feeds[CryptoFeeds::DESK.'delistings.json'] = json_encode(['dataset' => 'delistings', 'rows' => [['phase' => 'upcoming', 'source_url' => $link, 'symbol' => 'FAKE', 'trade_end_at' => '2027-01-01T09:00:00Z']]]);
    ($this->refresh)();
    $n = json_decode(DB::table('scheduled_revisions')->sole()->notice, true);
    expect($n['precision'])->toBe('day')->and($n['date'])->toBe('2026-12-31')->and($n['assets'])->toBe([]);
});
