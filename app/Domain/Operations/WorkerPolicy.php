<?php

namespace App\Domain\Operations;

use Illuminate\Validation\ValidationException;
use RuntimeException;

final class WorkerPolicy
{
    // Config path, owner label, lower and upper bounds.
    public const SETTINGS = [
        'heartbeat' => ['queue_management.workers.heartbeat_seconds', 'Heartbeat (s)', 1, 86400],
        'overdue' => ['queue_management.workers.overdue_seconds', 'Overdue (s)', 2, 86400],
        'lost' => ['queue_management.workers.lost_seconds', 'Contact lost (s)', 3, 86400],
        'lease' => ['queue_management.workers.lease_seconds', 'Lease expiry (s)', 30, 604800],
        'retention' => ['queue_management.workers.retention_seconds', 'Worker record retention (s)', 3600, 31536000],
        'batch' => ['queue_management.read_batch_size', 'Queue read batch', 10, 1000],
        'claims' => ['queue_management.claim_retries', 'Claim attempts', 1, 20],
        'priority' => ['queue_management.priority_enabled', 'Queue priority', 0, 1],
        'signal_retry' => ['queue.connections.redis-signals.retry_after', 'Signals retry (s)', 1200, 2147483647],
        'tournament_retry' => ['queue.connections.redis-tournament.retry_after', 'Tournament retry (s)', 1200, 2147483647],
        'grace' => ['queue_management.feed_publication_grace_seconds', 'Publication grace (s)', 0, 300],
        'retry' => ['queue_management.feed_publication_retry_seconds', 'Publication retry (s)', 15, 86400],
        'feed_wait' => ['queue_management.feed_max_wait_seconds', 'Feed maximum wait (s)', 60, 604800],
        'candles' => ['features.queue_chunk_candles', 'Candles per feature batch', 1, 1000000],
        'markets' => ['history_backfill.gap_scan_markets_per_run', 'Markets per gap scan', 1, 100000],
        'repairs' => ['history_backfill.gap_repair_dispatch_limit', 'Repairs per dispatch', 1, 100000],
        'scan' => ['history_backfill.gap_scan_interval_minutes', 'Gap scan interval (min)', 1, 525600],
        'probe' => ['history_backfill.depth_probe_candles', 'Depth probe candles', 1, 90],
        'checkpoint' => ['research.checkpoint_rows', 'Rows per checkpoint', 1, 10000000],
        'slice' => ['research.checkpoint_work_seconds', 'Checkpoint work (s)', 10, 604800],
        'gzip' => ['archive.gzip_level', 'Gzip level', 1, 9],
        'rows' => ['archive.portable_part_max_rows', 'Rows per archive part', 1000, 10000000],
    ];

    public const POOLS = ['default', 'commercial', 'history', 'features', 'signals', 'intelligence', 'tournament', 'archive'];

    public const OPTIONS = [
        'wait' => ['Ageing (s)', 60, 31536000], 'timeout' => ['Timeout (s)', 1, 2147483347],
        'tries' => ['Tries', 1, 1000], 'lifetime' => ['Lifetime (s)', 1, 86400],
        'sleep' => ['Idle sleep (s)', 0, 3600], 'empty' => ['Stop when empty', 0, 1],
    ];

    public const RESOURCES = ['count' => ['Processes', 0, 64], 'memory' => ['Recycle (MiB)', 1, 1048576], 'nice' => ['Niceness', 0, 19]];

    public static function connection(string $pool): string
    {
        return match ($pool) {
            'signals' => 'redis-signals','tournament' => 'redis-tournament',default => 'redis'
        };
    }

