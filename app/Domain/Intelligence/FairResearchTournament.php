<?php

namespace App\Domain\Intelligence;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Explicit research-only comparison on immutable cohorts.
 * Do not feed tuned results into the legacy full-prefix shadow publisher.
 */
final class FairResearchTournament
{
    public const VERSION = 'fair-research-tournament-v1';

    public const MAX_VARIANTS = 3;

    public const CANDIDATE_SECONDS = 120;

    public function __construct(
        private TournamentComparison $comparisons,
        private TournamentRunStore $runs,
        private FairCandidateEvaluator $evaluator,
        private FairIncumbentComparison $incumbent,
        private TournamentBalanceComparison $balances,
    ) {}

    public function run(string $cohortHash, int $budgetSeconds = 600, bool $isolate = true): array
    {
        if ($budgetSeconds < 1 || $budgetSeconds > 900) {
            throw new InvalidArgumentException('Evaluation budget must be between 1 and 900 seconds.');
        }
        $cohort = $this->comparisons->load($cohortHash);
        // Keep simultaneous explicit runs on the same market from multiplying
        // resource use; a lease longer than the hard evaluation budget.
        $lock = Cache::lock('trademinator:fair-tournament:'.TournamentComparison::marketKey($cohort), $budgetSeconds + 120);
        if (! $lock->get()) {
            throw new RuntimeException('A fair evaluation is already running for this market.');
        }
        try {
            if (DB::table('tournament_distributed_runs')->where('active_market_key', TournamentComparison::marketKey($cohort))->exists()) {
                throw new RuntimeException('A distributed fair evaluation is already active for this market.');
            }

            return $this->evaluate($cohortHash, $cohort, $budgetSeconds, $isolate);
        } finally {
            $lock->release();
        }
    }

    /** Freeze all candidate parameters before either foreground or distributed evaluation. */
    public function manifest(string $hash, array $cohort, ?int $budget, string $mode, ?array $balance = null): array
    {
        $registry = AlgorithmRegistry::current();
        $runtime = FairCandidateEvaluator::runtime();
        $plans = [];
        $thresholds = [];
        foreach (TournamentComparison::TARGETS as $target => $classes) {
            $thresholds[$target] = ResearchAlgorithmParameters::relativeThresholds($target);
            $plans[$target] = [];
            foreach ($registry->researchIds($target) as $algorithm) {
                $definition = $registry->research($algorithm, $target);
                $base = $definition->researchSettings((array) config('intelligence', []));
                $variants = $definition instanceof TunableResearchLearner ? $definition->searchSettings($base) : [$base];
                if ($variants === [] || count($variants) > self::MAX_VARIANTS) {
                    throw new RuntimeException('Research search space exceeds the declared equal variant budget.');
                }
                foreach ($variants as $settings) {
                    $id = ComparisonDigest::hash($settings);
                    $splits = [];
                    $folds = $cohort['targets'][$target]['folds'];
                    foreach ([...$folds, $cohort['targets'][$target]['holdout']] as $ordinal => $split) {
                        // Fixed seed by target and role, independent even of the
                        // cohort digest (which includes final holdout labels).
                        $splitHash = $split['split_sha256'];
                        $role = $ordinal === count($folds) ? 'holdout' : 'fold-'.$ordinal;
                        $splits[$splitHash] = [
                            'seed' => (int) hexdec(substr(hash('sha256', self::VERSION.'|'.$target.'|'.$role), 0, 7)),
                            'parameters' => $definition->parameters(count($split['train']), $settings),
                        ];
                    }
                    if (isset($plans[$target][$algorithm][$id])) {
                        throw new RuntimeException('Duplicate research parameter configuration.');
                    }
                    $plans[$target][$algorithm][$id] = [
                        'policy' => $definition->researchPolicy(), 'settings' => $settings,
                        'splits' => $splits,
                    ];
                }
            }
        }
        $thresholds['action']['balance'] = $balance ?? $this->balances->freeze($cohort);
        if (DailyTournamentWindows::applies($cohort)) {
            $thresholds['action']['profit_window'] = DailyTournamentWindows::SELECTION;
        }
        $pin = $this->incumbent->pin($cohort);

        return [
            'version' => TournamentRunStore::VERSION, 'evaluator_version' => self::VERSION,
            'metrics_version' => FairTournamentMetrics::VERSION, 'cohort_sha256' => $hash,
            'comparison_version' => $cohort['version'], 'training_policy' => $cohort['training_policy'] ?? null,
            'dataset_id' => $cohort['dataset_id'], 'exchange' => $cohort['exchange'], 'symbol' => $cohort['symbol'], 'period' => $cohort['period'],
            'source_rows_sha256' => $cohort['source_rows_sha256'], 'source_manifest_sha256' => $cohort['source_manifest_sha256'],
            'sample_sha256' => $cohort['sample_sha256'], 'runtime' => $runtime, 'candidates' => $plans, 'thresholds' => $thresholds,
            'execution_mode' => $mode, 'maximum_variants_per_algorithm' => self::MAX_VARIANTS,
            'candidate_seconds' => self::CANDIDATE_SECONDS, 'evaluation_budget_seconds' => $budget,
            'seed_policy' => 'mt19937_fixed_by_version_target_split_role_independent_of_holdout_labels_php_tensor_only',
            'selection_policy' => TournamentBalanceComparison::selection($cohort),
            'outcome_incumbent' => $this->incumbent->pin($cohort, 'outcome'),
            'incumbent' => $pin, 'qualification' => 'research_only_not_production_evidence',
        ];
    }

