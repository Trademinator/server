<?php

namespace App\Console\Commands;

use App\Domain\News\NewsMetrics;
use App\Domain\News\NewsReadiness;
use Illuminate\Console\Command;

final class NewsReadinessReport extends Command
{
    protected $signature = 'trademinator:news-readiness {--snapshot}';

    protected $description = 'Inspect pilot exposure, coverage, latency, delivery and rollout evidence';

    public function handle(NewsReadiness $readiness): int
    {
        $data = $readiness->report();
        if ($this->option('snapshot')) {
            NewsMetrics::store('readiness', 0, $data);
        }
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
