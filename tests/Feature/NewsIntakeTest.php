<?php

use App\Domain\News\Intake;
use App\Domain\News\IntakeCollect;
use App\Domain\News\IntakeHttp;
use App\Domain\News\IntakeLearning;
use App\Domain\News\IntakeMatch;
use App\Domain\News\IntakeParser;
use App\Jobs\NewsIntakeWork;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('registers unique sources, enforces the kill switch and pauses only historical work', function (): void {
    Queue::fake();
    config(['news.mode' => 'off']);
    $service = app(Intake::class);
    $id = $service->register('https://publisher.example/feed/?utm_source=ignore#link', 'publication', true, 'feed');
    expect($service->register('https://publisher.example/feed/', 'publication', false, 'feed'))->toBe($id);
    $service->register('https://publisher.example/archive', 'publication', true, 'archive', [], true);
    $this->artisan('trademinator:news-collect live')->assertSuccessful();
    Queue::assertNothingPushed();
    config(['news.mode' => 'observe']);
    $this->artisan('trademinator:news-collect pause')->assertSuccessful();
    $this->artisan('trademinator:news-collect live')->assertSuccessful();
    $this->artisan('trademinator:news-collect live')->assertSuccessful();
    Queue::assertPushed(NewsIntakeWork::class, 1);
    Queue::assertPushedOn('history', NewsIntakeWork::class, fn ($job) => $job->endpoint === $id);
});

it('excludes nonpublic and social sources and unsupported publication dates', function (): void {
    foreach (['https://127.0.0.1/news', 'https://example.com:1234/', 'file:///tmp/article', 'https://private.internal', 'https://x.com/test'] as $url) {
        expect(fn () => IntakeHttp::url($url))->toThrow(RuntimeException::class);
    }
    expect(IntakeParser::date('20250209120000'))->toBe([1739102400000, 1000]);
    expect(IntakeParser::date('2025-02-09T07:00:00-05:00'))->toBe([1739102400000, 1000]);
    expect(IntakeParser::date('now')[0])->toBeNull();
    expect(fn () => app(IntakeParser::class)->parse('<?xml version="1.0"?><!DOCTYPE rss><rss/>', 'https://news.example', 'feed'))->toThrow(RuntimeException::class);
});

it('extracts RSS publication times, follows article links and keeps feed revisions out of the opening snapshot', function (): void {
    $service = app(Intake::class);
    $url = 'https://ether.example/feed/';
    $id = $service->register($url, 'project', true, 'feed');
    $source = DB::table('news_endpoints')->find($id);
    $state = ['assets' => ['ethereum']];
    $doc = '<rss><channel><item><title>Ethereum client patch</title><link>/news/story</link><pubDate>2025-02-09T12:00:00Z</pubDate></item></channel></rss>';
    $collector = app(IntakeCollect::class);
    expect($collector->consume($source, $url, $doc, $state))->toBe(1);
    expect($collector->consume($source, $url, $doc, $state))->toBe(0);
    expect(DB::table('news_articles')->count())->toBe(1);
    $article = DB::table('news_endpoints')->where('kind', 'article')->firstOrFail();
    $state = json_decode($article->state, true);
    $collector->consume($article, $article->url, '<article><h1>Ethereum client patch</h1><p>Updates from much later.</p></article>', $state);
    expect(DB::table('news_events')->count())->toBe(1);
    $event = DB::table('news_events')->firstOrFail();
    expect($service->snapshot($event->id, $event->published_ms - 1))->toBeNull();
    $snapshot = $service->snapshot($event->id, $event->published_ms);
    expect($snapshot['body'])->toBe('')->and($snapshot['assets'])->toBe(['ethereum']);
    expect(DB::table('news_dirty')->where('event_id', $event->id)->exists())->toBeTrue();
});

it('groups syndicated reports by event and revises the earliest time when a report is withdrawn', function (): void {
    $service = app(Intake::class);
    $start = 1739102400000;
    $ids = [];
    foreach (['news', 'archive', 'press'] as $index => $name) {
        $url = 'https://'.$name.'.example';
        $source = DB::table('news_endpoints')->find($service->register($url, 'publication', true));
        $ids[] = $service->ingest($source, ['url' => $url.'/story', 'title' => 'Ethereum developers announce client upgrade',
            'body' => str_repeat("Ethereum developers announce the rollout of a software upgrade \n", 5), 'time' => $start + 1000 * (2 - $index)]);
    }
    expect(DB::table('news_events')->count())->toBe(1);
    $event = DB::table('news_events')->firstOrFail();
    expect($event->published_ms)->toBe($start);
    $service->correct($ids[2], 'irrelevant');
    expect(DB::table('news_events')->find($event->id)->published_ms)->toBe($start + 1000);
    $service->correct($ids[1], 'relevant', 'new');
    expect(DB::table('news_events')->where('active', true)->count())->toBe(2);
    DB::table('news_dirty')->delete();
    $service->correct($ids[0], 'unknown');
    expect($service->snapshot($event->id, $start + 5000))->toBeNull();
    expect(DB::table('news_dirty')->where('event_id', $event->id)->exists())->toBeTrue();
});

