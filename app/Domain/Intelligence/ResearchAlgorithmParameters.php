<?php

namespace App\Domain\Intelligence;

final class ResearchAlgorithmParameters
{
    public const K = 9;

    public const TREE_HEIGHT = 8;

    public const TREE_LEAF_SIZE = 6;

    public const FOREST_TREES = 12;

    public const FOREST_RATIO = 0.7;

    public const HIDDEN_UNITS = [12, 8];

    public const BATCH_SIZE = 32;

    public const EPOCHS = 12;

    public const WINDOW = 3;

    public const MINIMUM_PREDICTION_PROBABILITY = 0.60;

    public static function validationThresholds(string $target): array
    {
        return [
            'minimum_folds' => 3,
            'minimum_mean_score' => $target === 'outcome' ? 0.25 : 0.55,
            'minimum_fold_score' => $target === 'outcome' ? 0.15 : 0.45,
            'minimum_coverage' => 0.10,
            ...($target === 'action' ? [
                'minimum_directional_predictions' => 5,
                'minimum_directional_wilson_lower_95' => 0.45,
            ] : []),
            'minimum_baseline_margin_exclusive' => 0.01,
            'maximum_calibration_error' => 0.30,
            'minimum_holdout_score' => $target === 'outcome' ? 0.15 : 0.45,
            'minimum_holdout_coverage' => 0.10,
            'minimum_prediction_probability' => self::MINIMUM_PREDICTION_PROBABILITY,
        ];
    }

    /** New fair comparisons only; historical/legacy manifests keep their own gates. */
    public static function relativeThresholds(string $target): array
    {
        $thresholds = self::validationThresholds($target);
        unset($thresholds['minimum_mean_score'], $thresholds['minimum_fold_score'],
            $thresholds['minimum_holdout_score'], $thresholds['minimum_baseline_margin_exclusive']);

        return [...$thresholds, 'quality_policy' => RelativePrimaryQuality::VERSION];
    }

    public static function thresholdDiagnostics(array $thresholds): array
    {
        $definitions = [
            'minimum_folds' => ['Required walk-forward folds', 'integer'],
            'minimum_mean_score' => ['Minimum mean score', 'percent'],
            'minimum_fold_score' => ['Minimum fold score', 'percent'],
            'minimum_coverage' => ['Minimum walk-forward coverage', 'percent'],
            'minimum_directional_predictions' => ['Minimum BUY/SELL predictions', 'integer'],
            'minimum_directional_wilson_lower_95' => ['Minimum directional Wilson lower bound', 'percent'],
            'minimum_baseline_margin_exclusive' => ['Required baseline improvement (exclusive)', 'percent'],
            'maximum_calibration_error' => ['Maximum calibration error', 'percent'],
            'minimum_holdout_score' => ['Minimum holdout score', 'percent'],
            'minimum_holdout_coverage' => ['Minimum holdout coverage', 'percent'],
            'minimum_prediction_probability' => ['Minimum accepted class probability', 'percent'],
        ];

        return AlgorithmDiagnostics::metrics($thresholds, array_intersect_key($definitions, $thresholds));
    }

    public static function k(int $trainingRows): int
    {
        return min(self::K, $trainingRows);
    }

    public static function parameters(string $algorithm, int $trainingRows, array $knnSettings = []): array
    {
        $definition = AlgorithmRegistry::current()->get($algorithm);
        if (! $definition instanceof ResearchLearnerDefinition) {
            throw new \InvalidArgumentException('Unknown research learner.');
        }

        return $definition->parameters($trainingRows, $knnSettings);
    }

    /** Optional statistics must not invalidate an otherwise valid evaluation. */
    public static function measuredStatistics(ResearchLearnerDefinition $definition, array $state): array
    {
        try {
            return $definition->statistics($state);
        } catch (\Throwable) {
            return [];
        }
    }
}
