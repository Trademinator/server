<?php

use App\Domain\News\NewsMetrics;
use App\Domain\News\WorkerMetrics;
use App\Domain\Operations\PlatformRegistry;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('shares an idempotent baseline switch while keeping workers and news mode unchanged', function () {
    $this->travelTo('2026-12-27 12:00:15 UTC');
    config(['news.mode' => 'off', 'news.baseline' => false, 'queue_management.workers.hostname' => 'tortulio']);
    $registry = app(PlatformRegistry::class);
    $registry->load(true);
    $state = $registry->snapshot();
    $since = now()->timestamp;
    $this->artisan('trademinator:news-baseline --start')->assertSuccessful();
    $this->travel(5)->minutes();
    $this->artisan('trademinator:news-baseline --start')->assertSuccessful();
    config(['news.baseline' => false, 'queue_management.workers.hostname' => 'alma']);
    $registry->load();
    expect(config('news.baseline'))->toBeTrue()
        ->and(config('news.baseline_since'))->toBe($since)
        ->and(config('news.mode'))->toBe('off')
        ->and(config('platform.revision'))->toBe($state['revision'])
        ->and($registry->snapshot()['policy']['pools'])->toBe($state['policy']['pools']);
    $this->artisan('trademinator:news-baseline --status')->expectsOutputToContain('"baseline":true')->assertSuccessful();
    $this->artisan('trademinator:news-baseline --start --stop')->assertFailed();
    $this->artisan('trademinator:news-baseline --stop')->assertSuccessful();
    config(['news.baseline' => true]);
    $registry->load();
    expect(config('news.baseline'))->toBeFalse()
        ->and(DB::table('worker_policy_changes')->where('operation', 'news_baseline')->count())->toBe(2);
    config(['news.mode' => 'observe']);
    $this->artisan('trademinator:news-baseline --start')->assertFailed();
    expect(config('news.mode'))->toBe('observe')->and(config('news.baseline'))->toBeFalse();
});

it('records each worker only once and keeps disconnected hosts separate from measured zeroes', function () {
    $this->travelTo('2026-12-27 10:14:00 UTC');
    config(['news.mode' => 'off', 'news.baseline' => false]);
    $registry = app(PlatformRegistry::class);
    foreach (['tortulio', 'alma', 'petra'] as $host) {
        $registry->register($host);
    }
    DB::table('platform_nodes')->insert(['hostname' => 'api-only', 'roles' => 'api', 'registered_at' => now()]);
    $health = ['memory' => 4096, 'available' => 1024];
    $minute = intdiv(now()->timestamp, 60);
    WorkerMetrics::capture('alma', $health);
    expect(WorkerMetrics::collect($minute)['alma'])->toBeNull();
    config(['news.mode' => 'observe']);
    WorkerMetrics::capture('alma', $health);
    WorkerMetrics::capture('alma', ['memory' => 1, 'available' => 1]);
    WorkerMetrics::capture('tortulio', ['memory' => 4096, 'available' => 4096]);
    $this->travel(1)->minute();
    $data = NewsMetrics::sample();
    expect($data['workers'])->not->toHaveKey('api-only')
        ->and($data['workers']['petra'])->toBeNull()
        ->and($data['workers']['tortulio']['memory_used_mib'])->toBe(0)
        ->and($data['workers']['alma']['memory_used_mib'])->toBe(3072)
        ->and($data['workers']['alma']['memory_pct'])->toEqual(75)
        ->and($data['workers']['alma']['disk_total_mib'])->toBeGreaterThan(0)
        ->and($data['workers']['alma']['disk_pct'])->toBeBetween(0, 100)
        ->and($data['workers']['alma']['cpu_pct'])->toBeNull();
    $this->assertDatabaseHas('news_metrics', ['scope' => 'rollup_15', 'bucket' => $minute]);
    WorkerMetrics::capture('petra', ['memory' => 0, 'available' => 0]);
    $this->travel(1)->minute();
    $next = NewsMetrics::sample();
    expect($next['workers']['petra']['memory_pct'])->toBeNull()
        ->and($next['workers']['alma'])->toBeNull();
    $report = NewsMetrics::summary($minute, $minute + 1)['workers'];
    expect($report['alma']['coverage_pct'])->toEqual(50)
        ->and($report['alma']['memory_used_mib']['avg'])->toEqual(3072)
        ->and($report['alma']['missing_minutes'])->toBe(1)
        ->and($report['tortulio']['memory_pct']['samples'])->toBe(1)
        ->and($report['petra'])->not->toHaveKey('memory_pct');
});

