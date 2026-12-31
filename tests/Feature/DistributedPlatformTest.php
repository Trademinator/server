<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ModelUnavailable;
use App\Domain\News\WorkerMetrics;
use App\Domain\Operations\EffortRouter;
use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformMetrics;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\ProviderBudget;
use App\Domain\Operations\ServerOptions;
use App\Domain\Operations\TrainingSettings;
use App\Domain\Operations\WorkerCapacity;
use App\Domain\Operations\WorkerQueueRoles;
use App\Domain\Operations\WorkerRegistry;
use App\Domain\Operations\WorkloadProfile;
use App\Jobs\EvaluateTournamentStep;
use App\Jobs\RecordMarketSignal;
use App\Jobs\TrainMarketIntelligence;
use App\Models\ClientApiKey;
use App\Models\User;
use ccxt\kraken;
use GuzzleHttp\Psr7\Request;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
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
    DB::table('platform_settings')->where('id', 1)->update(['server_options' => ServerOptions::seal([
        'INTELLIGENCE_PATH' => config('intelligence.path'), 'RESEARCH_PATH' => config('research.path'),
        'ARCHIVE_PATH' => config('archive.root'), 'ARCHIVE_PORTABLE_PATH' => config('archive.portable_root'),
        'HUMAN_TREND_TRAINING_ENABLED' => config('human_training.trend_enabled'),
        'INTELLIGENCE_COINGECKO_INSIGHT_ENABLED' => config('intelligence.coingecko_insight.enabled'),
    ])]);
    // Both simulated nodes share only the test suite's in-memory SQL connection.
    $sql = DB::connection('sqlite');
    DB::extend('m8-test', fn () => $sql);
    config(['database.connections.m8-test' => config('database.connections.sqlite'), 'database.default' => 'm8-test',
        'app.url' => 'http://localhost', 'queue.default' => 'redis', 'queue_management.workers.hostname' => 'primary',
        'queue_management.workers.ip' => '127.0.0.1', 'platform.distributed' => true, 'platform.grade' => 5,
        'cache.default' => 'redis', 'commercial.cache_store' => 'redis', 'session.driver' => 'redis',
        'intelligence.signals.connection' => 'redis-signals', 'intelligence.tournament.connection' => 'redis-tournament']);
    DB::table('worker_queue_roles')->insert(['hostname' => 'primary', 'queues' => '["default","signals"]']);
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
    config(['platform.roles' => 'api']);
    expect(fn () => app(PlatformNode::class)->assertWorker('redis', ['history']))->toThrow(RuntimeException::class);
    config(['platform.roles' => 'bogus']);
    expect(fn () => app(PlatformNode::class)->validate())->toThrow(RuntimeException::class);
    config(['platform.roles' => 'scheduler', 'platform.distributed' => true]);
    expect(fn () => app(PlatformNode::class)->validate())->toThrow(RuntimeException::class);
});

it('registers only API and health routes and only local metadata on an API host', function () {
    $dir = $this->dir8 = sys_get_temp_dir().'/tm-m8-'.Str::uuid();
    File::makeDirectory($dir);
    touch($dir.'/node.sqlite');
    $env = ['PLATFORM_ROLES' => 'web', 'APP_CONFIG_CACHE' => $dir.'/config.php', 'APP_ROUTES_CACHE' => $dir.'/routes.php',
        'APP_ENV' => 'testing', 'PLATFORM_DISTRIBUTED' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dir.'/node.sqlite', 'DB_URL' => ''];
    $run = function (...$args) use ($env) {
        $process = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('artisan'), ...$args], base_path(), $env);

        return $process->mustRun()->getOutput();
    };
    $run('config:cache');
    $run('migrate', '--force', '--path=database/migrations/2026_12_24_034231_create_platform_settings_table.php', '--path=database/migrations/2026_12_24_160847_add_training_limits_to_platform_settings_table.php', '--path=database/migrations/2026_12_24_161729_add_worker_policy_to_platform_settings_table.php', '--path=database/migrations/2026_12_31_230000_move_server_options_to_platform_settings.php');
    $pdo = new PDO('sqlite:'.$dir.'/node.sqlite');
    $pdo->prepare("insert or replace into platform_nodes(hostname,roles,registered_at) values (?,'api',CURRENT_TIMESTAMP)")->execute([app(PlatformNode::class)->hostname()]);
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
    $this->get('/owner/queue-backlog')->assertOk()->assertSee('Release integrity')->assertSee('Recent SQL publications')->assertSee('Resume primary')->assertSee('MiB free')->assertDontSee('BogoMIPS')->assertSee('Last shared task start');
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

