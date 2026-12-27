<?php

namespace App\Domain\News;

use App\Domain\Operations\PlatformRegistry;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class WorkerMetrics
{
    private static function key(string $host, int $minute): string
    {
        return "news:worker:$host:$minute";
    }

    /** @return array{total: int, idle: int}|null */
    public static function counters(string $stat): ?array
    {
        if (! preg_match('/^cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\b/', $stat, $ticks)) {
            return null;
        }

        // Linux already includes guest and guest_nice in user and nice.
        return ['total' => array_sum(array_slice($ticks, 1)), 'idle' => (int) $ticks[4] + (int) $ticks[5]];
    }

    private static function utilization(?array $before, ?array $after): ?float
    {
        if (! $before || ! $after) {
            return null;
        }
        $total = $after['total'] - $before['total'];
        $idle = $after['idle'] - $before['idle'];

        return $total > 0 && $idle >= 0 && $idle <= $total ? round(100 * ($total - $idle) / $total, 2) : null;
    }

    public static function capture(string $host, array $health): void
    {
        if (! config('news.baseline') && config('news.mode') === 'off') {
            return;
        }
        try {
            $minute = intdiv(now()->timestamp, 60);
            $memory = $health['memory'];
            $available = $health['available'];
            $validMemory = $memory > 0 && $available >= 0 && $available <= $memory;
            $disk = @disk_total_space(storage_path('framework'));
            $free = @disk_free_space(storage_path('framework'));
            $validDisk = $disk > 0 && $free !== false && $free >= 0 && $free <= $disk;
            Cache::add(self::key($host, $minute), [
                'ticks' => self::counters((string) @file_get_contents('/proc/stat', false, null, 0, 256)),
                'memory_total_mib' => $validMemory ? $memory : null,
                'memory_available_mib' => $validMemory ? $available : null,
                'memory_used_mib' => $validMemory ? $memory - $available : null,
                'memory_pct' => $validMemory ? round(100 * ($memory - $available) / $memory, 2) : null,
                'disk_total_mib' => $validDisk ? (int) ($disk / 1048576) : null,
                'disk_free_mib' => $validDisk ? (int) ($free / 1048576) : null,
                'disk_used_mib' => $validDisk ? (int) (($disk - $free) / 1048576) : null,
                'disk_pct' => $validDisk ? round(100 * ($disk - $free) / $disk, 2) : null,
            ], 7200);
        } catch (Throwable) {
            // A missing observation must never prevent the node from launching jobs.
        }
    }

    /** @return array<string, array|null> */
    public static function collect(int $minute): array
    {
        $workers = [];
        $keys = [];
        foreach (app(PlatformRegistry::class)->snapshot()['nodes'] as $host => $node) {
            if (in_array('worker', explode(',', $node['roles']), true)) {
                $workers[$host] = null;
                $keys[] = self::key($host, $minute);
                $keys[] = self::key($host, $minute - 1);
            }
        }
        if (! $workers) {
            return [];
        }
        $samples = Cache::many($keys);
        foreach (array_keys($workers) as $host) {
            $sample = $samples[self::key($host, $minute)] ?? null;
            if ($sample === null) {
                continue;
            }
            $previous = $samples[self::key($host, $minute - 1)]['ticks'] ?? null;
            $sample['cpu_pct'] = self::utilization($previous, $sample['ticks']);
            unset($sample['ticks']);
            $workers[$host] = $sample;
        }

        return $workers;
    }
}