it('uses busy CPU time across consecutive samples and ignores guest duplication, gaps and resets', function () {
    app(PlatformRegistry::class)->register('alma');
    $first = WorkerMetrics::counters("cpu  70 10 20 150 50 0 0 0 20 3\ncpu0 10 2");
    $second = WorkerMetrics::counters("cpu  80 10 30 200 75 2 3 0 30 4\ncpu0 20 4");
    expect($first)->toBe(['total' => 300, 'idle' => 200])
        ->and(WorkerMetrics::counters('cpu0 1 2'))->toBeNull();
    foreach ([1 => $first, 2 => $second, 3 => $first, 5 => $second, 6 => $second] as $minute => $ticks) {
        Cache::put("news:worker:alma:$minute", ['ticks' => $ticks]);
    }
    expect(WorkerMetrics::collect(2)['alma'])->toBe(['cpu_pct' => 25.0])
        ->and(WorkerMetrics::collect(3)['alma']['cpu_pct'])->toBeNull()
        ->and(WorkerMetrics::collect(5)['alma']['cpu_pct'])->toBeNull()
        ->and(WorkerMetrics::collect(6)['alma']['cpu_pct'])->toBeNull();
});

it('freezes only completed minutes from this run and preserves worker coverage and legacy metrics', function () {
    $this->travelTo('2026-12-27 11:00:23 UTC');
    config(['news.mode' => 'off', 'news.baseline' => false]);
    $start = intdiv(now()->timestamp, 60);
    $this->artisan('trademinator:news-baseline --start')->assertSuccessful();
    NewsMetrics::store('minute', $start, ['mode' => 'off', 'http' => 900]);
    $this->travel(1)->minute();
    $this->artisan('trademinator:news-baseline --freeze --minutes=1')->assertFailed();
    NewsMetrics::store('minute', $start + 1, ['mode' => 'off', 'http' => 5, 'workers' => ['alma' => null, 'petra' => null]]);
    $this->travel(1)->minute();
    $this->artisan('trademinator:news-baseline --freeze --minutes=1')->assertFailed();
    NewsMetrics::store('minute', $start + 2, ['mode' => 'off', 'http' => 15, 'workers' => ['alma' => ['cpu_pct' => 25], 'petra' => null]]);
    $this->travel(1)->minute();
    $this->artisan('trademinator:news-baseline --report --minutes=5')->expectsOutputToContain('"minutes":2')->assertSuccessful();
    $this->artisan('trademinator:news-baseline --freeze --minutes=2')->assertSuccessful();
    $this->artisan('trademinator:news-baseline --stop')->assertSuccessful();
    $this->artisan('trademinator:news-baseline --freeze --minutes=3')->assertFailed();
    $saved = json_decode(DB::table('news_metrics')->where('scope', 'baseline')->value('data'), true);
    expect($saved['http']['avg'])->toEqual(10)
        ->and($saved['warnings'])->toContain('petra cpu_pct has 0 of 2 readings.')
        ->and($saved['workers']['alma']['cpu_pct']['p95'])->toBe(25)
        ->and($saved['workers']['alma']['cpu_pct']['samples'])->toBe(1)
        ->and($saved['workers']['petra']['coverage_pct'])->toEqual(0)
        ->and($saved['workers']['petra'])->not->toHaveKey('cpu_pct');
});

it('restricts worker controls to the owner and labels unavailable readings', function () {
    $this->travelTo('2026-12-27 10:00:15 UTC');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'news.mode' => 'off', 'news.baseline' => false]);
    $form = ['operation' => 'baseline', 'enabled' => 1];
    $this->actingAs(User::factory()->create())->post('/owner/news', $form)->assertForbidden();
    $this->actingAs($owner)->postJson('/owner/news', ['operation' => 'baseline'])->assertUnprocessable();
    $this->post('/owner/news', $form)->assertRedirect();
    $this->assertDatabaseHas('worker_policy_changes', ['operation' => 'news_baseline', 'actor' => $owner->getKey()]);
    NewsMetrics::store('minute', intdiv(now()->timestamp, 60) - 1, ['workers' => ['previous-host' => null]]);
    $this->get('/owner/news')->assertOk()->assertSee('No worker samples yet.')->assertDontSee('previous-host');
    $this->travel(2)->minutes();
    NewsMetrics::store('minute', intdiv(now()->timestamp, 60) - 1, ['workers' => [
        'alma' => ['cpu_pct' => 27.5, 'memory_used_mib' => 3072, 'memory_total_mib' => 4096, 'memory_pct' => 75,
            'disk_used_mib' => 5120, 'disk_total_mib' => 10240, 'disk_pct' => 50],
        'petra' => null,
    ]]);
    $this->get('/owner/news')->assertOk()->assertSee('Stop baseline on all workers')
        ->assertSee('alma')->assertSee('27.5%')->assertSee('3,072 / 4,096')->assertSee('5.0 / 10.0')
        ->assertSee('petra')->assertSee('No sample');
    $this->post('/owner/news', ['operation' => 'baseline', 'enabled' => 0])->assertRedirect();
    expect(config('news.baseline'))->toBeFalse();
});