it('lets Petra see an empty intelligence queue while Alma and Tux can reserve its jobs', function () {
    m8Cluster();
    $queue = Queue::connection('redis');
    $node = app(PlatformNode::class);
    $workers = app(WorkerRegistry::class);
    $switch = function ($host) use ($workers) {
        config(['queue_management.workers.hostname' => $host]);
        $lease = $workers->acquire('redis', ['intelligence'], '1');
        $workers->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    };
    $switch('petra');
    $queue->push(new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', 'one'), '', 'intelligence');
    $queue->push(new TrainMarketIntelligence('kraken', 'ETH/USD', '1m', 'two'), '', 'intelligence');
    $key = $queue->key('intelligence');
    $before = $this->redis8->lrange($key, 0, -1);
    $this->artisan('trademinator:queue-work redis --pool=intelligence --stop-when-empty')->assertSuccessful();
    expect($queue->pop('intelligence'))->toBeNull()
        ->and($this->redis8->lrange($key, 0, -1))->toEqual($before)
        ->and($this->redis8->zcard($key.':reserved'))->toBe(0)
        ->and($this->redis8->llen($key.':notify'))->toBe(2);
    foreach (['alma', 'tux'] as $index => $host) {
        $switch($host);
        $job = $queue->pop('intelligence');
        expect($job->uuid())->toBe(json_decode($before[$index], true)['uuid'])->and($job->attempts())->toBe(1);
        $job->delete();
    }
    config(['queue_management.workers.hostname' => 'new-worker']);
    expect($node->queues())->toBe([]);
});

it('caches roles in Redis and applies owner changes to the next poll without disturbing reservations', function () {
    m8Cluster();
    $roles = app(WorkerQueueRoles::class);
    $workers = app(WorkerRegistry::class);
    $lease = $workers->acquire('redis', ['intelligence'], '1');
    $workers->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    $queue = Queue::connection('redis');
    $queue->push(new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', 'one'), '', 'intelligence');
    $queue->push(new TrainMarketIntelligence('kraken', 'ETH/USD', '1m', 'two'), '', 'intelligence');
    expect($queue->pop('intelligence'))->toBeNull();
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($roles->snapshot()['queues'])->toContain('signals')->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $url = '/owner/queue-backlog/assignments';
    $data = ['host' => 'primary', 'revision' => 1, 'queues' => ['intelligence']];
    $this->actingAs(User::factory()->create())->putJson($url, $data)->assertForbidden();
    $this->actingAs($owner)->putJson($url, ['queues' => ['invalid']] + $data)->assertUnprocessable();
    $this->put($url, $data)->assertRedirect();
    expect($this->redis8->exists($roles->key()))->toBeFalsy();
    $first = $queue->pop('intelligence');
    expect($first)->not->toBeNull();
    $this->putJson($url, $data)->assertStatus(409);
    $this->put($url, ['host' => 'primary', 'revision' => 2])->assertRedirect();
    expect($queue->pop('intelligence'))->toBeNull()
        ->and($this->redis8->zcard($queue->key('intelligence').':reserved'))->toBe(1);
    $first->delete();
    expect($queue->size('intelligence'))->toBe(1);
});

it('rejects a revoked grant between selection and the atomic claim', function () {
    m8Cluster();
    $roles = app(WorkerQueueRoles::class);
    $workers = app(WorkerRegistry::class);
    $lease = $workers->acquire('redis-signals', ['signals'], '1');
    $workers->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    $queue = Queue::connection('redis-signals');
    $queue->push(new RecordMarketSignal((string) Str::uuid()), '', 'signals');
    $this->redis8->setEventDispatcher(app('events'));
    $changed = false;
    Event::listen(CommandExecuted::class, function ($event) use (&$changed, $roles) {
        if (strtolower($event->command) === 'lindex' && ! $changed) {
            $changed = true;
            $roles->replace('primary', [], 1);
        }
    });
    expect($queue->pop('signals'))->toBeNull()->and($changed)->toBeTrue()
        ->and($this->redis8->llen($queue->key('signals')))->toBe(1);
});

it('prints one universal cron without a hostname list or env generator', function () {
    $cron = (new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('scripts/m8-node.php'), 'cron']))->mustRun()->getOutput();
    expect(trim($cron))->toContain('artisan trademinator:node-run ')->not->toContain('PLATFORM_', '--pool=', 'schedule:run', "\n");
});

