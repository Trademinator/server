<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ModelUnavailable;
use App\Domain\Operations\EffortRouter;
use App\Domain\Operations\PlatformMetrics;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\ProviderBudget;
use App\Domain\Operations\WorkerRegistry;
use App\Jobs\RecordMarketSignal;
use App\Models\ClientApiKey;
use App\Models\User;
use ccxt\kraken;
use GuzzleHttp\Psr7\Request;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\IntelligenceFixtures;

function m8Redis(): void
{
    $port = getenv('QUEUE_TEST_REDIS_PORT');
    if (! extension_loaded('redis') || ! $port || ! ctype_digit($port)) {
        test()->markTestSkipped('Set QUEUE_TEST_REDIS_PORT for isolated Redis acceptance.');
    }
    $connection = ['host' => '127.0.0.1', 'port' => (int) $port, 'database' => 13, 'timeout' => 2, 'read_timeout' => 2];
    config(['database.redis' => ['client' => 'phpredis', 'options' => ['prefix' => 'm8-test:'.Str::uuid().':'], 'default' => $connection, 'cache' => $connection]]);
    test()->redis8 = app('redis')->connection();
}

function m8Cluster(): void
{
    m8Redis();
    $dir = test()->dir8 = sys_get_temp_dir().'/tm-m8-'.Str::uuid();
    app()->useStoragePath($dir);
    File::makeDirectory(storage_path('framework'), 0700, true);
    foreach (['intelligence.path', 'research.path', 'archive.root', 'archive.portable_root'] as $key) {
        config([$key => $dir.'/'.$key]);
        File::makeDirectory(config($key));
    }
    // Both simulated nodes share only the test suite's in-memory SQL connection.
    $sql = DB::connection('sqlite');
    DB::extend('m8-test', fn () => $sql);
    config(['database.connections.m8-test' => config('database.connections.sqlite'), 'database.default' => 'm8-test',
        'app.url' => 'http://localhost', 'queue.default' => 'redis', 'queue_management.workers.hostname' => 'primary',
        'queue_management.workers.ip' => '127.0.0.1', 'platform.distributed' => true, 'platform.grade' => 5,
        'cache.default' => 'redis', 'commercial.cache_store' => 'redis', 'session.driver' => 'redis',
        'intelligence.signals.connection' => 'redis-signals', 'intelligence.tournament.connection' => 'redis-tournament']);
    app(PlatformRelease::class)->check(true);
}

afterEach(function () {
    if (isset($this->redis8)) {
        $keys = $this->redis8->keys('*');
        if ($keys) {
            $this->redis8->client()->rawCommand('DEL', ...$keys);
        }
    }
    if (isset($this->dir8)) {
        config(['database.default' => 'sqlite']);
        File::deleteDirectory($this->dir8);
    }
});

it('enforces workload boundaries even with cached combined routes', function () {
    config(['platform.roles' => 'api', 'client.enabled' => true]);
    $this->getJson('/owner')->assertNotFound();
    $this->getJson('/')->assertNotFound();
    $this->getJson('/up')->assertOk();
    $this->getJson('/api/v1/client/exchanges')->assertUnauthorized();
    $this->artisan('trademinator:queue-work redis --queue=signals')->assertFailed();
    config(['platform.roles' => 'web']);
    $this->getJson('/api/v1/client/exchanges')->assertNotFound();
    config(['platform.roles' => 'worker', 'platform.queues' => 'signals']);
    expect(fn () => app(PlatformNode::class)->assertWorker('redis', ['history']))->toThrow(RuntimeException::class);
    config(['platform.roles' => 'api']);
    expect(fn () => app(PlatformNode::class)->validate())->toThrow(RuntimeException::class);
    config(['platform.roles' => 'bogus', 'platform.queues' => null]);
    expect(fn () => app(PlatformNode::class)->validate())->toThrow(RuntimeException::class);
    config(['platform.roles' => 'scheduler', 'platform.distributed' => true]);
    expect(fn () => app(PlatformNode::class)->validate())->toThrow(RuntimeException::class);
});

