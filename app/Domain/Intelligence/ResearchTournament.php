<?php

namespace App\Domain\Intelligence;

use Composer\InstalledVersions;
use InvalidArgumentException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Shadow-only Rubix tournament. Never writes intelligence_heads or publishes
 * model artifacts. Scoring is sampled, training uses every eligible prior row.
 */
final class ResearchTournament
{
    public const VERSION = 'rubix-research-tournament-v2.3-validated';

    public const HISTORY_DAYS = 30;

    public const DEFAULT_MAX_ROWS = 2400;

    /** Historic built-in candidate list. Discovery uses AlgorithmRegistry. */
    public const CANDIDATES = ['weighted_knn', 'decision_tree', 'random_forest', 'neural_network'];

    public function __construct(private TournamentComparison $comparisons, private TournamentRunStore $runs) {}

    public function run(string $datasetId, int $maxRows = self::DEFAULT_MAX_ROWS, bool $isolate = false): array
    {
        return $this->runCohort($this->comparisons->freeze($datasetId, $maxRows), $isolate);
    }

    /** Evaluate an exact persisted cohort; the original dataset files need not still exist. */
    public function runCohort(string $cohortHash, bool $isolate = false): array
    {
        $cohort = $this->comparisons->load($cohortHash);
        $registry = AlgorithmRegistry::current();
        $candidates = [];
        $thresholds = [];
        foreach (TournamentComparison::TARGETS as $target => $classes) {
            $thresholds[$target] = ResearchAlgorithmParameters::validationThresholds($target);
            foreach ($registry->researchIds($target) as $name) {
                $definition = $registry->research($name, $target);
                $settings = $definition->researchSettings((array) config('intelligence', []));
                $splits = [...$cohort['targets'][$target]['folds'], $cohort['targets'][$target]['holdout']];
                $parameters = [];
                foreach ($splits as $split) {
                    $parameters[$split['split_sha256']] = $definition->parameters(count($split['train']), $settings);
                }
                $candidates[$target][$name] = [
                    'policy' => $definition->researchPolicy(), 'shadow_format' => $definition->shadowFormat(),
                    'evaluator_version' => self::VERSION, 'rubix_version' => InstalledVersions::getPrettyVersion('rubix/ml'),
                    'settings' => $settings, 'parameters_by_split' => $parameters,
                ];
            }
        }
        $manifest = [
            'version' => TournamentRunStore::VERSION,
            'cohort_sha256' => $cohortHash,
            'dataset_id' => $cohort['dataset_id'], 'exchange' => $cohort['exchange'],
            'symbol' => $cohort['symbol'], 'period' => $cohort['period'],
            'source_rows_sha256' => $cohort['source_rows_sha256'],
            'source_manifest_sha256' => $cohort['source_manifest_sha256'],
            'sample_sha256' => $cohort['sample_sha256'],
            'comparison_version' => $cohort['version'], 'training_policy' => $cohort['training_policy'] ?? null,
            'evaluator_version' => self::VERSION, 'rubix_version' => InstalledVersions::getPrettyVersion('rubix/ml'),
            'candidates' => $candidates, 'thresholds' => $thresholds,
            'execution_mode' => $isolate ? 'isolated' : 'inline',
            'randomness_policy' => 'learner_default_not_deterministically_seeded',
            'qualification' => 'research_only_not_production_evidence',
        ];
        $runId = $this->runs->begin($cohortHash, $cohort, $manifest);
        try {
            $tasks = [];
            foreach (TournamentComparison::TARGETS as $task => $classes) {
                $tasks[$task] = $this->evaluateTask($cohort['rows'], $cohort['targets'][$task], $task, $classes,
                    $candidates[$task] ?? [], $thresholds[$task], $isolate);
            }
            $report = [
                'version' => self::VERSION, 'rubix_version' => $manifest['rubix_version'],
                'status' => 'research_only', 'dataset_id' => $cohort['dataset_id'],
                'run_id' => $runId, 'cohort_sha256' => $cohortHash,
                'run_manifest_sha256' => ComparisonDigest::hash($manifest),
                'comparison_version' => $cohort['version'], 'training_policy' => $cohort['training_policy'] ?? null,
                'exchange' => $cohort['exchange'], 'symbol' => $cohort['symbol'], 'period' => $cohort['period'],
                'schema' => $cohort['schema'], 'feature_keys' => $cohort['feature_keys'], 'source_rows' => $cohort['source_rows'],
                'source_rows_sha256' => $cohort['source_rows_sha256'], 'sample_sha256' => $cohort['sample_sha256'],
                'sampled_rows' => $cohort['sampled_rows'], 'sample_limit' => $cohort['sample_limit'],
                'history_days' => $cohort['history_days'], 'history_from_ms' => $cohort['history_from_ms'],
                'history_as_of_ms' => $cohort['history_as_of_ms'], 'sample_policy' => $cohort['sample_policy'],
                'selection' => 'research_ranking_only_no_production_promotion',
                'qualification' => $manifest['qualification'],
                'tasks' => $tasks, 'generated_at' => now()->toIso8601String(),
            ];
            $this->runs->complete($runId, $cohort, $report);

            return $report;
        } catch (Throwable $error) {
            $this->runs->fail($runId, $error);
            throw $error;
        }
    }