it('vetoes a changed action despite matching words, entities and body', function (): void {
    $service = app(Intake::class);
    $body = str_repeat('Ethereum withdrawals are being processed by the exchange. ', 4);
    $a = $service->extract('Kraken suspends Ethereum withdrawals', $body, ['assets' => ['ethereum']]) + ['time' => 1000];
    $b = $service->extract('Kraken resumes Ethereum withdrawals', $body, ['assets' => ['ethereum']]) + ['time' => 2000];
    expect(IntakeMatch::compare($a, $b))->toMatchArray(['conflict' => true, 'merge' => false]);
    expect(IntakeMatch::fingerprint(IntakeMatch::norm("Bitcoin \n price")))->toBe(IntakeMatch::fingerprint('bitcoin price'));
});

it('keeps unknown and mixed articles out of both negative samples and automatic events', function (): void {
    $service = app(Intake::class);
    $id = $service->register('https://sport.example', 'negative', true);
    $source = DB::table('news_endpoints')->find($id);
    $service->ingest($source, ['url' => $source->url.'/a', 'title' => 'Championship starts today', 'time' => 1739102400000]);
    $service->ingest($source, ['url' => $source->url.'/b', 'title' => 'Bitcoin exchange sponsors team', 'time' => 1739102400000]);
    expect(DB::table('news_articles')->orderBy('id')->pluck('label')->all())->toBe(['irrelevant', 'unknown']);
    expect(DB::table('news_events')->exists())->toBeFalse();
    expect(app(IntakeLearning::class)->train('en', 'headline'))->toBeFalse();
});

it('checks live GKG integrity and freshness and never treats a seen date as an exact publisher timestamp', function (): void {
    config(['news.mode' => 'observe', 'gdelt.enabled' => true]);
    $source = 'https://data.gdeltproject.org/gdeltv2/lastupdate.txt';
    config(['gdelt.lastupdate_url' => $source]);
    $ts = now()->utc()->subMinutes(20)->format('YmdHis');
    $name = $ts.'.gkg.csv';
    $path = sys_get_temp_dir().'/news-'.bin2hex(random_bytes(10)).'.zip';
    $record = array_fill(0, 27, '');
    $record[1] = $ts;
    $record[4] = 'https://example.org/story';
    $record[26] = '<PAGE_TITLE>Bitcoin client update</PAGE_TITLE>';
    try {
        $zip = new PharData($path);
        $zip->addFromString($name, implode("\t", $record)."\n");
        unset($zip);
        $body = file_get_contents($path);
    } finally {
        @unlink($path);
    }
    $url = 'https://data.gdeltproject.org/gdeltv2/'.$name.'.zip';
    Http::fake([$source => Http::response(strlen($body).' '.md5($body).' '.$url),
        $url => Http::response($body)]);
    $id = app(Intake::class)->register($source, 'gdelt', false, 'gdelt');
    app(IntakeCollect::class)->run($id);
    app(IntakeCollect::class)->run($id);
    expect(DB::table('news_endpoints')->find($id)->status)->toBe('operational');
    expect(DB::table('news_events')->count())->toBe(1);
    $event = DB::table('news_events')->firstOrFail();
    expect($event->precision_ms)->toBe(900000)->and($event->coverage)->toBe('partial');
    expect(DB::table('news_articles')->firstOrFail()->label)->toBe('unknown');
});

it('validates a Rubix pertinence model on later independent publishers and reloads it for scoring', function (): void {
    $intake = app(Intake::class);
    foreach (['positive', 'negative', 'heldpos', 'heldneg'] as $host) {
        $good = in_array($host, ['positive', 'heldpos']);
        $url = 'https://'.$host.'.example';
        $id = $intake->register($url, $good ? 'publication' : 'negative', true);
        $e = DB::table('news_endpoints')->find($id);
        $held = str_starts_with($host, 'held');
        foreach (range($held ? 48 : 0, $held ? 59 : 47) as $i) {
            $title = ($good ? 'Bitcoin staking blockchain Ethereum coins' : 'Hockey scoreboard tournament win playoffs').' '.$i;
            $intake->ingest($e, ['title' => $title, 'language' => 'en', 'url' => $url.'/story/'.$i, 'time' => 1600000000000 + $i * 345600000]);
        }
    }
    expect(app(IntakeLearning::class)->train('en', 'headline'))->toBeTrue();
    $metrics = json_decode(DB::table('news_pertinence')->firstOrFail()->metrics, true);
    expect($metrics['held'])->toBe(24)->and($metrics['rows'])->toBe(96);
    $incumbent = DB::table('news_pertinence')->value('model');
    $this->travel(30)->days();
    expect(app(IntakeLearning::class)->train('en', 'headline'))->toBeFalse()
        ->and(DB::table('news_pertinence')->value('model'))->toBe($incumbent);
    expect(app(IntakeLearning::class)->score($intake->extract('Bitcoin staking blockchain Ethereum coins', '', [])))->toBeGreaterThan(.89);
});

it('treats an official homepage as a source of labels only after independent confirmation', function (): void {
    $service = app(Intake::class);
    $site = 'https://project.example/';
    $id = $service->register($site, 'project', false, 'root', ['assets' => ['ethereum'], 'origin' => 'ccxt']);
    $q = DB::table('news_endpoints')->where('id', $id);
    expect((bool) $q->value('trusted'))->toBeFalse();
    $service->register($site, 'project', false, 'root', ['assets' => ['another'], 'origin' => 'coingecko']);
    expect((bool) $q->value('trusted'))->toBeFalse();
    $service->register($site, 'project', false, 'root', ['assets' => ['ethereum'], 'origin' => 'coingecko']);
    expect((bool) $q->value('trusted'))->toBeTrue();
});