    private function evaluate(string $hash, array $cohort, int $budget, bool $isolate): array
    {
        $deadline = hrtime(true) + $budget * 1_000_000_000;
        $manifest = $this->manifest($hash, $cohort, $budget, $isolate ? 'isolated' : 'inline_test');
        $plans = $manifest['candidates'];
        $thresholds = $manifest['thresholds'];
        $runtime = $manifest['runtime'];
        $id = $this->runs->begin($hash, $cohort, $manifest);
        try {
            $tasks = [];
            foreach (TournamentComparison::TARGETS as $target => $classes) {
                $pin = $target === 'outcome' ? $manifest['outcome_incumbent'] : $manifest['incumbent'];
                $tasks[$target] = $this->evaluateTarget($cohort, $target, $classes, $plans[$target], $thresholds[$target], $runtime, $deadline, $isolate, $pin);
            }
            $report = $this->report($id, $cohort, $manifest, $tasks);
            // Fair runs have a different evaluator contract and cannot be
            // consumed by the old automatic shadow-refit path.
            $this->runs->complete($id, $cohort, $report, publishLatest: false);

            return $report;
        } catch (Throwable $error) {
            $this->runs->fail($id, $error);
            throw $error;
        }
    }

    public function report(string $id, array $cohort, array $manifest, array $tasks): array
    {
        $hash = $manifest['cohort_sha256'];

        return [
            'version' => self::VERSION, 'status' => 'research_only', 'run_id' => $id,
            'run_manifest_sha256' => ComparisonDigest::hash($manifest), 'cohort_sha256' => $hash,
            'dataset_id' => $cohort['dataset_id'], 'source_rows_sha256' => $cohort['source_rows_sha256'], 'sample_sha256' => $cohort['sample_sha256'],
            'exchange' => $cohort['exchange'], 'symbol' => $cohort['symbol'], 'period' => $cohort['period'],
            'runtime' => $manifest['runtime'], 'qualification' => $manifest['qualification'],
            'incumbent' => $manifest['incumbent'], 'tasks' => $tasks, 'generated_at' => now()->toIso8601String(),
        ];
    }

    private function evaluateTarget(array $cohort, string $target, array $classes, array $plans, array $thresholds,
        array $runtime, int $deadline, bool $isolate, array $pin): array
    {
        $selection = $this->selectTarget($cohort, $target, $classes, $plans, $thresholds,
            fn (string $algorithm, string $variant, array $plan, array $split): array => $this->evaluateSplit($cohort['rows'], $target, $algorithm, $variant, $plan, $split, $thresholds, $runtime, $deadline, $isolate, false));

        return $this->finishTarget($cohort, $target, $selection, $thresholds,
            fn (string $algorithm, string $variant): array => $this->evaluateSplit($cohort['rows'], $target, $algorithm, $variant,
                $plans[$algorithm][$variant], $cohort['targets'][$target]['holdout'], $thresholds, $runtime, $deadline, $isolate, true),
            fn (): array => $this->incumbent->evaluate($pin, $cohort, $target, $thresholds['minimum_prediction_probability'], $deadline));
    }