it('registers only API and health routes and only local metadata on an API host', function () {
    $dir = $this->dir8 = sys_get_temp_dir().'/tm-m8-'.Str::uuid();
    File::makeDirectory($dir);
    $env = ['PLATFORM_ROLES' => 'api', 'APP_CONFIG_CACHE' => $dir.'/config.php', 'APP_ROUTES_CACHE' => $dir.'/routes.php',
        'APP_ENV' => 'testing', 'PLATFORM_DISTRIBUTED' => 'false', 'PLATFORM_QUEUES' => '(null)', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => ''];
    $run = function (...$args) use ($env) {
        $process = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('artisan'), ...$args], base_path(), $env);

        return $process->mustRun()->getOutput();
    };
    $run('config:cache');
    $run('route:cache');
    $routes = json_decode($run('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR);
    expect(count($routes))->toBeGreaterThan(5);
    foreach ($routes as $route) {
        expect($route['uri'] === 'up' || str_starts_with($route['uri'], 'api/'))->toBeTrue();
    }
    expect($run('schedule:list'))->toContain('refresh-exchanges')->not->toContain('dispatch-market-feeds');
    $links = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), '-r', <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo route('commercial.subscribe',['slug'=>'basic','language'=>'es'],false);
PHP], base_path(), $env);
    expect($links->mustRun()->getOutput())->toBe('/subscribe/basic?language=es');
});

it('retains authenticated results and revocation when a node becomes API only', function () {
    config(['client.enabled' => true]);
    $user = User::factory()->create();
    $secret = 'tmk_'.Str::random(64);
    $key = ClientApiKey::query()->create(['user_id' => $user->getKey(), 'label' => 'platform', 'prefix' => substr($secret, 0, 12), 'secret_hash' => hash('sha256', $secret)]);
    $this->freezeTime();
    $path = '/api/v1/client/exchanges';
    $first = $this->withToken($secret)->getJson($path)->assertOk();
    config(['platform.roles' => 'api']);
    $this->withToken($secret)->getJson($path)->assertOk()->assertJsonPath('exchanges', $first->json('exchanges'));
    $key->forceFill(['revoked_at' => now()])->save();
    $this->withToken($secret)->getJson($path)->assertUnauthorized();
});

it('checks storage proofs, code, shared namespaces and fences the previous deployment', function () {
    m8Cluster();
    $primary = app(PlatformRelease::class);
    config(['queue_management.workers.hostname' => 'second', 'platform.rank' => 2]);
    $second = new PlatformRelease(app(PlatformNode::class));
    expect($second->check())->toBe($primary->version());
    $path = config('research.path').'/.m8-research-path';
    file_put_contents($path, 'damaged');
    expect(fn () => $second->check())->toThrow(RuntimeException::class, 'artifact');
    config(['queue_management.workers.hostname' => 'primary', 'platform.rank' => 1]);
    $primary->check(true);
    expect(fn () => $second->guard())->toThrow(RuntimeException::class, 'Release changed');
    config(['platform.rpm' => config('platform.rpm').',exchange-bitso=1']);
    expect(fn () => $second->check())->toThrow(RuntimeException::class, 'shared settings');
    $this->redis8->del('m8:release');
    $this->getJson('/up')->assertStatus(503);
});

it('elects one scheduler per logical command and minute using real Redis', function () {
    m8Cluster();
    $a = new CacheSchedulingMutex(app('cache'));
    $b = new CacheSchedulingMutex(app('cache'));
    $event = (new Schedule)->exec('php /a/artisan poll')->createMutexNameUsing('framework/schedule-m8-'.sha1('poll'))->onOneServer();
    $other = (new Schedule)->exec('/usr/bin/php8.5 /b/artisan poll')->createMutexNameUsing('framework/schedule-m8-'.sha1('poll'))->onOneServer();
    $now = now();
    expect($a->create($event, $now))->toBeTrue()->and($b->create($other, $now))->toBeFalse()
        ->and($b->create($other, $now->copy()->addMinute()))->toBeTrue();
});

it('paces separate clients against one quota and keeps exchanges independent', function () {
    m8Redis();
    config(['platform.distributed' => true]);
    $a = new ProviderBudget;
    $b = new ProviderBudget;
    $client = $a->attach(new kraken);
    expect($client->check_proxy_url_settings('https://api.kraken.com'))->toBeNull();
    expect($b->waitMilliseconds('exchange-kraken'))->toBeGreaterThan(0)
        ->and($b->waitMilliseconds('exchange-bitso'))->toBe(0);
    $a->request(new Request('GET', 'https://pro-api.coingecko.com/api/v3/coins'));
    expect($b->waitMilliseconds('coingecko'))->toBeGreaterThan(0);
});