    private function evaluateTask(array $rows, array $target, string $task, array $classes, array $candidates,
        array $thresholds, bool $isolate): array
    {
        $holdoutSplit = $target['holdout'];
        $train = TournamentComparison::materialize($rows, $holdoutSplit['train']);
        $test = TournamentComparison::materialize($rows, $holdoutSplit['test']);
        $output = ['train_rows' => count($train), 'holdout_rows' => count($test),
            'holdout_from_ms' => $holdoutSplit['test_from_ms'], 'candidates' => [],
            'target_sha256' => $target['target_sha256'], 'holdout_split_sha256' => $holdoutSplit['split_sha256'],
            'excluded' => $target['excluded'], 'legacy_action_times' => $target['legacy_action_times']];
        $output['baseline'] = $this->baseline($train, $task, $classes);
        $foldBaselines = [];
        $foldDefinitions = [];
        foreach ($target['folds'] as $split) {
            $foldTraining = TournamentComparison::materialize($rows, $split['train']);
            $foldTest = TournamentComparison::materialize($rows, $split['test']);
            $foldDefinitions[] = [$foldTraining, $foldTest, $split['split_sha256']];
            $foldBaselines[] = $this->evaluateBaseline($foldTraining, $foldTest, $task, $classes);
        }
        $output['fold_baselines'] = $foldBaselines;
        foreach ($candidates as $name => $candidateManifest) {
            $folds = [];
            // Expanding training windows; all candidates evaluated on identical chronological segments.
            // Final 20% holdout is never used in fold selection or candidate qualification.
            foreach ($foldDefinitions as [$foldTraining, $foldTest, $splitHash]) {
                $result = $this->evaluateCandidate($foldTraining, $foldTest, $task, $classes, $name, $isolate, $candidateManifest, $splitHash);
                $result['diagnostics'] ??= AlgorithmDiagnostics::research($result, $name, $task, 'unrecorded');
                unset($result['confusion']);
                $folds[] = $result;
            }
            $holdout = $this->evaluateCandidate($train, $test, $task, $classes, $name, $isolate, $candidateManifest, $holdoutSplit['split_sha256']);
            $holdout['diagnostics'] ??= AlgorithmDiagnostics::research($holdout, $name, $task, 'unrecorded');
            $evaluated = array_values(array_filter($folds,
                static fn (array $r): bool => $r['status'] === 'evaluated'));
            $scores = array_column($evaluated, 'score');
            $coverage = count($evaluated) ? array_sum(array_column($evaluated, 'coverage')) / count($evaluated) : 0;
            $mean = $scores ? array_sum($scores) / count($scores) : 0;
            $minimum = $scores ? min($scores) : 0;
            $directional = array_sum(array_column($evaluated, 'directional_predictions'));
            $reasons = [];
            if (count($evaluated) !== $thresholds['minimum_folds']) {
                $reasons[] = 'incomplete_walk_forward';
            }
            if ($mean < $thresholds['minimum_mean_score']) {
                $reasons[] = 'low_validation_quality';
            }
            if ($minimum < $thresholds['minimum_fold_score']) {
                $reasons[] = 'unstable_fold_quality';
            }
            if ($coverage < $thresholds['minimum_coverage']) {
                $reasons[] = 'low_validation_coverage';
            }
            if ($task === 'action' && $directional < $thresholds['minimum_directional_predictions']) {
                $reasons[] = 'insufficient_directional_predictions';
            }
            // Conservative interval discourages high precision based on a handful of BUY/SELL calls.
            $directionalCorrect = array_sum(array_column($evaluated, 'directional_correct'));
            $wilsonLower = $this->wilsonLower($directionalCorrect, $directional);
            if ($task === 'action' && $wilsonLower < $thresholds['minimum_directional_wilson_lower_95']) {
                $reasons[] = 'directional_wilson_lower_bound';
            }
            $referenceScores = array_column($foldBaselines, 'score');
            $reference = $referenceScores ? array_sum($referenceScores) / count($referenceScores) : 0.0;
            if ($mean <= $reference + $thresholds['minimum_baseline_margin_exclusive']) {
                $reasons[] = 'below_walk_forward_baseline';
            }
            $calibration = $this->calibration($folds);
            $calibrationError = $this->calibrationError($calibration);
            if ($calibrationError !== null && $calibrationError > $thresholds['maximum_calibration_error']) {
                $reasons[] = 'poor_probability_calibration';
            }
            // Holdout confirms a preselected research champion, never selects one.
            $validationEligible = $reasons === [];
            $holdoutPassed = $holdout['status'] === 'evaluated'
                && ($holdout['coverage'] ?? 0) >= $thresholds['minimum_holdout_coverage']
                && ($holdout['score'] ?? 0) >= $thresholds['minimum_holdout_score'];
            $output['candidates'][$name] = [...$holdout, 'folds' => $folds,
                'walk_forward_mean' => $mean, 'walk_forward_min' => $minimum,
                'walk_forward_coverage' => $coverage,
                'directional_wilson_lower_95' => $task === 'action' ? $wilsonLower : null,
                'calibration' => $calibration, 'calibration_error' => $calibrationError,
                'walk_forward_baseline' => $reference, 'baseline_margin' => $mean - $reference,
                'failed_gates' => $reasons, 'validation_eligible' => $validationEligible,
                'holdout_confirmed' => $holdoutPassed,
                'eligible' => $validationEligible && $holdoutPassed,
                'research_rank_score' => $mean];
            $output['candidates'][$name]['diagnostics']['validation']['qualification'] = [
                'selection_basis' => 'walk_forward_selection_final_holdout_confirmation_only',
                'validation_eligible' => $validationEligible,
                'holdout_confirmed' => $holdoutPassed,
                'failed_gates' => $reasons,
                'thresholds' => ResearchAlgorithmParameters::thresholdDiagnostics($thresholds),
                'metrics' => AlgorithmDiagnostics::metrics([
                    ...$output['candidates'][$name],
                    'evaluated_folds' => count($evaluated),
                    'walk_forward_mean' => $evaluated === [] ? null : $mean,
                    'walk_forward_min' => $evaluated === [] ? null : $minimum,
                    'walk_forward_coverage' => $evaluated === [] ? null : $coverage,
                    'baseline_margin' => $evaluated === [] ? null : $mean - $reference,
                    'directional_wilson_lower_95' => $directional === 0 ? null : $wilsonLower,
                ], [
                    'evaluated_folds' => ['Evaluated folds', 'integer'],
                    'walk_forward_mean' => ['Mean walk-forward score', 'percent'],
                    'walk_forward_min' => ['Minimum walk-forward score', 'percent'],
                    'walk_forward_coverage' => ['Mean walk-forward coverage', 'percent'],
                    'baseline_margin' => ['Walk-forward baseline margin', 'percent'],
                    'calibration_error' => ['Calibration error', 'percent'],
                    ...($task === 'action' ? ['directional_wilson_lower_95' => ['Directional Wilson 95% lower bound', 'percent']] : []),
                ]),
            ];
        }
        $ranked = array_filter($output['candidates'], static fn (array $r): bool => $r['validation_eligible']);
        uasort($ranked, static fn (array $a, array $b): int => ($b['research_rank_score'] <=> $a['research_rank_score'])
            ?: ($b['walk_forward_min'] <=> $a['walk_forward_min']));
        $output['validation_leader'] = array_key_first($ranked);
        $selected = $output['validation_leader'];
        $output['research_leader'] = $selected !== null
            && ($output['candidates'][$selected]['holdout_confirmed'] ?? false) ? $selected : null;
        $output['selection_policy'] = 'walk_forward_selection_final_holdout_confirmation_only';

        return $output;
    }