    /** Selection consumes validation results only, regardless of the execution mode. */
    public function selectTarget(array $cohort, string $target, array $classes, array $plans, array $thresholds, Closure $evaluate): array
    {
        $rows = $cohort['rows'];
        $task = $cohort['targets'][$target];
        $folds = $task['folds'];
        $holdout = $task['holdout'];
        $baselines = [];
        foreach ($folds as $split) {
            $baselines[] = FairTournamentMetrics::baseline(TournamentComparison::materialize($rows, $split['train']),
                TournamentComparison::materialize($rows, $split['test']), $target, $classes);
        }
        $candidates = [];
        $allComplete = $plans !== [];
        $leaders = [];
        // First complete EVERY search on walk-forward folds. Neither variant
        // selection nor algorithm selection can observe final holdout scores.
        foreach ($plans as $algorithm => $variants) {
            $results = [];
            foreach ($variants as $variant => $plan) {
                $evaluations = [];
                foreach ($folds as $split) {
                    $evaluations[] = $evaluate($algorithm, $variant, $plan, $split);
                }
                $validation = FairTournamentRanking::validate($evaluations, $baselines, $target, $thresholds);
                $allComplete = $allComplete && $validation['complete'];
                $results[$variant] = ['settings' => $plan['settings'], 'folds' => $evaluations, 'validation' => $validation];
            }
            $ordered = FairTournamentRanking::order($results);
            $selected = array_key_first($ordered);
            $candidates[$algorithm] = [
                'selected_variant' => $selected, 'variants' => $results,
                'validation' => $ordered[$selected]['validation'],
                'validation_rank' => array_keys($ordered),
            ];
            $leaders[$algorithm] = ['validation' => $ordered[$selected]['validation']];
        }
        $ranked = FairTournamentRanking::order($leaders);
        $validationLeader = array_key_first($ranked);
        if (! $allComplete || $validationLeader === null || ! $ranked[$validationLeader]['validation']['validation_eligible']) {
            $validationLeader = null;
        }

        $balancePolicy = $thresholds['balance'] ?? null;
        $tied = [];
        if ($balancePolicy !== null && ! DailyTournamentWindows::applies($cohort) && $validationLeader !== null) {
            $best = $ranked[$validationLeader]['validation']['balance'];
            foreach ($ranked as $name => $entry) {
                if ($entry['validation']['validation_eligible'] && TournamentBalanceReplay::compare($entry['validation']['balance'], $best) === 0) {
                    $tied[] = $name;
                }
            }
            if (count($tied) > 1) {
                $validationLeader = null;
            }
        }

        return [
            ...($balancePolicy === null ? [] : [
                'balance_policy' => array_diff_key($balancePolicy, ['windows' => true]),
                'balance_tie' => count($tied) > 1 ? $tied : [],
            ]),
            'target_sha256' => $task['target_sha256'], 'holdout_split_sha256' => $holdout['split_sha256'],
            'excluded' => $task['excluded'], 'legacy_action_times' => $task['legacy_action_times'],
            'complete_search' => $allComplete, 'fold_baselines' => $baselines,
            'validation_rank' => array_keys($ranked), 'validation_leader' => $validationLeader, 'candidates' => $candidates,
        ];
    }

