<?php

namespace App\Domain\Intelligence;

/** Small presentation-ready snapshots; never include estimators, knowledge rows or evaluation traces. */
final class AlgorithmDiagnostics
{
    public const VERSION = 'algorithm-diagnostics-v1';

    public static function label(string $algorithm): string
    {
        return match ($algorithm) {
            'weighted_knn' => 'Weighted KNN',
            'decision_tree' => 'Classification Tree',
            'random_forest' => 'Random Forest',
            'neural_network' => 'Multilayer Perceptron',
            default => 'Unknown algorithm',
        };
    }

    public static function parameter(string $label, string $type, mixed $value, string $mode, array $extra = []): array
    {
        return ['label' => $label, 'type' => $type, 'value' => $value, 'mode' => $mode, ...$extra];
    }

    /** Metrics retain distinct keys when their denominators or meanings differ. */
    public static function metric(string $label, string $format, mixed $value): array
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
            $value = null;
        }

        return ['label' => $label, 'format' => $format, 'value' => $value];
    }

    public static function metrics(array $values, array $definitions): array
    {
        $metrics = [];
        foreach ($definitions as $key => [$label, $format]) {
            $metrics[$key] = self::metric($label, $format, $values[$key] ?? null);
        }

        return $metrics;
    }

    public static function snapshot(string $algorithm, string $target, string $family, string $source,
        array $parameters, array $optimization, array $validation, array $statistics = []): array
    {
        return [
            'version' => self::VERSION,
            'algorithm' => $algorithm,
            'label' => self::label($algorithm),
            'target' => $target,
            'family' => $family,
            'source' => $source,
            'parameters' => $parameters,
            'optimization' => $optimization,
            'validation' => $validation,
            'statistics' => $statistics,
        ];
    }

    /** Legacy reports can be described using only their persisted settings and evidence. */
    public static function production(array $report, string $target): array
    {
        $automatic = $report[$target]['algorithmic'] ?? [];
        $algorithm = $automatic['algorithm'] ?? null;
        if ($algorithm !== null && ! is_string($algorithm)) {
            $algorithm = 'unknown';
        }
        $legacyKey = $target === 'outcome' ? 'k' : 'action_k';
        if ($algorithm === null) {
            // No learner should be invented for a missing report/target.
            $algorithm = $automatic !== [] || array_key_exists($legacyKey, $report) ? 'weighted_knn' : 'unknown';
        }
        $saved = $automatic['diagnostics'] ?? null;
        if (is_array($saved) && ($saved['version'] ?? null) === self::VERSION
            && ($saved['algorithm'] ?? null) === $algorithm && ($saved['target'] ?? null) === $target
            && ($saved['family'] ?? null) === 'production') {
            return $saved;
        }
        if ($algorithm !== 'weighted_knn') {
            return self::snapshot($algorithm, $target, 'production', 'unrecorded', [],
                ['strategy' => null], ['status' => $automatic['status'] ?? null]);
        }

        $selection = $automatic['selection'] ?? $report[$target === 'outcome' ? 'selection' : 'action_selection'] ?? [];

        return KnnDiagnostics::training($target, [
            'k' => array_key_exists('k', $automatic) ? $automatic['k'] : ($report[$legacyKey] ?? $selection['k'] ?? null),
            'selection' => $selection,
            'holdout' => $automatic['holdout'] ?? $report[$target === 'outcome' ? 'holdout' : 'action_holdout'] ?? [],
            'status' => $automatic['status'] ?? null,
            'reason' => $automatic['reason'] ?? null,
        ], $automatic['settings'] ?? $report['settings'] ?? [], 'legacy_report', [
            'training_rows' => $report['training_data'][$target.'_tuning_rows'] ?? null,
            'holdout_rows' => $report['training_data'][$target.'_holdout_rows'] ?? null,
            'training_ms' => $report['build_performance']['stages'][$target === 'outcome' ? 'knn_tuning_ms' : 'action_knn_ms'] ?? null,
        ], ($report['validation_version'] ?? null) === IntelligenceTrainer::VERSION);
    }

    /** Old research reports contain scores but not necessarily the learner settings. */
    public static function research(array $candidate, string $algorithm, string $target, string $source = 'legacy_report'): array
    {
        $saved = $candidate['diagnostics'] ?? null;
        if (is_array($saved) && ($saved['version'] ?? null) === self::VERSION
            && ($saved['algorithm'] ?? null) === $algorithm && ($saved['target'] ?? null) === $target
            && ($saved['family'] ?? null) === 'research') {
            return $saved;
        }

        return self::snapshot($algorithm, $target, 'research', $source, [],
            ['strategy' => null], self::researchValidation($target, $candidate), self::metrics($candidate, [
                'elapsed_ms' => ['Total evaluation time', 'milliseconds'],
                'peak_memory_mb' => ['Process peak memory', 'megabytes'],
            ]));
    }

    public static function researchValidation(string $target, array $result): array
    {
        return [
            'status' => $result['status'] ?? null,
            'reason' => $result['reason'] ?? null,
            'basis' => 'chronological_research_evaluation',
            'primary_metric' => $target === 'outcome' ? 'macro_f1' : 'directional_precision',
            'metrics' => self::metrics(($result['status'] ?? null) === 'evaluated' ? $result : [], [
                'holdout_rows' => ['Evaluation rows', 'integer'],
                'supported' => ['Supported predictions', 'integer'],
                'coverage' => ['Supported prediction coverage', 'percent'],
                'macro_f1' => ['Macro F1 (supported predictions)', 'percent'],
                ...($target === 'action' ? [
                    'directional_predictions' => ['BUY/SELL predictions', 'integer'],
                    'directional_correct' => ['Correct BUY/SELL predictions', 'integer'],
                    'directional_precision' => ['Directional precision', 'percent'],
                ] : []),
            ]),
        ];
    }
}
