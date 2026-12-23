<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

function workspace(): string
{
    $dir = getenv('F5_ROOT');
    if (! $dir || realpath($dir) !== $dir || ! preg_match('/^tm-f5-[a-f0-9]{24}$/D', basename($dir)) || (fileperms($dir) & 077) !== 0 || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== ':memory:' || strlen(getenv('F5_SECRET')) !== 64) {
        throw new RuntimeException('Isolation guard');
    }

    return $dir;
}
function verify(bool $test, string $label): void
{
    if (! $test) {
        throw new DomainException($label);
    }
}
function child(array $args, int $timeout = 120): Process
{
    return new Process([PHP_BINARY, ...$args], dirname(__DIR__, 2), null, null, $timeout);
}
function startRedis(): Process
{
    $root = workspace();
    $portFile = $root.'/port';
    if (! file_exists($portFile)) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        file_put_contents($portFile, explode(':', stream_socket_get_name($socket, false))[1]);
        fclose($socket);
    }
    $port = (int) file_get_contents($portFile);
    $redis = new Process(['redis-server', '-', '--bind', '127.0.0.1', '--port', (string) $port, '--save', '', '--appendonly', 'no', '--dir', $root], $root, null, 'requirepass '.hash('sha256', getenv('F5_SECRET'))."\n", null);
    $redis->start();
    for ($i = 0; $i < 150 && $redis->isRunning(); $i++) {
        try {
            $connection = new Redis;
            if (@$connection->connect('127.0.0.1', $port, 0.1) && $connection->auth(hash('sha256', getenv('F5_SECRET'))) && $connection->ping()) {
                return $redis;
            }
        } catch (Throwable) {
        }
        usleep(20000);
    }

    $redis->stop();
    throw new DomainException('Cannot launch private redis-server');
}
function bootAcceptance(string $scenario): mixed
{
    $root = workspace();
    verify(in_array($scenario, ['S1', 'S2', 'S3', 'S4', 'S5', 'stress'], true), 'Unknown journey');
    $db = $root.'/'.$scenario.'.sqlite';
    verify(is_file($db) && ! is_link($db) && realpath($db) === $db, 'Missing disposable database');
    foreach (['CONFIG', 'EVENTS', 'ROUTES', 'PACKAGES', 'SERVICES'] as $cache) {
        $name = 'APP_'.$cache.'_CACHE';
        $_ENV[$name] = $_SERVER[$name] = $root.'/'.$cache.'.php';
        putenv($name.'='.$_ENV[$name]);
    }
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->useEnvironmentPath($root);
    $app->useStoragePath($root.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, function ($app) use ($root, $db, $scenario) {
        $config = $app['config'];
        verify($config['app.env'] === 'testing' && ! $app->configurationIsCached(), 'Unsafe configuration');
        $socket = ['host' => '127.0.0.1', 'port' => (int) file_get_contents($root.'/port'), 'password' => hash('sha256', getenv('F5_SECRET')), 'database' => 0, 'timeout' => 1, 'read_timeout' => 2, 'max_retries' => 0];
        $config->set([
            'database.default' => 'sqlite', 'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 8000, 'transaction_mode' => 'IMMEDIATE', 'synchronous' => 'NORMAL', 'journal_mode' => 'WAL']],
            'database.redis' => ['client' => 'phpredis', 'default' => $socket, 'cache' => $socket],
            'cache.default' => 'redis', 'commercial.cache_store' => 'redis', 'cache.prefix' => $scenario.':',
            'session.driver' => 'array', 'queue.default' => 'database', 'queue.connections.database.retry_after' => 2,
            'mail.default' => 'array', 'mail.mailers' => ['array' => ['transport' => 'array']],
            'logging.default' => 'single', 'client.enabled' => true, 'app.debug' => false, 'hashing.bcrypt.rounds' => 4,
            'signal_memory.enabled' => false, 'ticker_history_cache.enabled' => false,
        ]);
    });
    $app->make(Kernel::class)->bootstrap();
    verify(DB::connection()->getDatabaseName() === $db, 'Non-disposable connection');
    Http::preventStrayRequests();

    return $app;
}
function safeFailure(Throwable $e): string
{
    return ($e instanceof DomainException && str_starts_with($e->getFile(), __DIR__) ? $e->getMessage() : $e::class).' at '.basename($e->getFile()).'#'.$e->getLine();
}