it('counts only registered workers and assigns persistent scheduler ranks once', function () {
    m8Redis();
    config(['queue.default' => 'redis']);
    $registry = app(PlatformRegistry::class);
    expect($registry->snapshot()['workers'])->toBe(0);
    foreach (['tortulio', 'andres', 'alma', 'tux', 'petra', 'extra'] as $i => $host) {
        config(['queue_management.workers.hostname' => strtoupper($host).'.okay.com.mx']);
        $registry->load(true);
        $registry->load(true);
        expect(app(PlatformNode::class)->hostname())->toBe($host)
            ->and(config('platform.rank'))->toBe($i < 3 ? $i + 1 : null)
            ->and(config('platform.distributed'))->toBe($i > 0)
            ->and($registry->snapshot()['workers'])->toBe($i + 1);
        if ($host === 'petra') {
            expect(app(PlatformNode::class)->intermittent())->toBeTrue()->and(config('platform.max_seconds'))->toBe(60);
        }
    }
    expect(app(PlatformNode::class)->queues())->toBe([]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $registry->load(true);
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('lets owners edit profiles, invalidate Redis and return to one registered worker', function () {
    m8Redis();
    config(['queue.default' => 'redis']);
    $registry = app(PlatformRegistry::class);
    $registry->register('tortulio');
    $registry->register('petra');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $url = '/owner/queue-backlog/profile';
    $data = ['host' => 'petra', 'roles' => ['worker'], 'availability' => 'intermittent', 'max_seconds' => 35, 'grade' => 'auto', 'revision' => $registry->snapshot()['revision']];
    $this->actingAs(User::factory()->create())->putJson($url, $data)->assertForbidden();
    $this->actingAs($owner)->get('/owner/queue-backlog')->assertOk()->assertSee('Save profile');
    $this->putJson($url, ['roles' => ['scheduler']] + $data)->assertUnprocessable();
    $this->putJson($url, ['max_seconds' => 0] + $data)->assertUnprocessable();
    $this->put($url, $data)->assertRedirect();
    expect($this->redis8->exists(PlatformRegistry::KEY))->toBeFalsy();
    $this->putJson($url, $data)->assertStatus(409);
    config(['queue_management.workers.hostname' => 'petra']);
    $registry->load();
    expect(config('platform.max_seconds'))->toBe(35)->and(config('platform.distributed'))->toBeTrue();
    $registry->update(['revision' => config('platform.revision'), 'roles' => ['api']] + $data);
    $registry->load();
    expect(config('platform.distributed'))->toBeFalse()->and(app(PlatformNode::class)->has('worker'))->toBeFalse();
});

it('boots cached Artisan configuration with real Redis and ignores legacy machine settings', function () {
    m8Redis();
    $dir = $this->dir8 = sys_get_temp_dir().'/tm-m8-'.Str::uuid();
    File::makeDirectory($dir);
    touch($dir.'/node.sqlite');
    $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dir.'/node.sqlite', 'DB_URL' => '',
        'APP_CONFIG_CACHE' => $dir.'/config.php', 'APP_ROUTES_CACHE' => $dir.'/routes.php',
        'QUEUE_CONNECTION' => 'redis', 'REDIS_PORT' => getenv('QUEUE_TEST_REDIS_PORT'), 'REDIS_HOST' => '127.0.0.1', 'REDIS_URL' => '', 'REDIS_DB' => 13,
        'REDIS_PREFIX' => config('database.redis.options.prefix'), 'WORKER_HOSTNAME' => 'stale.invalid', 'PLATFORM_DISTRIBUTED' => 'true', 'PLATFORM_ROLES' => 'api', 'PLATFORM_MAX_SECONDS' => '99',
        'INTELLIGENCE_MAX_SECONDS' => '172800', 'INTELLIGENCE_JOB_TIMEOUT' => '15000', 'RESEARCH_DATASET_MAX_SECONDS' => '14400', 'REDIS_QUEUE_RETRY_AFTER' => '720'];
    $run = fn (...$args) => (new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('artisan'), ...$args], base_path(), $env))->mustRun()->getOutput();
    $run('config:cache');
    $run('migrate', '--force', '--path=database/migrations/2026_12_23_220649_create_worker_queue_roles_table.php', '--path=database/migrations/2026_12_24_034231_create_platform_settings_table.php', '--path=database/migrations/2026_12_24_160847_add_training_limits_to_platform_settings_table.php', '--path=database/migrations/2026_12_24_161729_add_worker_policy_to_platform_settings_table.php', '--path=database/migrations/2026_12_31_230000_move_server_options_to_platform_settings.php');
    $env['INTELLIGENCE_MAX_SECONDS'] = '86400';
    $env['INTELLIGENCE_JOB_TIMEOUT'] = '90000000';
    $env['RESEARCH_DATASET_MAX_SECONDS'] = '540';
    $env['REDIS_QUEUE_RETRY_AFTER'] = '99000000';
    $run = fn (...$args) => (new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('artisan'), ...$args], base_path(), $env))->mustRun()->getOutput();
    $run('config:cache');
    $probe = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), '-r', <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo json_encode([config('platform.training_limits'),config('intelligence.max_seconds'),config('research.dataset_max_seconds'),config('intelligence.job_timeout'),config('queue.connections.redis.retry_after')]);
