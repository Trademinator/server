<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\TournamentComparison;
use Illuminate\Console\Command;
use Throwable;

final class FreezeTournamentComparison extends Command
{
    protected $signature = 'trademinator:tournament-cohort
        {dataset? : Frozen source dataset UUID}
        {--max-rows=2400 : Maximum scoring rows (100 to 4000). Training uses all eligible history}
        {--inspect= : Verify and inspect an existing cohort SHA-256 without writing}';

    protected $description = 'Freeze or inspect immutable research comparison inputs without training or promotion';

    public function handle(TournamentComparison $comparisons): int
    {
        try {
            $dataset = $this->argument('dataset');
            $inspect = $this->option('inspect');
            if (($dataset === null) === ($inspect === null)) {
                $this->error('Provide one dataset UUID or --inspect=COHORT_SHA256.');

                return self::FAILURE;
            }
            $limit = filter_var($this->option('max-rows'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 100 || $limit > 4000) {
                $this->error('--max-rows must be between 100 and 4000.');

                return self::FAILURE;
            }
            $hash = $inspect === null ? $comparisons->freeze((string) $dataset, $limit) : (string) $inspect;
            $cohort = $comparisons->load($hash);
            unset($cohort['rows']);
            foreach ($cohort['targets'] as &$target) {
                $target['eligible_rows'] = count($target['indices']);
                unset($target['indices']);
                $target['holdout'] = $this->splitSummary($target['holdout']);
                $target['folds'] = array_map($this->splitSummary(...), $target['folds']);
            }
            unset($target);
            $this->line(json_encode(['cohort_sha256' => $hash, ...$cohort], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }

    private function splitSummary(array $split): array
    {
        $split['train_rows'] = count($split['train']);
        $split['test_rows'] = count($split['test']);
        unset($split['train'], $split['test']);

        return $split;
    }
}