    /** Baselines are defined using training history alone, never the final holdout. */
    private function baseline(array $train, string $task, array $classes): array
    {
        $labels = array_column($train, $task);
        $counts = array_count_values($labels);
        arsort($counts);
        $majority = array_key_first($counts);
        $n = count($labels);
        $rate = $n ? ($counts[$majority] ?? 0) / $n : 0.0;
        $macro = $rate > 0 ? (2 * $rate / (1 + $rate)) / count($classes) : 0.0;
        $directions = array_filter($counts, static fn ($label): bool => in_array($label, ['buy', 'sell'], true), ARRAY_FILTER_USE_KEY);
        arsort($directions);
        $dominant = array_key_first($directions);
        // Majority-direction prediction precision within the chronological training window.
        $directionalCount = array_sum($directions);

        return ['majority_class' => $majority, 'macro_f1' => $macro,
            'directional_class' => $dominant,
            'directional_precision' => $directionalCount ? ($directions[$dominant] ?? 0) / $directionalCount : 0.0,
            'directional_count' => $directionalCount,
            'reference' => 'training_label_frequency_only'];
    }

    /** Bin confidence against observed fold correctness; descriptive, not leaked to holdout. */
    private function calibration(array $folds): array
    {
        $bins = [];
        foreach ([0, 1, 2, 3, 4] as $bin) {
            $bins[$bin] = ['n' => 0, 'correct' => 0, 'sum_confidence' => 0.0];
        }
        foreach ($folds as $fold) {
            foreach (($fold['trace'] ?? []) as $point) {
                $confidence = max(0.0, min(1.0, (float) ($point['confidence'] ?? 0)));
                $index = min(4, (int) floor($confidence * 5));
                $bins[$index]['n']++;
                $bins[$index]['correct'] += (int) (($point['predicted'] ?? null) === ($point['actual'] ?? null));
                $bins[$index]['sum_confidence'] += $confidence;
            }
        }

        return array_map(static fn ($item) => ['samples' => $item['n'],
            'accuracy' => $item['n'] ? $item['correct'] / $item['n'] : null,
            'mean_confidence' => $item['n'] ? $item['sum_confidence'] / $item['n'] : null], $bins);
    }

