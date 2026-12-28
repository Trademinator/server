<?php

namespace App\Console\Commands;

use App\Domain\News\EventArchive;
use App\Domain\News\HistoricalSources;
use App\Domain\News\HistoricalStudy;
use App\Jobs\StudyEventHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class HistoricalEvents extends Command
{
    protected $signature = 'trademinator:event-history {operation=status}';

    protected $description = 'Seed, plan, dispatch or inspect scheduled event history in shadow mode';

    public function handle(HistoricalSources $sources, EventArchive $archive, HistoricalStudy $study): int
    {
        $op = $this->argument('operation');
        if ($op === 'status') {
            $this->line(json_encode(['mode' => 'shadow', 'events' => DB::table('sei_events')->count(), 'samples' => DB::table('sei_samples')->count(), 'work' => DB::table('sei_work')->groupBy('state')->selectRaw('state,count(*) as total')->pluck('total', 'state'), 'sources' => DB::table('sei_sources')->count(), 'errors' => DB::table('sei_sources')->whereNotNull('error')->pluck('error', 'source')], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if (! config('history_backfill.enabled')) {
            return self::SUCCESS;
        }
        if ($op === 'seed') {
            $sources->seed();
        }
        if (in_array($op, ['seed', 'plan'], true)) {
            $archive->completed();
            $study->plan();
        } elseif ($op === 'dispatch') {
            if (DB::table('sei_work')->where('due', '<=', now()->timestamp)->exists() && Queue::size(config('history_backfill.queue')) < 8) {
                for ($i = 0; $i < 4; $i++) {
                    StudyEventHistory::dispatch($i);
                }
            }
            $sources->advance();
        } else {
            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
