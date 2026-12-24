<?php

namespace App\Domain\Operations;

use RuntimeException;

final class PlatformNode
{
    public function distributed(): bool
    {
        if (! is_bool(config('platform.distributed'))) {
            throw new RuntimeException('Distributed mode must be true or false.');
        }

        return config('platform.distributed');
    }

    public function hostname(): string
    {
        $fixture = app()->runningUnitTests() ? config('queue_management.workers.hostname') : null;
        $host = strtolower(explode('.', (string) ($fixture ?: gethostname()))[0]);
        if (! preg_match('/^[a-z0-9_-]{1,128}$/D', $host)) {
            throw new RuntimeException('Invalid system hostname.');
        }

        return $host;
    }

    public function has(string $role): bool
    {
        if (config('platform.roles') === '') {
            return false;
        }
        $roles = array_map('trim', explode(',', (string) config('platform.roles')));
        if (array_diff($roles, ['web', 'api', 'scheduler', 'worker']) || count(array_unique($roles)) !== count($roles)) {
            throw new RuntimeException('Invalid or duplicate platform roles.');
        }

        return in_array($role, $roles, true);
    }

    public function queues(): array
    {
        if (! $this->has('worker')) {
            return [];
        }

        return $this->distributed() ? app(WorkerQueueRoles::class)->snapshot()['queues'] : array_values(WorkerQueueRoles::pools());
    }

    public function validate(): void
    {
        $this->has('worker');
        if (! in_array(config('platform.availability'), ['stable', 'intermittent'], true)
            || ($this->has('scheduler') && ! preg_match('/^[1-3]$/D', (string) config('platform.rank')))
            || ! preg_match('/^(auto|[1-5])$/D', (string) config('platform.grade'))
            || ! preg_match('/^[1-9][0-9]{0,4}$/D', (string) config('platform.max_seconds'))
            || ! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $this->hostname())
            || ($this->has('scheduler') && $this->intermittent())) {
            throw new RuntimeException('Invalid platform host, scheduler rank, availability, duration or capacity.');
        }
        if ($this->distributed()) {
            $queues = array_values(WorkerQueueRoles::pools());
            if (count(array_unique($queues)) !== count($queues) || array_filter($queues, fn ($queue) => ! is_string($queue) || ! preg_match('/^[a-zA-Z0-9_{}:.-]{1,100}$/D', $queue))) {
                throw new RuntimeException('Managed workload queues need distinct valid names.');
            }
            if (config('database.redis.clusters.default') || ! config('cache.prefix') || config('session.domain') || (config('platform.api_host') && ! filter_var(config('platform.api_host'), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
                || config('cache.stores.redis.lock_connection') !== 'default' || config('commercial.cache_store') !== 'redis'
                || config('intelligence.signals.connection') !== 'redis-signals' || config('intelligence.tournament.connection') !== 'redis-tournament'
                || (config('session.driver') === 'redis' && ! in_array(config('session.connection'), [null, 'default'], true))
                || config('queue.default') !== 'redis' || config('cache.default') !== 'redis'
                || config('cache.stores.redis.driver') !== 'redis'
                || config('queue_management.workers.connection') !== 'default'
                || ! in_array(config('session.driver'), ['redis', 'database'], true)
                || in_array(config('database.default'), ['sqlite', null], true)
                || ! config('app.key') || ! parse_url(config('app.url'), PHP_URL_HOST)) {
                throw new RuntimeException('Distributed nodes require shared SQL, Redis queues/cache/locks, shared sessions and APP_KEY/APP_URL.');
            }
            foreach (['redis', 'redis-signals', 'redis-tournament'] as $connection) {
                if (config("queue.connections.$connection.driver") !== 'redis' || config("queue.connections.$connection.connection") !== 'default') {
                    throw new RuntimeException('All managed queues must share default Redis.');
                }
            }
            app(ProviderBudget::class)->limits();
        }
    }

    public function intermittent(): bool
    {
        return config('platform.availability') === 'intermittent';
    }

    public function assertWorker(string $connection, array $queues): void
    {
        if (! $this->has('worker') || ! $queues || ($this->distributed() && array_diff($queues, WorkerQueueRoles::pools()))) {
            throw new RuntimeException('Worker role or requested queue is disabled on this node.');
        }
        if ($this->distributed()) {
            foreach ($queues as $queue) {
                $expected = match ($queue) {
                    config('intelligence.signals.queue') => config('intelligence.signals.connection'),
                    config('intelligence.tournament.queue') => config('intelligence.tournament.connection'),
                    default => 'redis',
                };
                if ($connection !== $expected || ($queue === config('intelligence.signals.queue') && count($queues) !== 1)) {
                    throw new RuntimeException('Wrong queue connection or mixed signals pool.');
                }
            }
            app(PlatformRelease::class)->guard();
        }
    }

    public function drained(?string $host = null): bool
    {
        return $this->distributed() && (bool) app('redis')->connection()->exists('m8:drain:'.($host ?? $this->hostname()));
    }

    public function drain(string $host, bool $enabled): void
    {
        $redis = app('redis')->connection();
        if ($enabled) {
            $redis->setex('m8:drain:'.$host, 3600, '1');
        } else {
            $redis->del('m8:drain:'.$host);
        }
    }
}