    /** Time-safe reference: each fold uses its own previously available labels. */
    private function evaluateBaseline(array $training, array $testing, string $task, array $classes): array
    {
        $counts = array_count_values(array_column($training, $task));
        arsort($counts);
        $majority = array_key_first($counts);
        if ($majority === null || $testing === []) {
            return ['class' => null, 'score' => 0.0, 'samples' => count($testing)];
        }
        if ($task === 'action') {
            // HOLD-only is not an actionable baseline; choose the dominant historical direction.
            $directions = array_intersect_key($counts, array_flip(['buy', 'sell']));
            arsort($directions);
            $class = array_key_first($directions);
            $correct = count(array_filter($testing, static fn (array $r): bool => $r[$task] === $class));
            $score = $class === null ? 0.0 : $correct / count($testing);
        } else {
            $class = $majority;
            $tp = count(array_filter($testing, static fn (array $r): bool => $r[$task] === $class));
            $precision = $tp / count($testing);
            $score = (2 * $precision / (1 + $precision)) / count($classes);
        }

        return ['class' => $class, 'score' => $score, 'samples' => count($testing)];
    }

    /** Expected calibration error over supported out-of-fold observations. */
    private function calibrationError(array $bins): ?float
    {
        $n = array_sum(array_column($bins, 'samples'));
        if ($n === 0) {
            return null;
        }
        $error = 0.0;
        foreach ($bins as $bin) {
            if (! $bin['samples']) {
                continue;
            }
            $error += $bin['samples'] / $n * abs($bin['accuracy'] - $bin['mean_confidence']);
        }

        return $error;
    }

