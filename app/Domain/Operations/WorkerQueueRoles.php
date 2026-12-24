<?php

namespace App\Domain\Operations;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class WorkerQueueRoles
{
    public function __construct(private PlatformNode $node) {}

    public static function pools(): array
    {
        return [
            'default' => config('queue.connections.redis.queue'),
            'commercial' => 'commercial',
            'history' => config('history_backfill.queue'),
            'features' => config('features.queue'),
            'signals' => config('intelligence.signals.queue'),
            'intelligence' => config('intelligence.queue'),
            'tournament' => config('intelligence.tournament.queue'),
            'archive' => config('archive.portable_queue'),
        ];
    }

    public function register(): void
    {
        if ($this->node->has('worker')) {
            DB::table('worker_queue_roles')->insertOrIgnore([
                'hostname' => strtolower($this->node->hostname()), 'queues' => '[]', 'updated_at' => now(),
            ]);
        }
    }

    public function key(?string $host = null): string
    {
        return 'm8:queue-role:'.strtolower($host ?? $this->node->hostname());
    }

    public function assignments(): array
    {
        return DB::table('worker_queue_roles')->useWritePdo()->orderBy('hostname')->get()
            ->map(fn ($row) => ['host' => $row->hostname, 'revision' => $row->revision,
                'queues' => json_decode($row->queues, true, flags: JSON_THROW_ON_ERROR)])->all();
    }

    public function replace(string $host, array $queues, int $revision): bool
    {
        if (array_diff($queues, array_keys(self::pools()))) {
            throw new RuntimeException('Unrecognized queue role.');
        }

        return DB::transaction(function () use ($host, $queues, $revision) {
            $updated = DB::table('worker_queue_roles')->where('hostname', $host)->where('revision', $revision)
                ->update(['queues' => json_encode(array_values($queues), JSON_THROW_ON_ERROR), 'revision' => $revision + 1, 'updated_at' => now()]);
            if ($updated !== 1) {
                return false;
            }
            // Invalidate under the SQL write lock. A concurrent cache fill locks
            // the same row for reading, so it cannot republish the old grant.
            if (! is_int(app('redis')->connection()->del($this->key($host)))) {
                throw new RuntimeException('Unable to invalidate worker queue permissions.');
            }

            return true;
        });
    }

    public function snapshot(): array
    {
        $key = $this->key();
        $redis = app('redis')->connection();
        $value = $redis->get($key);
        if (! is_string($value)) {
            $value = DB::transaction(function () use ($redis, $key) {
                $row = DB::table('worker_queue_roles')->useWritePdo()->where('hostname', strtolower($this->node->hostname()))
                    ->sharedLock()->first();
                if (! $row) {
                    return null;
                }
                $value = json_encode([(int) $row->revision, json_decode($row->queues, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
                if (! $redis->setex($key, 3600, $value)) {
                    throw new RuntimeException('Unable to cache worker queue permissions.');
                }

                return $value;
            });
        }
        if ($value === null) {
            return ['queues' => [], 'token' => ''];
        }
        [$revision,$names] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (! is_int($revision) || $revision < 1 || ! is_array($names) || ! array_is_list($names) || array_diff($names, array_keys(self::pools()))) {
            throw new RuntimeException('Invalid worker queue permissions.');
        }

        return ['queues' => array_values(array_intersect_key(self::pools(), array_flip($names))), 'token' => $value];
    }
}