    public static function initial(): array
    {
        $settings = [];
        foreach (self::SETTINGS as $key => [$path]) {
            $settings[$key] = (int) config($path);
        }
        $pools = [];
        foreach (self::POOLS as $pool) {
            [$timeout,$tries] = match ($pool) {
                'signals','tournament' => [900, 2],'intelligence' => [2400, 3],'history' => [120, 1],
                'archive' => [900, 3],'commercial' => [300, 3],default => [600, 5],
            };
            $pools[$pool] = [
                'wait' => (int) config('queue_management.aging_seconds.'.$pool, config('queue_management.aging_seconds.default')),
                'timeout' => $timeout, 'tries' => $tries, 'lifetime' => $pool === 'signals' ? 55 : 50,
                'sleep' => $pool === 'signals' ? 1 : 3, 'empty' => (int) ($pool !== 'signals'),
            ];
        }

        return ['settings' => $settings, 'pools' => $pools, 'archive_read_rows' => $settings['rows'], 'hosts' => []];
    }

    public static function defaults(): array
    {
        return ['php' => 512, 'ip' => null, 'queues' => array_fill_keys(self::POOLS, ['count' => 1, 'memory' => 384, 'nice' => 0])];
    }

    public static function numbers(array $fields, array $input): array
    {
        $result = [];
        foreach ($fields as $key => $spec) {
            [$label,$min,$max] = array_slice($spec, -3);
            $raw = $input[$key] ?? null;
            if ((! is_int($raw) && ! is_string($raw)) || filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
                throw ValidationException::withMessages([$key => "$label must be an integer from $min to $max."]);
            }
            $result[$key] = (int) $raw;
        }

        return $result;
    }

    public static function resources(array $input): array
    {
        $host = self::numbers(['php' => ['PHP limit (MiB)', 64, 1048576]], $input);
        $host['ip'] = $input['ip'] ?? null;
        if ($host['ip'] !== null && ! filter_var($host['ip'], FILTER_VALIDATE_IP)) {
            throw ValidationException::withMessages(['ip' => 'Enter a valid IP address or leave it blank for automatic detection.']);
        }
        foreach (self::POOLS as $name) {
            $pool = self::numbers(self::RESOURCES, $input['queues'][$name] ?? []);
            if ($pool['memory'] >= $host['php']) {
                throw ValidationException::withMessages(['memory' => "$name recycle threshold must be below the PHP memory limit."]);
            }
            $host['queues'][$name] = $pool;
        }

        return $host;
    }

    public static function global(array $input, int $previousReadRows, ?int $redisRetry = null): array
    {
        $s = self::numbers(self::SETTINGS, $input['settings'] ?? []);
        if (! ($s['heartbeat'] < $s['overdue'] && $s['overdue'] < $s['lost'] && $s['lost'] < $s['lease'])) {
            throw ValidationException::withMessages(['heartbeat' => 'Require heartbeat < overdue < lost < lease expiry.']);
        }
        foreach (self::POOLS as $name) {
            $pool = self::numbers(self::OPTIONS, $input['pools'][$name] ?? []);
            $reservation = match ($name) {
                'signals' => $s['signal_retry'],'tournament' => $s['tournament_retry'],
                default => $redisRetry ?? (int) config('queue.connections.redis.retry_after'),
            };
            if ($reservation < $pool['timeout'] + 300 || (! $pool['empty'] && ! $pool['sleep'])) {
                throw ValidationException::withMessages(['timeout' => "$name needs a 300-second retry margin and a positive sleep when polling continuously."]);
            }
            $pools[$name] = $pool;
        }

        return ['settings' => $s, 'pools' => $pools, 'archive_read_rows' => max($s['rows'], $previousReadRows)];
    }