PHP], base_path(), $env);
    [$stored,$algorithm,$dataset,$timeout,$retry] = json_decode($probe->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($stored)->toEqual(['algorithm_seconds' => 172800, 'job_timeout_floor' => 15000, 'dataset_seconds' => 14400, 'redis_retry_floor' => 720])
        ->and($algorithm)->toBe(172800)->and($dataset)->toBe(14400)->and($timeout)->toBeLessThan(90000000)
        ->and($retry)->toBe($timeout + 300);
    $first = json_decode($run('trademinator:platform', 'register'), true, flags: JSON_THROW_ON_ERROR);
    expect($first)->toMatchArray(['registered' => true, 'distributed' => false, 'node' => strtolower(explode('.', gethostname())[0]), 'max_seconds' => 60])
        ->and(json_decode($run('trademinator:platform', 'register'), true))->toEqual($first)
        ->and($this->redis8->exists(PlatformRegistry::KEY))->toBeTruthy();
});

it('promotes a standby automatically and keeps retired workers out of the count', function () {
    $registry = app(PlatformRegistry::class);
    foreach (['tortulio', 'andres', 'alma', 'tux'] as $host) {
        $registry->register($host);
    }
    $set = function ($host, $roles) use ($registry) {
        $registry->update(['host' => $host, 'roles' => $roles, 'grade' => 'auto', 'availability' => 'stable', 'max_seconds' => 60, 'revision' => $registry->snapshot()['revision']]);
    };
    expect(fn () => $set('tux', ['scheduler', 'worker']))->toThrow(ValidationException::class);
    $set('tortulio', ['web', 'api', 'worker']);
    $set('tux', ['scheduler', 'worker']);
    $set('alma', []);
    $registry->register('alma');
    $state = $registry->snapshot();
    expect($state['nodes']['andres']['scheduler_rank'])->toBe(1)
        ->and($state['nodes']['tux']['scheduler_rank'])->toBe(2)
        ->and($state['workers'])->toBe(3)
        ->and($state['nodes']['alma']['roles'])->toBe('');
});

it('blocks an old worker at reservation even when its previous queue grants are reloaded', function () {
    m8Cluster();
    $registry = app(PlatformRegistry::class);
    $registry->register('primary');
    $registry->register('tux');
    $registry->load();
    // Publish after switching the fixture to SQL-managed training settings.
    app(PlatformRelease::class)->check(true);
    $workers = app(WorkerRegistry::class);
    $lease = $workers->acquire('redis-signals', ['signals'], '1');
    $workers->attach($lease['worker_id'], $lease['slot_key'], $lease['owner'], posix_getppid());
    $queue = Queue::connection('redis-signals');
    $queue->push(new RecordMarketSignal('one'), '', 'signals');
    $registry->update(['host' => 'primary', 'roles' => ['web', 'api', 'scheduler'], 'grade' => 'auto', 'availability' => 'stable', 'max_seconds' => 60, 'revision' => config('platform.revision')]);
    $registry->snapshot();
    expect($queue->pop('signals'))->toBeNull()->and($queue->size('signals'))->toBe(1);
});

it('joins a new worker automatically before polling even an unassigned pool', function () {
    m8Cluster();
    $token = app(PlatformRelease::class)->token();
    config(['queue_management.workers.hostname' => 'new-worker', 'platform.roles' => 'worker']);
    app()->forgetInstance(PlatformRelease::class);
    $this->artisan('trademinator:queue-work redis --pool=default --timeout=600 --stop-when-empty')->assertSuccessful();
    $path = storage_path('framework/m8-new-worker.json');
    expect(json_decode(file_get_contents($path), true)['token'])->toBe($token)
        ->and(app(PlatformNode::class)->queues())->toBe([])
        ->and($this->redis8->get('m8:release'))->toBe($token);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $next = new PlatformRelease(app(PlatformNode::class));
    $next->ensureJoined();
    expect($next->token())->toBe($token)->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    file_put_contents($path, '{"seal":false,"token":42}');
    (new PlatformRelease(app(PlatformNode::class)))->ensureJoined();
    expect(json_decode(file_get_contents($path), true)['token'])->toBe($token);
});

it('rejoins after publication only from a fresh invocation', function () {
    m8Cluster();
    $node = app(PlatformNode::class);
    $primary = app(PlatformRelease::class);
    config(['queue_management.workers.hostname' => 'andres', 'platform.rank' => 2]);
    $old = new PlatformRelease($node);
    $old->ensureJoined();
    config(['queue_management.workers.hostname' => 'primary', 'platform.rank' => 1]);
    $primary->check(true);
    config(['queue_management.workers.hostname' => 'andres', 'platform.rank' => 2]);
    expect(fn () => $old->ensureJoined())->toThrow(RuntimeException::class, 'Release changed');
    $new = new PlatformRelease($node);
    $new->ensureJoined();
    expect($new->token())->toBe($primary->token())->not->toBe($old->token());
});

