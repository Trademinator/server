<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\FairResearchTournament;
use Illuminate\Console\Command;
use Throwable;

final class RunFairTournament extends Command
{
    protected $signature = 'trademinator:tournament-compare {cohort : Verified frozen comparison SHA-256}
        {--budget-seconds=600 : Total evaluation budget, 1 to 900 seconds}';

    protected $description = 'Run one explicitly requested research-only fair comparison in bounded subprocesses';

    public function handle(FairResearchTournament $tournament): int
    {
        try {
            $budget = filter_var($this->option('budget-seconds'), FILTER_VALIDATE_INT);
            if ($budget === false || $budget < 1 || $budget > 900) {
                $this->error('Choose a budget from 1 to 900 seconds.');

                return self::FAILURE;
            }
            $report = $tournament->run((string) $this->argument('cohort'), $budget);
            $this->line('Run UUID: '.$report['run_id']);
            foreach ($report['tasks']['action']['balance_policy']['rules']['assumptions'] ?? [] as $note) {
                $this->warn('Research assumption — '.$note);
            }
            $rows = [];
            foreach ($report['tasks'] as $target => $task) {
                $rows[] = [ucfirst($target), $task['complete_evaluation'] ? 'Complete' : 'Incomplete',
                    $task['research_leader'] ?? 'None', $task['incumbent_holdout']['status'],
                    $task['incumbent_holdout']['reason'] ?? 'Comparable automatic target'];
            }
            $this->table(['Target', 'Evaluation', 'Research leader', 'Incumbent', 'Incumbent detail'], $rows);
            $this->info('Research only. No production model or shadow artifact was changed.');

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