it('grades all queue classes, separates delays from compute and protects intermittent workers', function () {
    m8Redis();
    $router = app(EffortRouter::class);
    $fast = ['grade' => 5, 'speed' => 1, 'availability' => 'intermittent', 'limit' => 60];
    $slow = ['grade' => 1, 'speed' => .5, 'availability' => 'stable', 'limit' => null];
    $row = fn ($name) => ['name' => $name, 'class' => 'App\\Jobs\\'.$name, 'manual' => null, 'aged' => false, 'created_at' => now()->timestamp];
    foreach (glob(app_path('Jobs/*.php')) as $file) {
        $e = $router->predict('test', $row(basename($file, '.php')), $fast);
        expect($e['known'])->toBeTrue()->and($e['effort'])->toBeIn([1, 2, 3, 4, 5]);
    }
    foreach (['TrainMarketIntelligence', 'BackfillMarketHistory', 'ImportPortableArchivePart', 'Unknown'] as $name) {
        expect($router->eligible($router->predict('test', $row($name), $fast), $fast, true))->toBeFalse();
    }
    $job = $row('BuildMarketFeatures');
    for ($i = 0; $i < 3; $i++) {
        $router->observe('features', $job['name'], 1, .1, 1, false);
    }
    $e = $router->predict('features', $job, $fast);
    expect($e['effort'])->toBe(1)->and($router->eligible($e, $fast, false))->toBeTrue();
    $router->observe('features', $job['name'], 120, .1, 1, true);
    $e = $router->predict('features', $job, $fast);
    expect($e['effort'])->toBe(1)->and($router->eligible($e, $fast, true))->toBeFalse();
    $router->observe('features', $job['name'], 80, 70, 1, true);
    $e = $router->predict('features', $job, $fast);
    expect($e['effort'])->toBe(5)->and($router->eligible($e, $slow, false))->toBeFalse()
        ->and($router->eligible($e, $slow, true))->toBeTrue();
    config(['platform.grade' => 5]);
    $this->redis8->setex('m8:ready:default:2', 4, '1');
    $small = $row('CollectMarketFeed');
    expect($router->select('default', [$small]))->toBeNull();
    $small['aged'] = true;
    expect($router->select('default', [$small])['name'])->toBe('CollectMarketFeed');
});

it('drains before reservation and redelivers the same signal following worker loss', function () {
    m8Cluster();
    $registry = app(WorkerRegistry::class);
    $lease = $registry->acquire('redis-signals', ['signals'], '1');
    $registry->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    $queue = Queue::connection('redis-signals');
    $queue->push(new RecordMarketSignal((string) Str::uuid()), '', 'signals');
    $node = app(PlatformNode::class);
    $node->drain('primary', true);
    expect($queue->pop('signals'))->toBeNull();
    $node->drain('primary', false);
    $job = $queue->pop('signals');
    expect($job->attempts())->toBe(1);
    $this->travel(1199)->seconds();
    expect($queue->pop('signals'))->toBeNull();
    $this->travel(2)->seconds();
    $retry = $queue->pop('signals');
    expect($retry->uuid())->toBe($job->uuid())->and($retry->attempts())->toBe(2);
    $router = app(EffortRouter::class);
    $router->begin(new JobProcessing('redis-signals', $retry));
    $router->finish(new JobAttempted('redis-signals', $retry));
    expect(app(PlatformMetrics::class)->summary()['wait.signals']['n'])->toBe(1);
    $retry->delete();
    expect($queue->pop('signals'))->toBeNull();
});

it('keeps long scheduled passes unique and off the API and signals pools', function () {
    m8Cluster();
    foreach (['archive' => 'archive', 'audit' => 'history', 'kraken' => 'history'] as $task => $queue) {
        $before = Queue::connection('redis')->size($queue);
        $this->artisan('trademinator:dispatch-maintenance '.$task)->assertSuccessful();
        $this->artisan('trademinator:dispatch-maintenance '.$task)->assertSuccessful();
        expect(Queue::connection('redis')->size($queue))->toBe($before + 1);
    }
    expect(Queue::connection('redis-signals')->size('signals'))->toBe(0);
    expect(fn () => app(PlatformNode::class)->assertWorker('redis', ['signals']))->toThrow(RuntimeException::class);
});