    private function wilsonLower(int $successes, int $count): float
    {
        if ($count === 0) {
            return 0.0;
        }
        $p = $successes / $count;
        $z = 1.959963984540054;
        $d = 1 + $z * $z / $count;

        return max(0.0, ($p + $z * $z / (2 * $count)
            - $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $count)) / $count)) / $d);
    }

    public function evaluateCandidatePublic(array $train, array $test, string $task, array $classes, string $name,
        ?array $settings = null, ?string $policy = null): array
    {
        $definition = AlgorithmRegistry::current()->research($name, $task);
        if ($policy !== null && $policy !== $definition->researchPolicy()) {
            throw new InvalidArgumentException('Research learner policy changed during evaluation.');
        }

        return $this->candidate($train, $test, $task, $classes, $name, $settings);
    }

    private function evaluateCandidate(array $train, array $test, string $task, array $classes,
        string $name, bool $isolate, array $manifest, string $splitHash): array
    {
        $settings = $manifest['settings'];
        $policy = $manifest['policy'];
        $expected = $manifest['parameters_by_split'][$splitHash];
        $failure = static fn (string $reason): array => [
            'status' => 'failed', 'reason' => $reason, 'score' => null, 'coverage' => 0, 'trace' => [],
            'split_sha256' => $splitHash,
        ];
        if (! $isolate) {
            try {
                $result = $this->evaluateCandidatePublic($train, $test, $task, $classes, $name, $settings, $policy);

                return $this->verifyComparisonResult($result, $task, $name, $manifest, $expected, $splitHash);
            } catch (Throwable $error) {
                return $failure('candidate_error: '.get_class($error));
            }
        }
        $file = tempnam(sys_get_temp_dir(), 'tm-candidate-');
        if ($file === false) {
            return $failure('temporary_file_unavailable');
        }
        try {
            chmod($file, 0600);
            $payload = json_encode(compact('train', 'test', 'task', 'classes', 'name', 'settings', 'policy'),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            if (file_put_contents($file, $payload, LOCK_EX) !== strlen($payload)) {
                throw new \RuntimeException('Incomplete candidate input.');
            }
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M',
                base_path('tools/tournament-candidate.php'), $file, hash('sha256', $payload),
            ], base_path(), null, null, 140);
            $process->run();
            if (! $process->isSuccessful()) {
                return $failure('subprocess_failed: '.$process->getExitCode());
            }
            $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($result)) {
                throw new \RuntimeException('Invalid isolated candidate output.');
            }

            return $this->verifyComparisonResult($result, $task, $name, $manifest, $expected, $splitHash);
        } catch (Throwable $error) {
            return $failure('subprocess_error: '.get_class($error));
        } finally {
            @unlink($file);
        }
    }

    private function verifyComparisonResult(array $result, string $target, string $name, array $manifest, array $expected, string $splitHash): array
    {
        $diagnostics = $result['diagnostics'] ?? [];
        if (! isset($result['status']) || ($diagnostics['learner_policy'] ?? null) !== $manifest['policy']
            || ($diagnostics['shadow_format'] ?? null) !== $manifest['shadow_format']
            || ($diagnostics['evaluator_version'] ?? null) !== $manifest['evaluator_version']
            || ($diagnostics['rubix_version'] ?? null) !== $manifest['rubix_version']
            || ($diagnostics['algorithm'] ?? null) !== $name || ($diagnostics['target'] ?? null) !== $target
            || ComparisonDigest::hash($diagnostics['parameters'] ?? []) !== ComparisonDigest::hash($expected)) {
            throw new \RuntimeException('Candidate result differs from frozen learner policy or parameters.');
        }

        return [...$result, 'split_sha256' => $splitHash];
    }

    private function candidate(array $train, array $test, string $task, array $classes, string $name, ?array $settings = null): array
    {
        $start = hrtime(true);
        $peakBefore = memory_get_peak_usage(true);
        $definition = AlgorithmRegistry::current()->research($name, $task);
        $settings ??= $definition->researchSettings((array) config('intelligence', []));
        $parameters = $definition->parameters(count($train), $settings);
        $describe = static fn (array $result, array $statistics = []): array => [
            ...$result,
            'diagnostics' => [
                ...AlgorithmDiagnostics::snapshot($name, $task, 'research', 'recorded', $parameters,
                    ['strategy' => 'fixed_parameters', 'ranges' => []],
                    AlgorithmDiagnostics::researchValidation($task, $result), $statistics),
                'learner_policy' => $definition->researchPolicy(), 'shadow_format' => $definition->shadowFormat(),
                'evaluator_version' => self::VERSION, 'rubix_version' => InstalledVersions::getPrettyVersion('rubix/ml'),
            ],
        ];
        try {
            if (count($train) < 20 || count($test) < 5 ||
                count(array_unique(array_column($train, $task))) < 2) {
                return $describe(['status' => 'insufficient_history', 'score' => null, 'coverage' => 0, 'trace' => []]);
            }
            $training = array_map(static fn (array $row): array => [
                'vector' => $row['vector'],
                'feature_weights' => $row['feature_weights'] === [] ? array_fill(0, count($row['vector']), 1.0) : $row['feature_weights'],
                'decision_at_ms' => $row['decision_at_ms'],
                'label_available_at_ms' => $row[$task === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms'],
                'label' => $row[$task],
            ], $train);
            $model = $definition->fit($training, $task, $settings);
            unset($training);
            $fitMs = round((hrtime(true) - $start) / 1_000_000, 1);
            $inferenceStarted = hrtime(true);
            $confusion = array_fill_keys($classes, array_fill_keys($classes, 0));
            $trace = [];
            $supported = 0;
            $correct = 0;
            $directional = 0;
            $directionalCorrect = 0;
            $validPredictions = 0;
            foreach (array_chunk($test, 50) as $batch) {
                $probs = $definition->probabilities($model, $batch, $task, $settings);
                foreach ($batch as $i => $row) {
                    $scores = $probs[$i] ?? [];
                    arsort($scores);
                    $prediction = array_key_first($scores);
                    $confidence = (float) (reset($scores) ?: 0);
                    $accepted = in_array($prediction, $classes, true) && $confidence >= ResearchAlgorithmParameters::MINIMUM_PREDICTION_PROBABILITY;
                    $validPredictions++;
                    if ($accepted) {
                        $supported++;
                        $confusion[$row[$task]][$prediction]++;
                        $correct += (int) ($prediction === $row[$task]);
                        if ($task === 'action' && $prediction !== 'hodl') {
                            $directional++;
                            $directionalCorrect += (int) ($prediction === $row[$task]);
                        }
                    }
                    $trace[] = ['decision_at_ms' => $row['decision_at_ms'],
                        'actual' => $row[$task], 'predicted' => $prediction,
                        'confidence' => $confidence, 'supported' => $accepted,
                        'reason' => $accepted ? 'supported' : 'weak_consensus'];
                    if (count($trace) > 180) {
                        array_shift($trace);
                    }
                }
            }
            $inferenceMs = round((hrtime(true) - $inferenceStarted) / 1_000_000, 1);
            $f1 = [];
            foreach ($classes as $class) {
                $tp = $confusion[$class][$class];
                $actual = array_sum($confusion[$class]);
                $predicted = array_sum(array_column($confusion, $class));
                $precision = $predicted ? $tp / $predicted : 0.0;
                $recall = $actual ? $tp / $actual : 0.0;
                $f1[] = $precision + $recall > 0 ? 2 * $precision * $recall / ($precision + $recall) : 0.0;
            }
            $macroF1 = array_sum($f1) / count($f1);
            $directionalPrecision = $directional ? $directionalCorrect / $directional : 0.0;
            $coverage = $validPredictions ? $supported / $validPredictions : 0.0;
            $score = $task === 'outcome' ? $macroF1 : $directionalPrecision;

            $result = ['status' => 'evaluated', 'score' => $score, 'macro_f1' => $macroF1,
                'directional_precision' => $task === 'action' ? $directionalPrecision : null,
                'directional_predictions' => $directional, 'directional_correct' => $directionalCorrect,
                'coverage' => $coverage,
                'correct' => $correct, 'supported' => $supported, 'holdout_rows' => count($test),
                'confusion' => $confusion, 'trace' => $trace,
                'elapsed_ms' => round((hrtime(true) - $start) / 1_000_000, 1),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
                'memory_peak_before_mb' => round($peakBefore / 1048576, 1)];

            return $describe($result, [
                ...AlgorithmDiagnostics::metrics($result, [
                    'elapsed_ms' => ['Total evaluation time', 'milliseconds'],
                    'peak_memory_mb' => ['Process peak memory', 'megabytes'],
                ]),
                'setup_and_fit_ms' => AlgorithmDiagnostics::metric('Setup and fit time', 'milliseconds', $fitMs),
                'prediction_ms' => AlgorithmDiagnostics::metric('Evaluation prediction time', 'milliseconds', $inferenceMs),
                ...ResearchAlgorithmParameters::measuredStatistics($definition, $model),
            ]);
        } catch (Throwable $error) {
            return $describe(['status' => 'failed', 'reason' => get_class($error).': '.$error->getMessage(),
                'score' => null, 'coverage' => 0, 'trace' => [],
                'elapsed_ms' => round((hrtime(true) - $start) / 1_000_000, 1)]);
        }
    }
}
