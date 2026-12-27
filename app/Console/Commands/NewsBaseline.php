<?php

namespace App\Console\Commands;

use App\Domain\News\NewsMetrics;
use App\Domain\Operations\PlatformRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NewsBaseline extends Command
{
    protected $signature = 'trademinator:news-baseline
        {--start : Start pre-News measurements on all workers}
        {--stop : Stop the shared baseline without changing News mode}
        {--status : Show the shared setting and last worker readings}
        {--report : Summarize completed minutes by host}
        {--freeze : Save a complete pre-News baseline}
        {--minutes=1440 : Number of minutes to report or freeze}';

    protected $description = 'Measure and freeze a pre-News operating baseline';

    public function handle(PlatformRegistry $registry): int
    {
        $controls = array_filter(['start', 'stop', 'status'], fn (string $name): bool => $this->option($name));
        if (count($controls) > 1 || ($controls && ($this->option('report') || $this->option('freeze')))) {
            $this->error('Choose a single baseline operation.');

            return self::FAILURE;
        }
        if ($controls) {
            if (! $this->option('status')) {
                try {
                    $registry->setNewsBaseline($this->option('start'));
                } catch (ValidationException $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
            }
            $this->line(json_encode(NewsMetrics::status(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $end = intdiv(now()->timestamp, 60) - 1;
        $n = max(1, min(4320, (int) $this->option('minutes')));
        if ($this->option('freeze') && config('news.baseline_managed') && ! config('news.baseline')) {
            $this->error('Freeze the shared baseline before stopping it.');

            return self::FAILURE;
        }
        $start = max($end - $n + 1, NewsMetrics::firstMinute());
        if ($this->option('report') || $this->option('freeze')) {
            $data = NewsMetrics::summary($start, $end);
            foreach ($data['workers'] as $host => $worker) {
                foreach (['cpu_pct', 'memory_pct', 'disk_pct'] as $metric) {
                    $samples = $worker[$metric]['samples'] ?? 0;
                    if ($samples < $data['minutes']) {
                        $data['warnings'][] = "$host $metric has $samples of {$data['minutes']} readings.";
                    }
                }
            }
        } else {
            $data = NewsMetrics::sample();
        }
        if ($this->option('freeze')) {
            if (config('news.mode') !== 'off' || $data['minutes'] < $n || DB::table('news_metrics')->where('scope', 'minute')->whereBetween('bucket', [$start, $end])->where('data->mode', '!=', 'off')->exists()) {
                $this->error('Complete an uninterrupted pre-News baseline first.');

                return self::FAILURE;
            }
            if (config('news.baseline_since') !== null && ! array_sum(array_column($data['workers'], 'minutes'))) {
                $this->error('No workers reported resource measurements.');

                return self::FAILURE;
            }
            NewsMetrics::store('baseline', $end, $data);
        }
        $this->line(json_encode($data, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