it('verifies a published model across two mount paths and rejects a damaged copy', function () {
    m8Cluster();
    config(['intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false]);
    $this->travelTo('2024-01-01 04:05:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $id = $report['model_id'];
    $store = app(ModelStore::class);
    $store->verify($id);
    $path = $this->dir8.'/api-models';
    symlink(config('intelligence.path'), $path);
    config(['platform.roles' => 'api', 'intelligence.path' => $path, 'queue_management.workers.hostname' => 'api-test']);
    (new PlatformRelease(app(PlatformNode::class)))->check();
    $reader = app(ModelStore::class);
    $reader->verify($id);
    file_put_contents($reader->path($id), 'damaged');
    expect(fn () => $reader->verify($id))->toThrow(ModelUnavailable::class);
});

it('allows only an owner to pause known hosts and automatically expires a pause', function () {
    m8Cluster();
    app(PlatformMetrics::class)->scheduler(true);
    expect(app(PlatformMetrics::class)->schedulers()[1]['host'])->toBe('primary');
    app(WorkerRegistry::class)->acquire('redis', ['default'], '1');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'operations.queue_backlog_connections' => ['redis']]);
    $path = '/owner/queue-backlog/host';
    $this->actingAs(User::factory()->create())->postJson($path, ['host' => 'primary', 'action' => 'drain'])->assertForbidden();
    $this->actingAs($owner)->postJson($path, ['host' => 'other', 'action' => 'drain'])->assertNotFound();
    $this->actingAs($owner)->post($path, ['host' => 'primary', 'action' => 'drain'])->assertRedirect();
    expect($this->redis8->ttl('m8:drain:primary'))->toBeGreaterThan(3500);
    $this->get('/owner/queue-backlog')->assertOk()->assertSee('Resume primary')->assertSee('BogoMIPS')->assertSee('Last shared task start');
    $this->post($path, ['host' => 'primary', 'action' => 'resume'])->assertRedirect();
    expect(app(PlatformNode::class)->drained())->toBeFalse();
});

it('measures authenticated request and signal start delays during concurrent Rubix tree fits', function () {
    m8Cluster();
    config(['client.enabled' => true]);
    $user = User::factory()->create();
    $secret = 'tmk_'.Str::random(64);
    $user->clientApiKeys()->create(['label' => 'load', 'prefix' => substr($secret, 0, 12), 'secret_hash' => hash('sha256', $secret)]);
    $registry = app(WorkerRegistry::class);
    $lease = $registry->acquire('redis-signals', ['signals'], '1');
    $registry->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    $queue = Queue::connection('redis-signals');
    $router = app(EffortRouter::class);
    $load = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), '-r', <<<'LOAD'
require 'vendor/autoload.php';
for ($i=0;$i<500;$i++) {
    $samples[]=[$i%13,$i%77,$i%101,$i%67];
    $labels[]=$i%3===0?'A':'B';
}
$data=new \Rubix\ML\Datasets\Labeled($samples,$labels);
$end=microtime(true)+30;
do {
    $tree=new \Rubix\ML\Classifiers\ClassificationTree(6);
    $tree->train($data);
    echo "fit\n";
} while (microtime(true)<$end);
LOAD], base_path());
    $load->start();
    try {
        expect($load->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'fit'."\n")), $load->getErrorOutput())->toBeTrue();
        for ($i = 0; $i < 20; $i++) {
            $queue->push(new RecordMarketSignal((string) Str::uuid()), '', 'signals');
            $this->withToken($secret)->getJson('/api/v1/client/exchanges')->assertOk();
            $job = $queue->pop('signals');
            $router->begin(new JobProcessing('redis-signals', $job));
            $job->fire();
            $router->finish(new JobAttempted('redis-signals', $job));
        }
        expect($load->isRunning())->toBeTrue();
        $summary = app(PlatformMetrics::class)->summary();
        expect($summary['wait.signals']['n'])->toBe(20)->and($summary['api']['n'])->toBe(20);
        if (getenv('M8_PRINT_TIMINGS') === '1') {
            fwrite(STDOUT, json_encode($summary, JSON_THROW_ON_ERROR).PHP_EOL);
        }
    } finally {
        $load->stop(1);
    }
});
