<?php

namespace App\Console\Commands;

use App\Domain\News\EventSources;
use App\Domain\News\EventStudy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ScheduledIntelligence extends Command
{
    protected $signature = 'trademinator:scheduled-events {task=status : collect, study, blocks or status}';

    protected $description = 'Observe official scheduled events in shadow mode';

    public function handle(EventSources $sources, EventStudy $study): int
    {
        if (! Schema::hasTable('scheduled_samples')) {
            return self::SUCCESS;
        }
        $task = $this->argument('task');
        $lock = Cache::lock('scheduled:'.($task === 'collect' || $task === 'blocks' ? 'sources' : $task), 480);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $result = match ($task) {
                'collect' => $sources->collect(),
                'blocks' => $this->refreshBlocks($sources),
                'study' => ['markets_scanned' => $study->run()],
                default => ['mode' => 'shadow', 'events' => DB::table('scheduled_revisions')->where('current', true)->count(), 'windows' => DB::table('scheduled_windows')->whereNotNull('due')->count(), 'samples' => DB::table('scheduled_samples')->count(), 'sources' => Cache::get('scheduled:health'), 'chains' => array_keys(config('scheduled.chains')), 'block_health' => Cache::get('scheduled:block-health', [])]
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            if ($task === 'collect') {
                Cache::put('scheduled:health', $result, 86400);
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function refreshBlocks(EventSources $sources): array
    {
        return ['block_health' => $sources->blocks()];
    }
}