    /** The previously selected variants are immutable before holdouts are dispatched. */
    public function finishTarget(array $cohort, string $target, array $selection, array $thresholds, Closure $evaluate, Closure $evaluateIncumbent): array
    {
        $holdout = $cohort['targets'][$target]['holdout'];
        $candidates = $selection['candidates'];
        $allComplete = $selection['complete_search'];
        $validationLeader = $selection['validation_leader'];
        // All parameters are locked. The daily Action tournament scores those variants
        // in its final 30 days. Other policies only confirm the validation leader.
        $allHoldoutsComplete = $candidates !== [];
        foreach ($candidates as $algorithm => &$candidate) {
            $variant = $candidate['selected_variant'];
            $result = $candidate['validation']['complete']
                ? $evaluate($algorithm, $variant)
                : ['status' => 'unavailable', 'reason' => 'validation_incomplete', 'score' => null, 'split_sha256' => $holdout['split_sha256']];
            if (isset($thresholds['balance'])) {
                $result['balance'] = TournamentBalanceReplay::run($thresholds['balance'], [$result]);
            }
            $candidate['holdout'] = $result;
            $allHoldoutsComplete = $allHoldoutsComplete && ($result['status'] ?? null) === 'evaluated';
            $candidate += FairTournamentRanking::confirm($result, $target, $thresholds);
            $candidate['eligible'] = $allComplete && $candidate['validation']['validation_eligible'] && $candidate['holdout_confirmed'];
        }
        unset($candidate);
        foreach ($candidates as &$candidate) {
            $candidate['eligible'] = $candidate['eligible'] && $allHoldoutsComplete;
        }
        unset($candidate);
        // Directional precision remains an evidence gate. Another learner's higher
        // precision cannot override the balance ranking of qualified candidates.
        $relative = FairTournamentRanking::usesRelativeQuality($thresholds) && ! isset($thresholds['balance']);
        $relativeHoldout = $relative ? RelativePrimaryQuality::research($target, $validationLeader, $candidates, $allComplete && $allHoldoutsComplete) : null;
        if ($relative && $validationLeader !== null && ($relativeHoldout['quality_gate_passed'] ?? null) !== true) {
            $candidates[$validationLeader]['holdout_confirmed'] = false;
            $candidates[$validationLeader]['eligible'] = false;
            $candidates[$validationLeader]['holdout_failed_gates'][] = 'relative_holdout_quality_not_established';
        }
        $selected = $validationLeader;
        if ($target === 'action' && DailyTournamentWindows::applies($cohort)) {
            $profit = FairTournamentRanking::dailyProfit($candidates, $allComplete && $allHoldoutsComplete);
            $selection = [...$selection, ...$profit];
            $selected = $profit['profit_leader'];
        }
        // A failed quality gate vetoes the winner. There is no runner-up substitution.
        $leader = $allHoldoutsComplete && $selected !== null && $candidates[$selected]['eligible'] ? $selected : null;
        $incumbent = $evaluateIncumbent();
        $comparison = ['status' => 'unavailable', 'reason' => $incumbent['reason'] ?? 'no_confirmed_research_leader'];
        if (($incumbent['status'] ?? null) === 'evaluated' && $leader !== null) {
            $challenger = $candidates[$leader]['holdout'];
            if ($incumbent['split_sha256'] === $challenger['split_sha256']
                && $incumbent['evaluated'] === $challenger['evaluated']
                && is_numeric($incumbent['score'] ?? null) && is_numeric($challenger['score'] ?? null)) {
                $paired = ['both_supported' => 0, 'challenger_only_supported' => 0, 'incumbent_only_supported' => 0,
                    'neither_supported' => 0, 'challenger_only_correct' => 0, 'incumbent_only_correct' => 0];
                foreach ($challenger['observations'] as $i => $a) {
                    $b = $incumbent['observations'][$i];
                    if ([$a['decision_at_ms'], $a['actual']] !== [$b['decision_at_ms'], $b['actual']]) {
                        throw new RuntimeException('Incumbent and challenger holdout observations differ.');
                    }
                    $paired[match (true) {
                        $a['supported'] && $b['supported'] => 'both_supported',
                        $a['supported'] => 'challenger_only_supported',
                        $b['supported'] => 'incumbent_only_supported',
                        default => 'neither_supported',
                    }]++;
                    $ac = $a['supported'] && $a['actual'] === $a['predicted'];
                    $bc = $b['supported'] && $b['actual'] === $b['predicted'];
                    $paired['challenger_only_correct'] += (int) ($ac && ! $bc);
                    $paired['incumbent_only_correct'] += (int) ($bc && ! $ac);
                }
                $comparison = [
                    'status' => 'comparable_research_only', 'algorithm' => $leader, 'split_sha256' => $holdout['split_sha256'],
                    'score_delta' => $challenger['score'] - $incumbent['score'],
                    'coverage_delta' => $challenger['coverage'] - $incumbent['coverage'], 'paired_counts' => $paired,
                    'basis' => 'automatic_targets_only_not_paper_or_production_fusion',
                    ...($relative ? ['relative_quality' => RelativePrimaryQuality::compare($target, $challenger, $incumbent,
                        RelativePrimaryQuality::sameHoldout($challenger, $incumbent))] : []),
                ];
            }
        }

        return [
            ...$selection,
            'complete_holdouts' => $allHoldoutsComplete,
            'complete_evaluation' => $allComplete && $allHoldoutsComplete, 'research_leader' => $leader,
            'candidates' => $candidates, 'incumbent_holdout' => $incumbent, 'incumbent_comparison' => $comparison,
            ...($relative ? ['relative_holdout' => $relativeHoldout] : []),
            'production_eligible' => false,
        ];
    }

