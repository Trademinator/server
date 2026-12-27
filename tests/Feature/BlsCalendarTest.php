<?php

use App\Domain\News\BlsCalendar;
use App\Domain\News\EventSources;
use App\Domain\News\ScheduledEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo('2026-12-27 17:00:00 UTC');
    $this->parse = app(EventSources::class)->calendar(...);
    $this->feed = app(BlsCalendar::class);
    $this->denied = static fn (string $url): never => throw new RuntimeException('Robots unavailable');
});

it('seeds timed BLS releases in Eastern time without duplicating simultaneous events', function (): void {
    $report = $this->feed->collect($this->denied, $this->parse);
    expect($report['mode'])->toBe('snapshot')->and($report['upcoming'])->toBe(143);
    $count = DB::table('scheduled_windows')->count();
    $again = $this->feed->collect(static fn (): never => throw new LogicException('Backoff ignored'), $this->parse);
    expect($again['added_from_snapshot'])->toBe(0)->and(DB::table('scheduled_windows')->count())->toBe($count);
    expect(DB::table('scheduled_revisions')->where('start', strtotime('2027-01-13 13:30 UTC'))->count())->toBe(2);
    expect(DB::table('scheduled_revisions')->where('start', strtotime('2027-04-13 12:30 UTC'))->count())->toBeGreaterThan(0);
});

it('preserves live corrections and cancellations across outages and changing UIDs', function (): void {
    $this->feed->collect($this->denied, $this->parse);
    Cache::forget('scheduled:bls:backoff');
    $body = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:1\r\nDTSTART;TZID=America/New_York:20270114T093000\r\nSUMMARY:Consumer Price Index for December 2026\r\nEND:VEVENT\r\nEND:VCALENDAR";
    $report = $this->feed->collect(fn (): string => $body, $this->parse);
    expect($report['live'])->toBe(1)->and($report['upcoming'])->toBe(143);
    $body = str_replace('UID:1', "UID:2\r\nSTATUS:CANCELLED", $body);
    $this->feed->collect(fn (): string => $body, $this->parse);
    $next = $this->feed->collect($this->denied, $this->parse);
    expect($next['upcoming'])->toBe(142)->and(DB::table('scheduled_revisions')->count())->toBe(145);
    expect(DB::table('scheduled_revisions')->where('current', true)->where('start', strtotime('2027-01-14 14:30 UTC'))->count())->toBe(1);
});
it('reports an expired fallback instead of claiming coverage', function (): void {
    $this->travelTo('2028-01-02 00:00:00 UTC');
    expect($this->feed->collect(fn (): string => '<html>denied</html>', $this->parse)['mode'])->toBe('unavailable');
});

it('keeps later scheduled events visible when both official calendars are loaded', function (): void {
    $this->feed->collect($this->denied, $this->parse);
    $events = app(ScheduledEvents::class);
    foreach (range(1, 10) as $id) {
        $events->record(['id' => 'bank-'.$id, 'title' => 'Rates', 'category' => 'rates', 'calendar' => true, 'date' => '2027-01-01', 'url' => 'https://www.bankofcanada.ca/']);
    }
    expect($events->calendar('m'))->toHaveCount(153);
});
