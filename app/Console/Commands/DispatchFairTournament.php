<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DailyTournamentWindows;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentDispatchCandidates;
use App\Domain\Intelligence\TournamentProfit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchFairTournament extends Command
{
    protected $signature = 'trademinator:tournament-dispatch {cohort? : Frozen cohort SHA-256}
        {--eligible : Prepare a bounded batch of currently eligible subscribed market heads}
        {--dry-run : Preview --eligible without saving cohorts, starting runs or dispatching jobs}
        {--limit=4 : Maximum markets for --eligible, 1 to 8}
        {--max-rows=2400 : Scoring sample cap for --eligible. Training uses all eligible history}';

    protected $description = 'Create durable fair research tournament work on the existing tournament queue';

    public function handle(DistributedTournament $tournaments, TournamentDispatchCandidates $candidates): int
    {
        try {
            $cohort = $this->argument('cohort');
            $preview = (bool) $this->option('dry-run');
            if ($preview && ! $this->option('eligible')) {
                $this->error('--dry-run requires --eligible.');

                return self::FAILURE;
            }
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
            if (! $preview) {
                $tournaments->assertQueue();
            }
            $started = $errors = $skipped = 0;
            if ($cohort !== null) {
                $run = $tournaments->start((string) $cohort);
                $this->line('Run UUID: '.$run);
                $evidence = DB::table('intelligence_tournament_runs')->where('run_id', $run)
                    ->selectRaw("JSON_EXTRACT(manifest, '$.thresholds.action.balance.rules.assumptions') AS notes")->first();
                foreach (json_decode($evidence->notes ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $note) {
                    $this->warn('Research assumption — '.$note);
                }
                $started++;
            } else {
                $profit = TournamentProfit::identity();
                foreach ($candidates->eligibleHeads() as $head) {
                    $period = json_decode($head->report, true, flags: JSON_THROW_ON_ERROR)['period'];
                    if (DB::table('tournament_distributed_runs')->where('active_market_key', $head->market_key)->exists()
                        || DB::table('intelligence_tournament_runs as r')->join('tournament_distributed_runs as d', 'd.run_id', '=', 'r.run_id')
                            ->where('r.dataset_id', $head->dataset_id)->where('d.phase', 'completed')
                            ->where('r.manifest->selection_policy', $period === '1d' ? DailyTournamentWindows::SELECTION : TournamentBalanceComparison::SELECTION)
                            ->where('r.manifest->training_policy', TournamentComparison::TRAINING_POLICY)
                            ->where('r.manifest->thresholds->action->balance->status', 'ready')
                            ->where('r.manifest->thresholds->action->balance->version', TournamentBalanceComparison::VERSION)
                            ->where('r.manifest->thresholds->action->balance->profit->algorithm', $profit['algorithm'])
                            ->where('r.manifest->thresholds->action->balance->profit->package->reference', $profit['package']['reference'])
                            ->where('r.manifest->thresholds->action->balance->profit->package->version', $profit['package']['version'])
                            // MariaDB's JSON_VALUE only returns scalars. The empty list is a JSON array.
                            ->whereRaw("JSON_EXTRACT(r.manifest, '$.thresholds.action.balance.missing') = ?", ['[]'])->exists()) {
                        continue;
                    }
                    try {
                        $request = $tournaments->requestEligible($head->dataset_id, $rows, $preview);
                        if (isset($request['reason'])) {
                            $skipped++;
                            $this->warn("Skipped {$request['market']} ({$request['reason']}).");

                            continue;
                        }
                        $this->line($preview ? 'Ready: '.$request['market'] : 'Run UUID: '.$request['run_id']);
                        foreach ($request['assumptions'] ?? [] as $note) {
                            $this->warn("  Research assumption for {$request['market']} — {$note}");
                        }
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
            if ($preview) {
                $this->info("Preview: {$started} ready, {$skipped} skipped, {$errors} errors. No runs or jobs created.");

                return $errors ? self::FAILURE : self::SUCCESS;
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
