<?php

namespace App\Domain\Intelligence;

/** Reporting policy specific to the current weighted-neighbor learner. */
final class KnnDiagnostics
{
    public static function parameters(array $settings, ?int $k, string $mode, bool $includeTuning = true): array
    {
        $parameter = AlgorithmDiagnostics::parameter(...);
        $parameters = [
            'k' => $parameter('K (neighbors)', 'integer', $k, $mode, ['min' => 1]),
            'distance_metric' => $parameter('Distance metric', 'text', 'Reliability-weighted normalized RMS', 'fixed'),
            'neighbor_weighting' => $parameter('Neighbor weighting', 'text', '1 / (1 + distance)', 'fixed'),
            'max_distance' => $parameter('Maximum distance', 'number', $settings['max_distance'] ?? null, 'configured', ['default' => 0.25, 'min_exclusive' => 0, 'max' => 1]),
            'min_effective_neighbors' => $parameter('Minimum effective neighbors', 'number', $settings['min_effective_neighbors'] ?? null, 'configured', ['default' => 3.0, 'min' => 1]),
            'min_confidence' => $parameter('Minimum confidence', 'percent', $settings['min_confidence'] ?? null, 'configured', ['default' => 0.6, 'min' => 0.5, 'max' => 1]),
        ];
        if ($includeTuning) {
            $parameters['k_cap'] = $parameter('K search cap', 'integer', $settings['k_cap'] ?? null, 'configured', ['default' => 65, 'min' => 1]);
        }

        return $parameters;
    }