it('fails closed on an unpublished or mismatched release and retries after cooldown', function () {
    m8Cluster();
    $node = app(PlatformNode::class);
    $token = app(PlatformRelease::class)->token();
    config(['queue_management.workers.hostname' => 'petra', 'platform.roles' => 'worker']);
    $fresh = new PlatformRelease($node);
    $this->redis8->del('m8:release');
    expect(fn () => $fresh->ensureJoined())->toThrow(RuntimeException::class, 'Waiting for rank 1');
    $this->redis8->set('m8:release', $token);
    $rpm = config('platform.rpm');
    config(['platform.rpm' => $rpm.',more=1']);
    expect(fn () => $fresh->ensureJoined())->toThrow(RuntimeException::class, 'shared settings');
    config(['platform.rpm' => $rpm]);
    expect(fn () => $fresh->ensureJoined())->toThrow(RuntimeException::class, 'Retrying')
        ->and(file_exists(storage_path('framework/m8-petra.json')))->toBeFalse()
        ->and($fresh->token())->toBe('');
    Cache::forget('m8:auto-join:petra:failed:'.hash('sha256', $token));
    $fresh->ensureJoined();
    expect($fresh->token())->toBe($token);
});

it('generates valid system cron entries without accepting injected or root accounts', function () {
    $run = fn ($user) => new Process([PHP_BINARY, '-c', php_ini_loaded_file(), base_path('scripts/m8-node.php'), 'cron', '--system='.$user]);
    foreach (['apache', 'dieu'] as $user) {
        $lines = explode("\n", trim($run($user)->mustRun()->getOutput()));
        expect($lines)->toHaveCount(1);
        foreach ($lines as $line) {
            expect($line)->toStartWith("* * * * * $user cd ")->not->toContain('platform publish');
        }
    }
    foreach (['root', 'bad user', "dieu\n* * * * *"] as $user) {
        expect($run($user)->run())->toBe(1);
    }
});

it('lets only the owner change the shared training budget and refreshes Redis on the next boot', function () {
    m8Redis();
    config(['queue.default' => 'redis']);
    $registry = app(PlatformRegistry::class);
    $registry->load();
    $revision = config('platform.revision');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $values = ['algorithm_seconds' => 1800, 'dataset_seconds' => 14400, 'job_timeout_floor' => 95000000, 'redis_retry_floor' => 96000000];
    $data = $values + ['revision' => $revision];
    $url = '/owner/queue-backlog/training';
    $this->actingAs(User::factory()->create())->putJson($url, $data)->assertForbidden();
    $this->actingAs($owner)->get('/owner/queue-backlog')->assertOk()->assertSee('Shared training limits');
    foreach (['algorithm_seconds' => 59, 'dataset_seconds' => -1, 'job_timeout_floor' => -1, 'redis_retry_floor' => -2] as $field => $bad) {
        $this->putJson($url, [$field => $bad] + $data)->assertUnprocessable();
    }
    $this->putJson($url, ['algorithm_seconds' => 2147483347] + $data)->assertUnprocessable();
    $this->put($url, $data)->assertRedirect();
    expect($this->redis8->exists(PlatformRegistry::KEY))->toBeFalsy();
    $this->putJson($url, $data)->assertStatus(409);
    $registry->load();
    expect(config('platform.revision'))->toBe($revision + 1)
        ->and(config('intelligence.job_timeout'))->toBe(95000000)
        ->and(config('queue.connections.redis.retry_after'))->toBe(96000000)
        ->and(config('queue.connections.database.retry_after'))->toBe(95000300)
        ->and(config('queue.connections.beanstalkd.retry_after'))->toBe(95000300);
    $registry->updateTraining(['job_timeout_floor' => 0, 'redis_retry_floor' => 0] + $values, $revision + 1);
    $registry->load();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $registry->load();
    expect(DB::getQueryLog())->toBe([])
        ->and(config('intelligence.job_timeout'))->toBeLessThan(95000000)
        ->and(config('queue.connections.redis.retry_after'))->toBe(config('intelligence.job_timeout') + 300);
    DB::disableQueryLog();
});

it('keeps shared edits compatible with the published code while rejecting local retry drift', function () {
    $values = ['algorithm_seconds' => 172800, 'dataset_seconds' => 14400, 'job_timeout_floor' => 15000, 'redis_retry_floor' => 720];
    // Reproduce the 466-run production budget with two optional passes.
    config(['human_training.trend_enabled' => true, 'intelligence.coingecko_insight.enabled' => true]);
    TrainingSettings::apply($values);
    expect(config('intelligence.job_timeout'))->toBe(80539800)
        ->and(config('queue.connections.redis.retry_after'))->toBe(80540100);
    m8Cluster();
    $primary = app(PlatformRelease::class);
    $registry = app(PlatformRegistry::class);
    $registry->register('primary');
    $registry->register('andres');
    $registry->updateTraining(['algorithm_seconds' => 86400] + $values, $registry->snapshot()['revision']);
    config(['queue_management.workers.hostname' => 'andres', 'queue.connections.redis.retry_after' => 98765432]);
    $registry->load();
    $worker = new PlatformRelease(app(PlatformNode::class));
    expect($worker->check())->toBe($primary->version())->and(config('intelligence.max_seconds'))->toBe(86400)
        ->and(config('queue.connections.redis.retry_after'))->toBe(40277700);
    config(['queue.connections.redis.retry_after' => 900]);
    expect(fn () => $worker->check())->toThrow(RuntimeException::class, 'Effective training limits');
});

