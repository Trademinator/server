<?php

namespace App\Domain\Operations;

use RuntimeException;

final class PlatformNode
{
    public function distributed(): bool
    {
        if (! is_bool(config('platform.distributed'))) {
            throw new RuntimeException('PLATFORM_DISTRIBUTED must be true or false.');
        }

        return config('platform.distributed');
    }

    public function hostname(): string
    {
        return (string) (config('queue_management.workers.hostname') ?: gethostname());
    }

    public function has(string $role): bool
    {
        $roles = array_map('trim', explode(',', (string) config('platform.roles')));
        if (array_diff($roles, ['web', 'api', 'scheduler', 'worker']) || count(array_unique($roles)) !== count($roles)) {
            throw new RuntimeException('Invalid or duplicate PLATFORM_ROLES.');
        }

        return in_array($role, $roles, true);
    }

    public function queues(): array
    {
        $known = array_unique(['default', 'commercial', 'history', 'features', 'signals', 'archive', 'intelligence', 'tournament',
            config('queue.connections.redis.queue'), config('history_backfill.queue'), config('features.queue'), config('intelligence.queue'),
            config('intelligence.signals.queue'), config('intelligence.tournament.queue'), config('archive.portable_queue')]);
        $configured = config('platform.queues');
        if ($configured === null) {
            return $this->has('worker') ? array_values(array_filter($known)) : [];
        }
        $queues = array_map('trim', explode(',', (string) $configured));
        if (! $this->has('worker') || array_diff($queues, $known) || in_array('', $queues, true) || count($queues) !== count(array_unique($queues))) {
            throw new RuntimeException('Invalid PLATFORM_QUEUES for this node.');
        }

        return $queues;
    }

    public function validate(): void
    {
        $this->queues();
        if (! in_array(config('platform.availability'), ['stable', 'intermittent'], true)
            || ! preg_match('/^[1-3]$/D', (string) config('platform.rank'))
            || ! preg_match('/^(auto|[1-5])$/D', (string) config('platform.grade'))
            || ! preg_match('/^[1-9][0-9]{0,4}$/D', (string) config('platform.max_seconds'))
            || ! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $this->hostname())
            || ($this->has('scheduler') && $this->intermittent())) {
            throw new RuntimeException('Invalid platform host, scheduler rank, availability, duration or capacity.');
        }
        if ($this->distributed()) {
            $queues = [config('queue.connections.redis.queue'), 'commercial', config('history_backfill.queue'), config('features.queue'),
                config('archive.portable_queue'), config('intelligence.queue'), config('intelligence.signals.queue'), config('intelligence.tournament.queue')];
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
        if (! $this->has('worker') || ! $queues || (($this->distributed() || config('platform.queues') !== null) && array_diff($queues, $this->queues()))) {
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
