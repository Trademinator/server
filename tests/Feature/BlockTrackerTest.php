<?php

use App\Domain\News\EventSources;
use App\Domain\News\EventStudy;
use App\Domain\News\ScheduledEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-27 12:00:00 UTC');
    config(['scheduled.chains' => ['BTC' => 'https://btc.example.com']]);
    $this->events = app(ScheduledEvents::class);
    $this->sources = app(EventSources::class);
    $this->notice = ['id' => 'sample', 'category' => 'halving', 'title' => 'Bitcoin halving', 'assets' => ['BTC'], 'url' => 'https://bitcoin.org/news', 'height' => 1000];
    $this->head = fn (int $blocks): array => ['id' => 1, 'result' => ['chain' => 'main', 'blocks' => $blocks, 'time' => now()->timestamp, 'initialblockdownload' => false]];
});

it('tracks bitcoin time and waits for six confirmations before using the exact header', function (): void {
    $this->events->record($this->notice);
    $hash = str_repeat('a', 64);
    $target = now()->timestamp + 590;
    Http::fakeSequence()->push(($this->head)(999))->push(($this->head)(1004))->push(($this->head)(1005))
        ->push(['id' => 1, 'result' => $hash])->push(['id' => 1, 'result' => ['hash' => $hash, 'height' => 1000, 'time' => $target, 'confirmations' => 6]]);
    expect($this->sources->blocks()['BTC']['updated'])->toBe(1);
    $estimated = $this->events->calendar('m')[0];
    expect($estimated['seconds_remaining'])->toBe(600);
    $this->travel(11)->minutes();
    expect($this->sources->blocks()['BTC']['waiting'])->toBe(1);
    app(EventStudy::class)->run();
    expect($this->events->calendar('m')[0]['state'])->toBe('scheduled');
    expect($this->sources->blocks()['BTC']['updated'])->toBe(1);
    $this->events->record($this->notice);
    $confirmed = $this->events->calendar('m')[0];
    expect($confirmed['state'])->toBe('executed')->and($confirmed['start'])->toBe($target)->and($confirmed['block_hash'])->toBe($hash);
    Http::assertSentCount(5);
});

it('isolates a wrong network and reports health without a private endpoint', function (): void {
    config(['scheduled.chains' => ['ETH' => 'https://eth.example.com/secret', 'BTC' => 'https://btc.example.com']]);
    Http::fakeSequence()->push(['id' => 1, 'result' => '0x5'])->push(($this->head)(960));
    $this->events->record($this->notice);
    $report = $this->sources->blocks();
    expect($report['ETH']['status'])->toBe('unavailable')->and($report['BTC']['updated'])->toBe(1)
        ->and(json_encode($report))->not->toContain('secret');
});
it('leaves a cancelled event and ambiguous chain alone', function (): void {
    $this->events->record(['cancelled' => true] + $this->notice);
    $this->events->record(['id' => 'other', 'chain' => null] + $this->notice);
    Http::fakeSequence()->push(($this->head)(999));
    expect($this->sources->blocks()['BTC']['tracked'])->toBe(0);
    expect(DB::table('scheduled_revisions')->count())->toBe(2);
});
it('rejects stale heads, unavailable services and mismatched headers without executing', function (): void {
    $this->events->record($this->notice);
    $stale = ($this->head)(1005);
    $stale['result']['time'] -= 8000;
    $hash = str_repeat('b', 64);
    Http::fakeSequence()->push($stale)->push([], 503)->push(($this->head)(1006))->push(['id' => 1, 'result' => $hash])
        ->push(['id' => 1, 'result' => ['hash' => $hash, 'height' => 999, 'time' => now()->timestamp, 'confirmations' => 8]]);
    expect($this->sources->blocks()['BTC']['status'])->toBe('unavailable')
        ->and($this->sources->blocks()['BTC']['status'])->toBe('unavailable')
        ->and($this->sources->blocks()['BTC']['status'])->toBe('partial')
        ->and(DB::table('scheduled_revisions')->count())->toBe(1);
});

it('waits for Ethereum finality and ignores estimates after a postponement', function (): void {
    config(['scheduled.chains' => ['ETH' => 'https://eth.example.com']]);
    $notice = ['assets' => ['ETH'], 'url' => 'https://blog.ethereum.org/network', 'title' => 'Ethereum network upgrade', 'category' => 'protocol_hard_fork'] + $this->notice;
    $this->events->record($notice);
    $block = fn (int $h): array => ['id' => 1, 'result' => ['number' => '0x'.dechex($h), 'timestamp' => '0x'.dechex(now()->timestamp), 'hash' => '0x'.str_repeat('a', 64)]];
    $main = ['id' => 1, 'result' => '0x1'];
    Http::fakeSequence()->push($main)->push($block(1010))->push($block(999))->push($main)->push($block(1100));
    expect($this->sources->blocks()['ETH']['waiting'])->toBe(1);
    $this->events->record(['postponed' => true] + $notice);
    expect($this->sources->blocks()['ETH']['tracked'])->toBe(0)->and($this->events->calendar('m')[0]['state'])->toBe('postponed');
});