it('invalidates cached worker settings without changing the published release', function () {
    m8Cluster();
    $registry = app(PlatformRegistry::class);
    $registry->register('primary');
    $registry->register('andres');
    $registry->load();
    $release = app(PlatformRelease::class);
    $release->check(true);
    $state = $registry->snapshot();
    $policy = $state['policy'];
    $policy['settings']['priority'] = 0;
    $policy['settings']['signal_retry'] = 1800;
    $policy['pools']['default']['wait'] = 400;
    expect($this->redis8->ttl(PlatformRegistry::KEY))->toBeGreaterThan(3500);
    $registry->savePolicy($policy, $state['revision']);
    expect($this->redis8->exists(PlatformRegistry::KEY))->toBeFalsy();
    $registry->load();
    expect(config('queue_management.priority_enabled'))->toBeFalse()
        ->and(config('queue.connections.redis-signals.retry_after'))->toBe(1800)
        ->and((new PlatformRelease(app(PlatformNode::class)))->check())->toBe($release->version());
});

it('requires accessible storage on every tick and recovers when the original mount returns', function () {
    m8Cluster();
    $release = app(PlatformRelease::class);
    $version = $release->version();
    foreach (['intelligence.path', 'research.path', 'archive.root', 'archive.portable_root'] as $key) {
        $root = config($key);
        rename($root, $root.'.away');
        expect(fn () => $release->ready())->toThrow(RuntimeException::class, "Cannot open storage directory for $key");
        mkdir($root);
        expect(fn () => $release->ready())->toThrow(RuntimeException::class, "Shared artifact proof failed for $key");
        rmdir($root);
        rename($root.'.away', $root);
        $release->ready();
        expect($release->version())->toBe($version);
    }
});

it('learns comparable work per machine without leaking fast estimates or bypassing intermittent limits', function () {
    m8Redis();
    config(['queue_management.workers.hostname' => 'petra', 'platform.grade' => 4, 'platform.availability' => 'intermittent', 'platform.max_seconds' => 60]);
    $router = app(EffortRouter::class);
    $machine = $router->capacity();
    $row = ['name' => 'EvaluateTournamentStep', 'class' => EvaluateTournamentStep::class, 'options' => ['effortHint' => 'future:large']];
    $key = WorkloadProfile::name($row);
    for ($i = 0; $i < 5; $i++) {
        $router->observe('tournament', $key, 65, 10, 1, false);
    }
    $estimate = $router->predict('tournament', $row, $machine);
    expect($machine['grade'])->toBe(4)->and($estimate['samples'])->toBe(5)
        ->and($router->eligible($estimate, $machine, true))->toBeFalse();
    $row['options']['effortHint'] = 'other:small';
    expect($router->predict('tournament', $row, $machine)['samples'])->toBe(0);
    config(['queue_management.workers.hostname' => 'alma', 'platform.availability' => 'stable']);
    $alma = new EffortRouter(app(PlatformNode::class));
    for ($i = 0; $i < 5; $i++) {
        $alma->observe('tournament', $key, 2, 1, 1, false);
    }
    $row['options']['effortHint'] = 'future:large';
    expect($alma->predict('tournament', $row, $alma->capacity())['seconds'])->toBeLessThan(10);
});

it('restores the versioned SQL baseline on a Redis miss and invalidates incompatible hardware', function () {
    m8Redis();
    config(['queue_management.workers.hostname' => 'alma', 'platform.grade' => 'auto']);
    $capacity = app(WorkerCapacity::class);
    $signature = MachineResources::sample()['signature'];
    $sample = ['signature' => $signature, 'grade' => 4, 'speed' => 1.35, 'parallel' => 2.7, 'provisional' => false, 'at' => time()];
    $insert = fn ($data) => DB::table('worker_benchmarks')->insert(['hostname' => 'alma', 'signature' => $data['signature'], 'measurement' => json_encode($data), 'created_at' => now()]);
    $insert($sample);
    $key = 'm8:baseline:2:alma';
    expect($capacity->current())->toMatchArray(['grade' => 4, 'speed' => 1.35, 'parallel' => 2.7])
        ->and($this->redis8->ttl($key))->toBeGreaterThan(3500);
    $insert(['signature' => 'changed'] + $sample);
    $this->redis8->del($key);
    expect($capacity->current())->toMatchArray(['grade' => 2, 'provisional' => true])
        ->and(DB::table('worker_benchmarks')->count())->toBe(2);
});