    public static function training(string $target, array $automatic, array $settings, string $source = 'recorded', array $statistics = [], bool $knownPolicy = true): array
    {
        $selection = $automatic['selection'] ?? [];
        $holdout = $automatic['holdout'] ?? [];
        $k = array_key_exists('k', $automatic) ? $automatic['k'] : ($selection['k'] ?? null);
        $parameters = self::parameters($settings, is_int($k) ? $k : null, 'tuned');
        if (! $knownPolicy) {
            // A historic report may predate the current distance and voting policy.
            $parameters['distance_metric']['value'] = null;
            $parameters['neighbor_weighting']['value'] = null;
        }
        $range = [
            'min' => $selection['k_min'] ?? null,
            'max' => $selection['k_max'] ?? null,
            'step' => 1,
        ];
        $outcome = $settings['outcome'] ?? [];
        $thresholdDefinitions = $target === 'outcome' ? [
            'min_supported_predictions' => ['Minimum supported predictions', 'integer'],
            'min_macro_f1' => ['Minimum supported Macro F1', 'percent'],
            'min_baseline_improvement' => ['Minimum baseline improvement', 'percent'],
            'min_coverage' => ['Minimum supported coverage', 'percent'],
        ] : [
            'min_directional_opportunities' => ['Minimum historical BUY/SELL opportunities', 'integer'],
            'min_directional_predictions' => ['Minimum supported BUY/SELL predictions', 'integer'],
            'min_semantic_precision' => ['Minimum directional precision', 'percent'],
            'min_directional_wilson_lower' => ['Minimum Wilson lower bound', 'percent'],
            'min_directional_baseline_lift' => ['Minimum baseline lift', 'percent'],
            'max_contradiction_rate' => ['Maximum opposite-pivot disagreement', 'percent'],
        ];
        $thresholds = [
            'min_validation_rows' => AlgorithmDiagnostics::metric('Minimum validation rows', 'integer', $settings['min_validation_rows'] ?? null),
            ...AlgorithmDiagnostics::metrics($target === 'outcome' ? $outcome : $settings, $thresholdDefinitions),
        ];
        $metrics = AlgorithmDiagnostics::metrics($holdout, [
            'evaluated' => ['Evaluation rows', 'integer'],
            'supported' => ['Supported predictions', 'integer'],
            'abstained' => ['Abstentions', 'integer'],
            ...($target === 'outcome' ? [
                'supported_macro_f1' => ['Supported Macro F1', 'percent'],
                'coverage' => ['Supported prediction coverage', 'percent'],
                'supported_accuracy' => ['Supported accuracy', 'percent'],
            ] : [
                'directional' => ['BUY/SELL predictions', 'integer'],
                'semantic_precision' => ['Directional precision', 'percent'],
                'coverage' => ['BUY/SELL prediction coverage', 'percent'],
                'supported_holds' => ['Supported HOLD predictions', 'integer'],
                'contradiction_rate' => ['Opposite-pivot disagreement', 'percent'],
            ]),
            'mean_confidence' => ['Mean confidence', 'percent'],
        ]);
        if ($target === 'outcome') {
            $metrics['supported_macro_f1'] = AlgorithmDiagnostics::metric('Supported Macro F1', 'percent', $holdout['supported_macro_f1'] ?? $holdout['macro_f1'] ?? null);
            $metrics['supported_accuracy'] = AlgorithmDiagnostics::metric('Supported accuracy', 'percent', $holdout['supported_accuracy'] ?? $holdout['accuracy'] ?? null);
            $metrics['baseline_improvement'] = AlgorithmDiagnostics::metric('Improvement over baseline', 'percent', $holdout['baseline']['improvement'] ?? null);
        } else {
            $metrics['directional_wilson_lower_95'] = AlgorithmDiagnostics::metric('Directional Wilson 95% lower bound', 'percent', $holdout['directional_wilson_95']['lower'] ?? null);
            $metrics['required_directional_wilson_lower'] = AlgorithmDiagnostics::metric('Required Wilson lower bound', 'percent', $holdout['required_directional_wilson_lower'] ?? null);
        }

        return AlgorithmDiagnostics::snapshot('weighted_knn', $target, 'production', $source, $parameters, [
            'strategy' => $knownPolicy ? 'exhaustive_chronological_k_search' : null,
            'policy' => $selection['selection'] ?? null,
            'ranges' => ['k' => $range],
            'candidates_considered' => isset($selection['candidates']) ? count($selection['candidates']) : null,
            'candidates_evaluated' => isset($selection['candidates']) ? count(array_filter($selection['candidates'],
                static fn (array $candidate): bool => ($candidate['evaluated'] ?? 0) > 0)) : null,
            'folds' => isset($selection['folds']) ? count($selection['folds']) : null,
            'reason' => $selection['reason'] ?? null,
        ], [
            'status' => $automatic['status'] ?? null,
            'reason' => $automatic['reason'] ?? null,
            'basis' => $target === 'outcome' ? 'five_class_forward_outcome' : 'finalized_historical_action_labels',
            'primary_metric' => $target === 'outcome' ? 'supported_macro_f1' : 'semantic_precision',
            'metrics' => $metrics,
            'thresholds' => $thresholds,
            'gates' => $holdout['gates'] ?? [],
            'failed_gates' => $holdout['failed_gates'] ?? [],
            'holdout_eligible' => $holdout['eligible'] ?? null,
        ], AlgorithmDiagnostics::metrics($statistics, [
            'training_rows' => ['Training rows', 'integer'],
            'holdout_rows' => ['Holdout rows', 'integer'],
            'training_ms' => ['Training and validation time', 'milliseconds'],
        ]));
    }

    public static function prediction(array $model, string $target, array $prediction): array
    {
        // Only the automatic component; never label combined human or context votes as KNN evidence.
        $k = $model[$target]['algorithmic']['k'] ?? null;

        return [
            'version' => AlgorithmDiagnostics::VERSION,
            'algorithm' => 'weighted_knn',
            'target' => $target,
            'source' => 'algorithmic',
            'k' => $k,
            'reason' => $prediction['reason'] ?? null,
            'metrics' => array_intersect_key($prediction, array_flip([
                'neighbors', 'effective_neighbors', 'similarity', 'confidence',
            ])),
        ];
    }
}
