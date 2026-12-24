<?php

use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\QueuePriority;
use App\Domain\Operations\WorkerPolicy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('imports only numeric resource settings from active legacy lines', function () {
    $cron = <<<'CRON'
#* * * * * dieu php artisan trademinator:queue-work redis --queue=intelligence --slot=9
* * * * * dieu /usr/bin/nice -n 10 php -d memory_limit=1024M artisan trademinator:queue-work redis --queue=intelligence --slot=1 --memory=448
* * * * * dieu /usr/bin/nice -n 10 php -d memory_limit=1024M artisan trademinator:queue-work redis --queue=intelligence --slot=2 --memory=448
* * * * * dieu php -d memory_limit=1024M artisan trademinator:queue-work redis-tournament --pool=tournament --slot=1 --memory=384
CRON;
    $resources = WorkerPolicy::import($cron, WorkerPolicy::defaults());
    expect($resources['php'])->toBe(1024)
        ->and($resources['queues']['intelligence'])->toBe(['count' => 2, 'memory' => 448, 'nice' => 10])
        ->and($resources['queues']['tournament']['count'])->toBe(1);
    foreach (['', str_replace('slot=2', 'slot=1', $cron), str_replace('pool=tournament', 'pool=custom', $cron)] as $bad) {
        expect(fn () => WorkerPolicy::import($bad, WorkerPolicy::defaults()))->toThrow(RuntimeException::class);
    }
});

it('validates the shared policy before accepting it', function () {
    $p = WorkerPolicy::initial();
    foreach (['heartbeat' => 30, 'lost' => 90, 'lease' => 60, 'overdue' => 10, 'batch' => 9, 'claims' => 21, 'priority' => 2, 'probe' => 91, 'gzip' => 0, 'rows' => 999, 'signal_retry' => 1199, 'tournament_retry' => 900] as $field => $bad) {
        $input = $p;
        $input['settings'][$field] = $bad;
        expect(fn () => WorkerPolicy::global($input, 0))->toThrow(ValidationException::class);
    }
    foreach (['timeout' => 901, 'sleep' => 0, 'wait' => 5, 'tries' => 0, 'empty' => 2, 'lifetime' => 0] as $field => $bad) {
        $input = $p;
        $input['pools']['signals'][$field] = $bad;
        expect(fn () => WorkerPolicy::global($input, 0))->toThrow(ValidationException::class);
    }
    $resources = WorkerPolicy::defaults();
    foreach (['memory' => 512, 'count' => -1, 'nice' => 20] as $field => $bad) {
        $input = $resources;
        $input['queues']['signals'][$field] = $bad;
        expect(fn () => WorkerPolicy::resources($input))->toThrow(ValidationException::class);
    }
    unset($p['pools']['signals']);
    expect(fn () => WorkerPolicy::apply($p, 'test'))->toThrow(RuntimeException::class);
});

it('edits shared and local settings as owner only, rejects stale saves and records the audit', function () {
    $registry = app(PlatformRegistry::class);
    config(['queue_management.workers.hostname' => 'tortulio']);
    $registry->load(true);
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $url = '/owner/queue-backlog/worker-policy';
    $state = $registry->snapshot();
    $policy = $state['policy'];
    $policy['settings']['rows'] = 2000;
    $policy['settings']['priority'] = 0;
    $policy['settings']['signal_retry'] = 1800;
    $policy['settings']['heartbeat'] = 7;
    $policy['pools']['commercial']['wait'] = 67;
    $policy['pools']['archive']['wait'] = 8000;
    $data = ['revision' => $state['revision'], 'scope' => 'global', 'policy' => $policy];
    $this->actingAs(User::factory()->create())->putJson($url, $data)->assertForbidden();
    $this->actingAs($owner)->get('/owner/queue-backlog')->assertOk()->assertSee('Save shared worker settings')->assertSee('Save process limits for tortulio');
    $this->putJson($url, ['policy' => []] + $data)->assertUnprocessable();
    $this->put($url, $data)->assertRedirect();
    $this->putJson($url, $data)->assertStatus(409);
    $resources = WorkerPolicy::defaults();
    $resources['ip'] = '192.0.2.123';
    $resources['queues']['intelligence']['count'] = 3;
    $form = ['scope' => 'host', 'host' => 'tortulio', 'revision' => $state['revision'] + 1, 'policy' => $resources];
    $this->putJson($url, ['host' => 'bogus'] + $form)->assertNotFound();
    $this->put($url, $form)->assertRedirect();
    $registry->load();
    expect(config('queue_management.workers.ip'))->toBe('192.0.2.123')
        ->and(config('platform.worker_resources.queues.intelligence.count'))->toBe(3)
        ->and(config('queue_management.priority_enabled'))->toBeFalse()
        ->and(config('queue_management.workers.heartbeat_seconds'))->toBe(7)
        ->and(config('queue.connections.redis-signals.retry_after'))->toBe(1800)
        ->and(config('archive.portable_part_max_rows'))->toBe(2000)
        ->and(config('archive.portable_read_max_rows'))->toBe($state['policy']['archive_read_rows'])
        ->and(app(QueuePriority::class)->agingSeconds('commercial'))->toBe(67)
        ->and(app(QueuePriority::class)->agingSeconds('archive'))->toBe(8000)
        ->and(DB::table('worker_policy_changes')->whereIn('operation', ['policy', 'resources'])->where('actor', $owner->getKey())->count())->toBe(2);
    $this->artisan('trademinator:node-run --preview')->expectsOutputToContain('intelligence-3')->assertSuccessful();
});

it('imports the primary queue timings once and rejects conflicting slots', function () {
    $line = '* * * * * apache php artisan trademinator:queue-work redis --queue=intelligence --slot=1 --stop-when-empty --max-time=50 --timeout=15000 --tries=5';
    $pools = WorkerPolicy::initial()['pools'];
    $actual = WorkerPolicy::poolTimings("# $line\n$line", $pools);
    expect($actual['intelligence']['timeout'])->toBe(15000)
        ->and($actual['intelligence']['tries'])->toBe(5)
        ->and($actual['intelligence']['empty'])->toBe(1)
        ->and($actual['signals'])->toBe($pools['signals']);
    expect(fn () => WorkerPolicy::poolTimings($line."\n".str_replace('15000', '1200', $line), $pools))->toThrow(RuntimeException::class);
});