function m8SourceFixture(Closure $test): void
{
    m8Cluster();
    $original = base_path();
    $root = test()->dir8.'/build';
    foreach (['app', 'routes', 'config', 'database/migrations', 'vendor/composer', 'bootstrap', 'public'] as $dir) {
        File::makeDirectory($root.'/'.$dir, 0700, true);
    }
    foreach (['composer.lock', 'composer.json', 'vendor/composer/installed.php', 'bootstrap/providers.php', 'bootstrap/app.php', 'public/index.php', 'artisan'] as $file) {
        copy(base_path($file), $root.'/'.$file);
    }
    $file = $root.'/app/Example.php';
    file_put_contents($file, '<?php return 1;');
    touch($file, 1000000000);
    try {
        app()->setBasePath($root);
        $release = app(PlatformRelease::class);
        $release->check(true);
        $test($file, $release);
    } finally {
        putenv('TRADEMINATOR_LAUNCH_PROOF');
        app()->setBasePath($original);
    }
}

it('rejects source drift even with an intact signed local certificate', function (string $change) {
    m8SourceFixture(function ($file, $release) use ($change) {
        $token = $release->token();
        putenv('TRADEMINATOR_LAUNCH_PROOF='.$release->launchProof());
        match ($change) {
            'edit' => file_put_contents($file, '<?php return 2;'),
            'add' => file_put_contents(base_path('routes/new.php'), '<?php'),
            'delete' => unlink($file),
            'rename' => rename($file, $file.'.new.php'),
            'preserve' => (function () use ($file) {
                file_put_contents($file, '<?php return 3;');
                touch($file, 1000000000);
            })(),
        };
        $child = new PlatformRelease(app(PlatformNode::class));
        expect(fn () => $release->guard())->toThrow(RuntimeException::class, 'Release changed')
            ->and(fn () => $child->ensureJoined())->toThrow(RuntimeException::class, 'shared settings')
            ->and($child->token())->toBe('')
            ->and($child->verify()['reason'])->toBe('SOURCE_MISMATCH')
            ->and(app('redis')->connection()->get('m8:release'))->toBe($token);
    });
})->with(['edit', 'add', 'delete', 'rename', 'preserve']);

it('checks bytes without git and ignores documentation and commit-only changes', function () {
    m8SourceFixture(function ($file, $release) {
        expect(is_dir(base_path('.git')))->toBeFalse();
        $report = $release->verify();
        mkdir(base_path('.git'));
        file_put_contents(base_path('.git/HEAD'), str_repeat('a', 40));
        file_put_contents(base_path('README.md'), 'documentation');
        expect($report['eligible'])->toBeTrue()->and($release->verify())->toBe($report);
    });
});

it('records a mismatch once in the log and clears it after synchronization', function () {
    m8SourceFixture(function ($file, $release) {
        $node = app(PlatformNode::class);
        $new = fn () => new PlatformRelease($node);
        expect($new()->cycle())->toBeTrue();
        $row = DB::table('release_verifications')->first();
        $bytes = file_get_contents($file);
        file_put_contents($file, '<?php return 2;');
        expect(fn () => $new()->cycle())->toThrow(RuntimeException::class, 'SOURCE_MISMATCH')
            ->and($new()->cycle())->toBeFalse()
            ->and(DB::table('release_verifications')->first()->verified_digest)->toBe($row->verified_digest);
        file_put_contents($file, $bytes);
        expect($new()->cycle())->toBeTrue()
            ->and(DB::table('release_verifications')->value('reason'))->toBe('OK')
            ->and(app('redis')->connection()->exists('m8:verification:primary:warning'))->toBeFalsy();
    });
});

it('serializes node checks and rejects a legacy certificate without changing publication', function () {
    m8Cluster();
    $release = app(PlatformRelease::class);
    $path = storage_path('framework/m8-primary.json');
    $lock = fopen(storage_path('framework/m8-verification.lock'), 'c');
    try {
        flock($lock, LOCK_EX);
        expect((new PlatformRelease(app(PlatformNode::class)))->cycle())->toBeFalse();
    } finally {
        fclose($lock);
    }
    file_put_contents($path, json_encode(['token' => $release->token(), 'seal' => 'old']));
    $fresh = new PlatformRelease(app(PlatformNode::class));
    expect(fn () => $fresh->guard())->toThrow(RuntimeException::class);
    expect($fresh->cycle())->toBeTrue()
        ->and($fresh->token())->toBe($release->token())
        ->and(DB::table('release_publications')->count())->toBe(1);
});

