<?php

namespace App\Domain\Operations;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class WorkerCapacity
{
    public function __construct(private PlatformNode $node) {}

    private function key(): string
    {
        return 'm8:baseline:'.CapacityProbe::VERSION.':'.$this->node->hostname();
    }

    public function latest(): array
    {
        $redis = app('redis')->connection();
        $raw = $redis->get($this->key());
        if (! is_string($raw)) {
            $raw = DB::table('worker_benchmarks')->useWritePdo()->where('hostname', $this->node->hostname())->latest('id')->value('measurement') ?? '{}';
            $redis->set($this->key(), $raw, 'EX', 3600, 'NX');
            $raw = $redis->get($this->key()) ?: $raw;
        }

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function grade(float $score, ?int $prior = null): int
    {
        $grade = 1;
        foreach ([.65, .95, 1.35, 1.95] as $i => $threshold) {
            $margin = $prior === null ? 1 : ($prior > $i + 1 ? .9 : 1.1);
            if ($score >= $threshold * $margin) {
                $grade++;
            }
        }

        return $grade;
    }

    public function current(): array
    {
        $resources = MachineResources::sample();
        $last = $this->latest();
        if (($last['signature'] ?? null) !== $resources['signature']) {
            $last = [];
        }
        $grade = $last['grade'] ?? 2;

        return ['grade' => config('platform.grade') === 'auto' ? $grade : (int) config('platform.grade'),
            'auto_grade' => $grade, 'speed' => $last['speed'] ?? .65, 'parallel' => $last['parallel'] ?? null,
            'provisional' => $last['provisional'] ?? true, 'measured_at' => $last['at'] ?? null,
            'storage_ms' => $last['storage_ms'] ?? null, 'redis_ms' => $last['redis_ms'] ?? null,
            'availability' => config('platform.availability'), 'limit' => $this->node->intermittent() ? (int) config('platform.max_seconds') : null,
            'release' => app(PlatformRelease::class)->version()] + $resources;
    }

    public static function due(array $last, array $resources, bool $requested): bool
    {
        return ! $resources['busy'] && ($requested || ($last['signature'] ?? null) !== $resources['signature']
            || time() - $last['at'] >= ($last['provisional'] ? 300 : 604800));
    }

    public function pending(array $resources): bool
    {
        if ($resources['busy'] || app('redis')->connection()->exists($this->key().':retry')) {
            return false;
        }
        $last = $this->latest();
        if (self::due($last, $resources, false)) {
            return true;
        }

        $redis = app('redis')->connection();
        $key = 'm8:no-benchmark-request:'.$this->node->hostname();
        if ($redis->exists($key)) {
            return false;
        }
        if (DB::table('platform_nodes')->useWritePdo()->where('hostname', $this->node->hostname())->value('benchmark_request')) {
            return true;
        }
        $redis->setex($key, 600, '1');

        return false;
    }

    private function latency(): array
    {
        $redis = app('redis')->connection();
        $path = rtrim(config('intelligence.path'), '/').'/.m8-intelligence-path';
        $files = $network = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $redis->ping();
            $network[] = (hrtime(true) - $start) / 1e6;
            if ($this->node->distributed()) {
                clearstatcache(true, $path);
                $start = hrtime(true);
                if (file_get_contents($path) === false) {
                    throw new RuntimeException('Storage unavailable.');
                }
                $files[] = (hrtime(true) - $start) / 1e6;
            }
        }

        return ['storage_ms' => $files ? CapacityProbe::median($files) : null, 'redis_ms' => CapacityProbe::median($network)];
    }

    // Called only in the detached benchmark process, after release verification.
    public function measure(): ?array
    {
        $redis = app('redis')->connection();
        if (! $redis->set($this->key().':retry', '1', 'EX', 180, 'NX')) {
            return null;
        }
        $host = $this->node->hostname();
        $request = DB::table('platform_nodes')->useWritePdo()->where('hostname', $host)->value('benchmark_request');
        $resources = MachineResources::sample();
        $last = $this->latest();
        if (! self::due($last, $resources, (bool) $request)) {
            return null;
        }
        $same = ($last['signature'] ?? null) === $resources['signature'];
        $light = ! $same;
        $width = $light ? 1 : max(1, min(4, (int) floor($resources['cores']), (int) floor($resources['available'] / 192)));
        $sample = CapacityProbe::run($light ? 3 : 7);
        $rate = $width === 1 ? $sample['speed'] : CapacityProbe::parallel($width, array_sum($sample['milliseconds']) * $sample['speed']);
        $latest = MachineResources::sample();
        if ($latest['busy'] || $latest['signature'] !== $resources['signature']) {
            throw new RuntimeException('Resource pressure changed. Retrying later.');
        }
        $fraction = min(1., $resources['cores']);
        $raw = $sample['speed'] * $fraction;
        $speed = max(.01, round($same && ! $last['provisional'] ? .75 * $last['speed'] + .25 * $raw : $raw, 4));
        $score = $speed * sqrt(max(1, min($width, $rate / $sample['speed'])));
        $measurement = ['version' => CapacityProbe::VERSION, 'at' => time(), 'signature' => $resources['signature'],
            'provisional' => $light, 'grade' => self::grade($score, $same && ! $last['provisional'] ? $last['grade'] : null),
            'speed' => $speed, 'parallel' => $light ? null : $rate * $fraction, 'width' => $width, 'score' => $score,
            'probe' => $sample, 'resources' => $resources] + $this->latency();
        if ($this->node->distributed()) {
            app(PlatformRelease::class)->ready();
        }
        $json = json_encode($measurement, JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($host, $request, $resources, $json, $light) {
            DB::table('worker_benchmarks')->insert(['hostname' => $host, 'signature' => $resources['signature'], 'measurement' => $json, 'created_at' => now()]);
            if (! $light && $request) {
                DB::table('platform_nodes')->where('hostname', $host)->where('benchmark_request', $request)->update(['benchmark_request' => null]);
            }
        });
        $redis->setex($this->key(), 3600, $json);

        return $measurement;
    }
}