    public function evaluateSplit(array $rows, string $target, string $algorithm, string $variant, array $plan,
        array $split, array $thresholds, array $runtime, int $deadline, bool $isolate, bool $retain, bool $retainFit = false): array
    {
        $splitHash = $split['split_sha256'];
        $input = [
            'version' => self::VERSION, 'algorithm' => $algorithm, 'target' => $target,
            'variant_id' => $variant, 'split_sha256' => $splitHash,
            'train' => TournamentComparison::materialize($rows, $split['train']),
            'test' => TournamentComparison::materialize($rows, $split['test']),
            'settings' => $plan['settings'], 'policy' => $plan['policy'],
            'parameters' => $plan['splits'][$splitHash]['parameters'], 'seed' => $plan['splits'][$splitHash]['seed'],
            'runtime' => $runtime, 'minimum_probability' => $thresholds['minimum_prediction_probability'],
            'retain_observations' => $retain,
            ...($retainFit ? ['retain_fitted_state' => true] : []),
        ];
        if ($target === 'action' && isset($thresholds['balance']['windows'][$splitHash])) {
            $input['balance_queries'] = [];
            $input['balance_times'] = [];
            $scored = array_flip($split['test']);
            if (isset($split['balance_first'])) {
                $input['balance_from_ms'] = $split['window_from_ms'];
            }
            foreach ($thresholds['balance']['windows'][$splitHash] as $offset => $frame) {
                $index = ($split['balance_first'] ?? $split['test'][0]) + $offset;
                $row = $rows[$index];
                if ($row['decision_at_ms'] !== $frame['decision_at_ms']) {
                    throw new RuntimeException('Balance evidence does not match the frozen sample.');
                }
                $input['balance_times'][] = $row['decision_at_ms'];
                if (! isset($scored[$index])) {
                    $input['balance_queries'][] = array_intersect_key($row, array_flip(['vector', 'feature_weights', 'decision_at_ms']));
                }
            }
        }
        $failure = static fn (string $reason): array => [
            'status' => 'unavailable', 'reason' => $reason, 'score' => null,
            'algorithm' => $algorithm, 'target' => $target, 'variant_id' => $variant, 'split_sha256' => $splitHash,
        ];
        $seconds = min(self::CANDIDATE_SECONDS, ($deadline - hrtime(true)) / 1e9);
        if ($seconds <= 0) {
            return $failure('evaluation_budget_exhausted');
        }
        $file = null;
        try {
            if ($isolate) {
                $file = tempnam(sys_get_temp_dir(), 'tm-fair-');
                if ($file === false) {
                    return $failure('temporary_file_unavailable');
                }
                chmod($file, 0600);
                $bytes = ComparisonDigest::encode($input);
                if (file_put_contents($file, $bytes, LOCK_EX) !== strlen($bytes)) {
                    return $failure('incomplete_candidate_input');
                }
                $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', base_path('tools/tournament-fair-candidate.php'), $file, hash('sha256', $bytes)],
                    base_path(), null, null, $seconds);
                $process->run();
                if (! $process->isSuccessful()) {
                    return $failure('candidate_subprocess_failed');
                }
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            } else {
                $result = $this->evaluator->evaluate($input);
            }
            if (! is_array($result) || ($result['input_sha256'] ?? null) !== ComparisonDigest::hash($input)
                || ($result['algorithm'] ?? null) !== $algorithm || ($result['target'] ?? null) !== $target
                || ($result['split_sha256'] ?? null) !== $splitHash || ($result['variant_id'] ?? null) !== $variant
                || ($result['seed'] ?? null) !== $input['seed']
                || (($result['status'] ?? null) === 'evaluated' && ($result['evaluated'] ?? null) !== count($input['test']))) {
                return $failure('candidate_result_contract_mismatch');
            }

            return $result;
        } catch (ProcessTimedOutException) {
            return $failure('candidate_timeout');
        } catch (Throwable $error) {
            return $failure('candidate_error: '.$error::class);
        } finally {
            if (is_string($file)) {
                @unlink($file);
            }
        }
    }
}