it('diagnoses settings and storage without rewriting local state or publication', function () {
    m8Cluster();
    $release = app(PlatformRelease::class);
    $file = storage_path('framework/m8-primary.json');
    $before = file_get_contents($file);
    $url = config('app.url');
    config(['app.url' => 'https://different.test']);
    expect($release->verify()['reason'])->toBe('SETTINGS_MISMATCH');
    config(['app.url' => $url]);
    unlink(config('research.path').'/.m8-research-path');
    expect($release->verify()['reason'])->toBe('STORAGE_MISMATCH')
        ->and(file_get_contents($file))->toBe($before)
        ->and(DB::table('release_verifications')->count())->toBe(0);
});

it('leaves standalone execution independent of shared release coordination', function () {
    config(['platform.distributed' => false]);
    $release = app(PlatformRelease::class);
    $release->guard();
    expect($release->cycle())->toBeTrue()->and($release->verify()['reason'])->toBe('STANDALONE');
});

it('denies stale web, API, scheduler and manual operations before dispatch', function () {
    m8Cluster();
    config(['app.url' => 'http://localhost:8080']);
    $this->getJson('/owner')->assertStatus(503);
    $this->getJson('/api/v1/client/exchanges')->assertStatus(503);
    foreach (['schedule:run', 'trademinator:dispatch-maintenance'] as $cmd) {
        expect(fn () => Event::dispatch(new CommandStarting(
            $cmd, new ArrayInput([]), new NullOutput
        )))->toThrow(RuntimeException::class, 'Release changed');
    }
});

it('reports a dependency failure and never republishes it', function () {
    m8SourceFixture(function ($file, $release) {
        file_put_contents(base_path('composer.lock'), '{"packages":[{"name":"missing/test-package"}]}');
        expect($release->verify()['reason'])->toBe('DEPENDENCY_MISMATCH')
            ->and(fn () => $release->check(true))->toThrow(RuntimeException::class, 'dependency')
            ->and(DB::table('release_publications')->count())->toBe(2);
    });
});

it('keeps the verify command read-only and records explicit checks for web nodes', function () {
    m8Cluster();
    $this->artisan('trademinator:platform verify')->assertSuccessful();
    expect(DB::table('release_verifications')->count())->toBe(0);
    config(['platform.roles' => 'web', 'queue_management.workers.hostname' => 'web-only']);
    $this->artisan('trademinator:platform check')->assertSuccessful();
    $report = DB::table('release_verifications')->where('hostname', 'web-only')->first();
    expect($report->reason)->toBe('OK')
        ->and($report->verified_digest)->toBe(DB::table('platform_releases')->value('digest'));
    config(['app.url' => 'https://changed.test']);
    $this->artisan('trademinator:platform verify')->assertFailed();
    expect(DB::table('release_verifications')->value('reason'))->toBe('OK');
});

it('starts and stops news baseline across workers without changing their release or revision', function () {
    m8Cluster();
    $this->freezeTime();
    $registry = app(PlatformRegistry::class);
    $registry->register('primary');
    $registry->register('andres');
    $registry->load();
    $version = app(PlatformRelease::class)->check(true);
    $revision = config('platform.revision');
    $minute = intdiv(now()->timestamp, 60);

    $registry->setNewsBaseline(true);
    config(['queue_management.workers.hostname' => 'andres', 'news.baseline' => false, 'news.baseline_since' => null]);
    $registry->load();

    expect(config('news.baseline'))->toBeTrue()
        ->and(config('news.baseline_since'))->toBe(now()->timestamp)
        ->and(config('platform.revision'))->toBe($revision)
        ->and((new PlatformRelease(app(PlatformNode::class)))->check())->toBe($version);

    $health = MachineResources::sample();
    WorkerMetrics::capture('andres', $health);
    config(['queue_management.workers.hostname' => 'primary']);
    $registry->load();
    $workers = WorkerMetrics::collect($minute);
    expect($workers['primary'])->toBeNull()
        ->and($workers['andres']['cpu_pct'])->toBeNull()
        ->and($workers['andres']['memory_used_mib'])->toBe($health['memory'] - $health['available'])
        ->and($workers['andres']['disk_used_mib'])->toBeGreaterThan(0);

    $registry->setNewsBaseline(false);
    config(['queue_management.workers.hostname' => 'andres', 'news.baseline' => true]);
    $registry->load();
    $this->travel(1)->minute();
    WorkerMetrics::capture('andres', $health);

    expect(config('news.baseline'))->toBeFalse()
        ->and(config('news.baseline_since'))->toBeNull()
        ->and(config('platform.revision'))->toBe($revision)
        ->and((new PlatformRelease(app(PlatformNode::class)))->check())->toBe($version)
        ->and(WorkerMetrics::collect($minute + 1)['andres'])->toBeNull();
});
