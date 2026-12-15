<?php

namespace App\Domain\Intelligence;

use Composer\InstalledVersions;
use RuntimeException;
use Throwable;

final class FairCandidateEvaluator
{
    private const MIN_TRAIN_ROWS = 20;

    private const MIN_TEST_ROWS = 5;

    /** Keep dispatch and isolated evaluation on exactly the same history requirements. */
    public static function historyProblem(array $train, array $test, string $target): ?string
    {
        if (count($train) < self::MIN_TRAIN_ROWS) {
            return count($train).' training '.(count($train) === 1 ? 'row' : 'rows').', need '.self::MIN_TRAIN_ROWS;
        }
        if (count($test) < self::MIN_TEST_ROWS) {
            return count($test).' test '.(count($test) === 1 ? 'row' : 'rows').', need '.self::MIN_TEST_ROWS;
        }
        if (count(array_unique(array_column($train, $target))) < 2) {
            return 'fewer than two distinct training labels';
        }

        return null;
    }

    public static function runtime(): array
    {
        return [
            'php' => PHP_VERSION, 'architecture_bits' => PHP_INT_SIZE * 8,
            'rubix' => InstalledVersions::getPrettyVersion('rubix/ml'),
            'tensor' => InstalledVersions::getPrettyVersion('rubix/tensor'),
            'tensor_backend' => extension_loaded('tensor') ? 'native' : 'php',
            'tensor_extension_version' => extension_loaded('tensor') ? phpversion('tensor') : null,
        ];
    }

    /** This entrypoint is invoked in a fresh, bounded subprocess in real runs. */
    public function evaluate(array $input): array
    {
        $target = $input['target'];
        $classes = TournamentComparison::TARGETS[$target] ?? throw new RuntimeException('Unknown research target.');
        $train = $input['train'];
        $test = $input['test'];
        $settings = $input['settings'];
        $definition = AlgorithmRegistry::current()->research($input['algorithm'], $target);
        $parameters = $definition->parameters(count($train), $settings);
        if ($input['version'] !== FairResearchTournament::VERSION || $input['policy'] !== $definition->researchPolicy()
            || ComparisonDigest::hash(self::runtime()) !== ComparisonDigest::hash($input['runtime'])
            || ComparisonDigest::hash($parameters) !== ComparisonDigest::hash($input['parameters'])) {
            throw new RuntimeException('Candidate implementation or runtime differs from frozen evaluation.');
        }
        $meta = ['algorithm' => $definition->id(), 'target' => $target, 'split_sha256' => $input['split_sha256'],
            'variant_id' => $input['variant_id'], 'seed' => $input['seed'], 'parameters' => $parameters,
            'input_sha256' => ComparisonDigest::hash($input), 'runtime' => self::runtime()];
        if ($definition->id() === 'neural_network' && extension_loaded('tensor')) {
            return [...$meta, 'status' => 'unavailable', 'reason' => 'native_tensor_seed_not_verified', 'score' => null];
        }
        if (self::historyProblem($train, $test, $target) !== null) {
            return [...$meta, 'status' => 'insufficient_history', 'reason' => 'insufficient_training_or_test_rows', 'score' => null];
        }

        // Check chronology again at the isolated boundary; final holdout rows
        // never enter fit, even through a malformed caller payload.
        $timeKey = $target === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms';
        $cutoff = min($test[0]['decision_at_ms'], $input['balance_from_ms'] ?? PHP_INT_MAX);
        foreach ($train as $row) {
            if ($row['decision_at_ms'] >= $cutoff || ! is_int($row[$timeKey] ?? null) || $row[$timeKey] >= $cutoff
                || ! in_array($row[$target], $classes, true)) {
                throw new RuntimeException('Candidate training crosses the frozen evaluation cutoff.');
            }
        }
        $start = hrtime(true);
        try {
            mt_srand($input['seed'], MT_RAND_MT19937);
            $training = array_map(static fn (array $row): array => [
                'vector' => $row['vector'],
                'feature_weights' => $row['feature_weights'] ?: array_fill(0, count($row['vector']), 1.0),
                'decision_at_ms' => $row['decision_at_ms'], 'label_available_at_ms' => $row[$timeKey], 'label' => $row[$target],
            ], $train);
            $state = $definition->fit($training, $target, $settings);
            unset($training);
            $fit = null;
            if ($input['retain_fitted_state'] ?? false) {
                $fit = EvaluatedResearchFit::freeze($state, $input);
                // Score the rehydrated bytes that will actually be retained.
                $state = EvaluatedResearchFit::decode($fit)['state'];
            }
            $fitMs = (hrtime(true) - $start) / 1e6;
            $observations = [];
            $predictAt = hrtime(true);
            // Test labels and their availability are deliberately absent from
            // learner input. The common scorer alone sees ground truth.
            foreach (array_chunk($test, 50) as $batch) {
                $queries = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['vector', 'feature_weights', 'decision_at_ms'])), $batch);
                $probs = $definition->probabilities($state, $queries, $target, $settings);
                if (! array_is_list($probs) || count($probs) !== count($batch)) {
                    throw new RuntimeException('Learner did not return exactly one distribution per observation.');
                }
                foreach ($batch as $i => $row) {
                    $observations[] = FairTournamentMetrics::observation($row, $target, $classes, $probs[$i], $input['minimum_probability']);
                }
            }
            $actions = null;
            if (isset($input['balance_times'])) {
                $signals = array_column($observations, 'predicted', 'decision_at_ms');
                foreach (array_chunk($input['balance_queries'], 50) as $queries) {
                    $probabilities = $definition->probabilities($state, $queries, $target, $settings);
                    if (! array_is_list($probabilities) || count($probabilities) !== count($queries)) {
                        throw new RuntimeException('Incomplete balance predictions.');
                    }
                    foreach ($queries as $i => $row) {
                        $signals[$row['decision_at_ms']] = FairTournamentMetrics::prediction($classes, $probabilities[$i], $input['minimum_probability'])['predicted'];
                    }
                }
                $actions = '';
                foreach ($input['balance_times'] as $time) {
                    if (! array_key_exists($time, $signals) || $time < $cutoff) {
                        throw new RuntimeException('Missing or premature balance prediction.');
                    }
                    $actions .= match ($signals[$time]) {
                        'buy' => 'B', 'sell' => 'S', 'hodl' => 'H', null => '-',
                    };
                }
            }
            $predictionMs = (hrtime(true) - $predictAt) / 1e6;
            $metrics = FairTournamentMetrics::summarize($observations, $target, $classes);
            $stats = ResearchAlgorithmParameters::measuredStatistics($definition, $state);

            return [...$meta, ...$metrics, 'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 1),
                'fit_ms' => round($fitMs, 1), 'prediction_ms' => round($predictionMs, 1),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
                'statistics' => $stats,
                ...($actions !== null ? ['balance_actions' => $actions] : []),
                ...($input['retain_observations'] ? ['observations' => $observations] : []),
                ...($fit !== null ? ['fitted_artifact' => $fit] : []),
            ];
        } catch (Throwable $error) {
            return [...$meta, 'status' => 'failed', 'reason' => $error::class.': '.$error->getMessage(), 'score' => null,
                'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 1)];
        }
    }
}
