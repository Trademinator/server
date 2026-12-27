<?php

namespace App\Console\Commands;

use App\Domain\News\NewsCapacity;
use App\Domain\News\NewsLearner;
use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformNode;
use App\Domain\Research\SemanticLabels;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

final class NewsBenchmark extends Command
{
    protected $signature = 'trademinator:news-benchmark {--algorithm=} {--size=M} {--status} {--child}';

    protected $description = 'Measure isolated Rubix training limits on this worker, one learner at a time';

    public function handle(): int
    {
        if ($this->option('status')) {
            $this->line(json_encode(DB::table('news_profiles')->latest('id')->limit(50)->get(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $algorithm = $this->option('algorithm');
        $size = $this->option('size');
        if (! isset(NewsLearner::MINIMUM[$algorithm],NewsCapacity::SIZES[$size])) {
            return self::INVALID;
        }
        if ($this->option('child')) {
            return $this->child($algorithm, ...NewsCapacity::SIZES[$size]);
        }
        $node = NewsCapacity::node();
        $lock = Cache::lock('news:benchmark:'.$node, 900);
        if (! $lock->get()) {
            return self::FAILURE;
        }
        try {
            $mb = max(128, min(4096, config('news.benchmark_mb')));
            $seconds = app(PlatformNode::class)->intermittent() ? min(60, (int) config('platform.max_seconds')) : 120;
            foreach (NewsCapacity::SIZES as $name => [$samples,$dimensions]) {
                $resources = MachineResources::sample();
                if ($resources['busy'] || $resources['available'] < $mb * 2 || $samples * $dimensions * 64 > ($mb - 64) * 1048576 || $seconds < 1) {
                    $this->warn("Deferred $name for worker capacity");

                    return self::FAILURE;
                }
                $p = new Process([PHP_BINARY, '-d', "memory_limit={$mb}M", base_path('artisan'), $this->getName(), '--child', "--algorithm=$algorithm", "--size=$name"], base_path());
                $p->setTimeout($seconds);
                $passed = false;
                try {
                    $p->mustRun();
                    $details = json_decode(trim($p->getOutput()), true, flags: JSON_THROW_ON_ERROR);
                    $passed = ($details['peak'] ?? PHP_INT_MAX) < $mb * 1048576 * .8 && $details['fit_ms'] < $seconds * 800;
                } catch (Throwable $error) {
                    $details = ['failure' => class_basename($error), 'exit' => $p->getExitCode()];
                }
                DB::table('news_profiles')->insert(compact('node', 'algorithm', 'samples', 'dimensions', 'passed') +
                    ['signature' => NewsCapacity::signature(), 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
                $this->line("$node $algorithm $name ".($passed ? 'pass' : 'stop').' '.json_encode($details));
                if (! $passed) {
                    return self::FAILURE;
                }
                if ($name === $size) {
                    break;
                }
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function child(string $algorithm, int $n, int $d): int
    {
        if ($n * $d * 64 > max(64, config('news.benchmark_mb') - 64) * 1048576) {
            return self::FAILURE;
        }
        $train = [];
        for ($i = 0; $i < $n; $i++) {
            $v = [];
            for ($j = 0; $j < $d; $j++) {
                $v[] = ($i * 31 + $j * 17) % 7 ? 0.0 : sin($i * 13 + $j);
            }
            $train[] = ['label' => SemanticLabels::OUTCOMES[$i % 5], 'vector' => $v];
        }
        $start = hrtime(true);
        $model = NewsLearner::fit($algorithm, $train);
        $fit = (hrtime(true) - $start) / 1e6;
        $start = hrtime(true);
        $scores = NewsLearner::scores($model, $v);
        if (! $scores || ! is_finite(array_sum($scores))) {
            return self::FAILURE;
        }
        $this->line(json_encode(['fit_ms' => $fit, 'infer_ms' => (hrtime(true) - $start) / 1e6, 'bytes' => strlen(serialize($model)), 'peak' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
