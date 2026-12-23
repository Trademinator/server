<?php

namespace App\Domain\Operations;

use Throwable;

final class PlatformMetrics
{
    public function record(string $series, float $ms): void
    {
        if (! config('platform.distributed')) {
            return;
        }
        try {
            app('redis')->connection()->eval(<<<'LUA'
redis.call('lpush',KEYS[1],ARGV[1])
redis.call('ltrim',KEYS[1],0,255)
redis.call('expire',KEYS[1],3600)
return 1
LUA, 1, 'm8:ms:'.$series, (int) round(max(0, $ms)));
        } catch (Throwable) {
            // Telemetry must not change an HTTP response or job outcome.
        }
    }

    public function scheduler(bool $elected = false): void
    {
        $node = app(PlatformNode::class);
        if (! $node->distributed() || ! $node->has('scheduler')) {
            return;
        }
        $rank = (int) config('platform.rank');
        $redis = app('redis')->connection();
        $key = 'm8:scheduler:'.$rank;
        $redis->eval(<<<'LUA'
if redis.call('hget',KEYS[1],'host') ~= ARGV[1] then redis.call('del',KEYS[1]) end
redis.call('hset',KEYS[1],'host',ARGV[1],'seen',ARGV[2],'release',ARGV[3])
if ARGV[4]=='1' then redis.call('hset',KEYS[1],'last_start',ARGV[2]) end
redis.call('expire',KEYS[1],86400)
return 1
LUA, 1, $key, $node->hostname(), now()->timestamp, app(PlatformRelease::class)->version(), $elected ? '1' : '0');
    }

    public function schedulers(): array
    {
        $rows = [];
        foreach ([1, 2, 3] as $rank) {
            $rows[$rank] = app('redis')->connection()->hgetall('m8:scheduler:'.$rank);
        }

        return $rows;
    }

    public function summary(): array
    {
        $rows = [];
        $queues = array_unique(['default', 'commercial', config('history_backfill.queue'), config('features.queue'), config('intelligence.queue'),
            config('intelligence.tournament.queue'), config('intelligence.signals.queue'), config('archive.portable_queue')]);
        foreach (['api', 'web', ...array_map(fn ($queue) => 'wait.'.$queue, $queues)] as $key) {
            $values = app('redis')->connection()->lrange('m8:ms:'.$key, 0, 255);
            if ($values) {
                sort($values, SORT_NUMERIC);
                $rows[$key] = ['n' => count($values), 'p50' => $values[(int) ceil(count($values) * .5) - 1], 'p95' => $values[(int) ceil(count($values) * .95) - 1]];
            }
        }

        return $rows;
    }
}
