<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\TournamentDispatchCandidates;
use App\Domain\Intelligence\WeeklyTournament;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('trademinator:tournament-weekly {--limit=4 : Batch size per phase, 1 to 20} {--dry-run : Display status and eligible sources without scheduling, closing or switching}')]
#[Description('Advance weekly Action comparisons and switch verified winners on Saturdays from 06:00 Toronto time')]
final class WeeklyTournamentCommand extends Command
{
    public function handle(WeeklyTournament $weekly, TournamentDispatchCandidates $candidates): int
    {
        if (! Schema::hasTable('weekly_tournament_cycles') || ! Schema::hasTable('weekly_tournament_events')) {
            $this->error('Run the weekly tournament migration first.');

            return self::FAILURE;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        if ($limit === false) {
            return self::INVALID;
        }
        if ($this->option('dry-run')) {
            $this->info('Toronto '.now(WeeklyTournament::ZONE)->toDateTimeString().' · Saturday switch window '.(WeeklyTournament::switchWindow() ? 'open' : 'closed'));
            $this->line('Weekly rebuild at 06:30 · tournament intake from 08:00 · Toronto Saturdays');
            foreach (DB::table('weekly_tournament_cycles')->orderByDesc('updated_at')->limit($limit)->get() as $cycle) {
                $this->line(implode(' · ', [$cycle->week_start, $cycle->cycle_id, $cycle->state, $cycle->reason, $cycle->session_id ?? '']));
            }
            $count = 0;
            foreach ($candidates->eligibleHeads() as $head) {
                $market = json_decode($head->report, true, flags: JSON_THROW_ON_ERROR);
                $this->line('Ready source '.$market['exchange'].' '.$market['symbol'].' '.$market['period']);
                if (++$count >= $limit) {
                    break;
                }
            }
            $this->info('Preview only. No work queued or production changes made.');

            return self::SUCCESS;
        }

        $counts = $weekly->tick($limit);
        $this->info(sprintf('Scheduled %d · reviewed %d · errors %d', $counts['scheduled'], $counts['processed'], $counts['errors']));

        return $counts['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