    /** Import the primary scheduler's per-pool defaults once, before replacing its cron. */
    public static function poolTimings(string $text, array $pools): array
    {
        $seen = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (str_starts_with(ltrim($line), '#') || ! str_contains($line, 'artisan trademinator:queue-work')) {
                continue;
            }
            if (! preg_match('/--(?:queue|pool)=([a-z]+)(?:\s|$)/', $line, $m) || ! isset($pools[$m[1]])) {
                throw new RuntimeException('Review custom pool names before importing queue timings.');
            }
            $name = $m[1];
            $timing = [];
            foreach (['timeout' => ['timeout', 600], 'lifetime' => ['max-time', 50], 'tries' => ['tries', 3], 'sleep' => ['sleep', 3]] as $field => [$option,$fallback]) {
                $timing[$field] = preg_match('/--'.$option.'=(\d+)\b/', $line, $match) ? (int) $match[1] : $fallback;
            }
            $timing['empty'] = (int) str_contains($line, '--stop-when-empty');
            if (isset($seen[$name]) && $seen[$name] !== $timing) {
                throw new RuntimeException("Conflicting shared timing for $name.");
            }
            $seen[$name] = $timing;
            $pools[$name] = $timing + $pools[$name];
        }

        return $pools;
    }

    // Read numeric flags only. Never execute or copy shell fragments from cron.
    public static function import(string $text, array $resources): array
    {
        $seen = [];
        $php = null;
        foreach (preg_split('/\R/', $text) as $line) {
            if (str_starts_with(ltrim($line), '#') || ! str_contains($line, 'artisan trademinator:queue-work')) {
                continue;
            }
            if (! preg_match('/--(?:queue|pool)=([a-z]+)(?:\s|$)/', $line, $match) || ! in_array($match[1], self::POOLS, true)) {
                throw new RuntimeException('Resolve custom or combined queue names before importing.');
            }
            $name = $match[1];
            $slot = preg_match('/--slot=(\d+)\b/', $line, $m) ? (int) $m[1] : 1;
            $memory = preg_match('/--memory=(\d+)\b/', $line, $m) ? (int) $m[1] : 384;
            $nice = preg_match('/\bnice\s+-n\s+(-?\d+)/', $line, $m) ? (int) $m[1] : 0;
            $limit = preg_match('/memory_limit=(\d+)M\b/i', $line, $m) ? (int) $m[1] : 512;
            if (($php !== null && $limit !== $php) || (isset($seen[$name]) &&
                ($resources['queues'][$name]['nice'] !== $nice || $resources['queues'][$name]['memory'] !== $memory || isset($seen[$name][$slot])))) {
                throw new RuntimeException('Inconsistent PHP limits, duplicate process numbers or conflicting pool resources.');
            }
            $php = $limit;
            $seen[$name][$slot] = true;
            $resources['queues'][$name] = ['count' => count($seen[$name]), 'memory' => $memory, 'nice' => $nice];
        }
        if (! $seen) {
            throw new RuntimeException('No active managed worker entries found.');
        }
        foreach ($seen as $slots) {
            if (min(array_keys($slots)) !== 1 || max(array_keys($slots)) !== count($slots)) {
                throw new RuntimeException('Process numbers must start at one and be consecutive.');
            }
        }
        $resources['php'] = $php;

        return self::resources($resources);
    }

    public static function apply(array $policy, string $host): void
    {
        $settings = $policy['settings'];
        if (! isset($policy['pools'],$policy['hosts'],$policy['archive_read_rows']) || array_diff_key(self::SETTINGS, $settings) || array_diff(self::POOLS, array_keys($policy['pools']))) {
            throw new RuntimeException('Incomplete shared worker configuration.');
        }
        $policy = self::global($policy, $policy['archive_read_rows']) + $policy;
        $settings = $policy['settings'];
        $resources = self::resources($policy['hosts'][$host] ?? self::defaults());
        foreach (self::SETTINGS as $key => [$path]) {
            config([$path => $key === 'priority' ? (bool) $settings[$key] : $settings[$key]]);
        }
        config([
            'queue_management.aging_seconds' => array_map(fn ($pool) => $pool['wait'], $policy['pools']),
            'queue_management.workers.ip' => $resources['ip'],
            'archive.portable_read_max_rows' => $policy['archive_read_rows'],
            'platform.worker_resources' => $resources, 'platform.pools' => $policy['pools'],
        ]);
    }
}
