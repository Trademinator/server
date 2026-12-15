<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentDispatchCandidates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchFairTournament extends Command
{
    protected $signature = 'trademinator:tournament-dispatch {cohort? : Frozen cohort SHA-256}
        {--eligible : Prepare a bounded batch of currently eligible subscribed market heads}
        {--limit=4 : Maximum markets for --eligible, 1 to 8}
        {--max-rows=2400 : Sample cap for --eligible}';

    protected $description = 'Create durable fair research tournament work on the existing tournament queue';

    public function handle(DistributedTournament $tournaments, TournamentComparison $comparisons, TournamentDispatchCandidates $candidates): int
    {
        try {
            $cohort = $this->argument('cohort');
            if (($cohort === null) === ! $this->option('eligible')) {
                $this->error('Choose one frozen cohort SHA-256 or --eligible.');

                return self::FAILURE;
            }
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            $rows = filter_var($this->option('max-rows'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > DistributedTournament::MAX_ACTIVE_RUNS
                || $rows === false || $rows < 100 || $rows > 4000) {
                $this->error('Invalid market limit or comparison sample cap.');

                return self::FAILURE;
            }
            $tournaments->assertQueue();
            $started = $errors = 0;
            if ($cohort !== null) {
                $this->line('Run UUID: '.$tournaments->start((string) $cohort));
                $started++;
            } else {
                foreach ($candidates->eligibleHeads() as $head) {
                    if (DB::table('tournament_distributed_runs')->where('active_market_key', $head->market_key)->exists()
                        || DB::table('intelligence_tournament_runs as r')->join('tournament_distributed_runs as d', 'd.run_id', '=', 'r.run_id')
                            ->where('r.dataset_id', $head->dataset_id)->where('d.phase', 'completed')
                            ->where('r.manifest->selection_policy', TournamentBalanceComparison::SELECTION)->exists()) {
                        continue;
                    }
                    try {
                        $hash = $comparisons->freeze($head->dataset_id, $rows);
                        $this->line('Run UUID: '.$tournaments->start($hash));
                        $started++;
                    } catch (Throwable $error) {
                        $errors++;
                        $this->warn($head->dataset_id.': '.$error->getMessage());
                    }
                    if ($started + $errors >= $limit) {
                        break;
                    }
                }
            }
            $dispatch = $tournaments->dispatch();
            $this->info("Run requests: {$started}; errors: {$errors}; step messages queued: {$dispatch['queued']}.");

            return $errors || $dispatch['errors'] ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
