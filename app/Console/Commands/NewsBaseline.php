<?php

namespace App\Console\Commands;

use App\Domain\News\NewsMetrics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class NewsBaseline extends Command
{
    protected $signature = 'trademinator:news-baseline {--report} {--freeze} {--minutes=1440}';

    protected $description = 'Measure and freeze a pre-News operating baseline';

    public function handle(): int
    {
        $end = intdiv(now()->timestamp, 60) - 1;
        $n = max(1, min(4320, (int) $this->option('minutes')));
        $data = $this->option('report') || $this->option('freeze') ? NewsMetrics::summary($end - $n + 1, $end) : NewsMetrics::sample();
        if ($this->option('freeze')) {
            if (config('news.mode') !== 'off' || $data['minutes'] < $n || DB::table('news_metrics')->where('scope', 'minute')->whereBetween('bucket', [$end - $n + 1, $end])->where('data->mode', '!=', 'off')->exists()) {
                $this->error('Complete an uninterrupted pre-News baseline first.');

                return self::FAILURE;
            }
            NewsMetrics::store('baseline', $end, $data);
        }
        $this->line(json_encode($data, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
