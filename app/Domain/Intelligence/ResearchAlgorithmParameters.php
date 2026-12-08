<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;
use Rubix\ML\Classifiers\ClassificationTree;
use Rubix\ML\Classifiers\MultilayerPerceptron;
use Rubix\ML\Classifiers\RandomForest;
use Rubix\ML\Graph\Nodes\Outcome;
use Rubix\ML\NeuralNet\ActivationFunctions\ReLU;
use Rubix\ML\NeuralNet\Layers\Activation;
use Rubix\ML\NeuralNet\Layers\Dense;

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

    public static function estimator(string $algorithm): ClassificationTree|RandomForest|MultilayerPerceptron|null
    {
        return match ($algorithm) {
            'weighted_knn' => null,
            'decision_tree' => new ClassificationTree(self::TREE_HEIGHT, self::TREE_LEAF_SIZE),
            'random_forest' => new RandomForest(new ClassificationTree(self::TREE_HEIGHT, self::TREE_LEAF_SIZE), self::FOREST_TREES, self::FOREST_RATIO, false),
            'neural_network' => new MultilayerPerceptron(
                [new Dense(self::HIDDEN_UNITS[0]), new Activation(new ReLU), new Dense(self::HIDDEN_UNITS[1]), new Activation(new ReLU)],
                batchSize: self::BATCH_SIZE, epochs: self::EPOCHS, window: self::WINDOW),
            default => throw new InvalidArgumentException('Unknown research learner.'),
        };
    }

    public static function parameters(string $algorithm, int $trainingRows, array $knnSettings = []): array
    {
        $parameter = AlgorithmDiagnostics::parameter(...);
        $tree = [
            'max_height' => $parameter('Maximum tree height', 'integer', self::TREE_HEIGHT, 'fixed', ['min' => 1]),
            'max_leaf_size' => $parameter('Maximum leaf sample size', 'integer', self::TREE_LEAF_SIZE, 'fixed', ['min' => 1]),
            'split_criterion' => $parameter('Split criterion', 'text', 'Gini impurity', 'fixed'),
        ];

        return match ($algorithm) {
            'weighted_knn' => [
                ...KnnDiagnostics::parameters($knnSettings, $trainingRows > 0 ? self::k($trainingRows) : null, 'fixed', false),
                'k' => $parameter('K (neighbors)', 'integer', $trainingRows > 0 ? self::k($trainingRows) : null, 'fixed', ['default' => self::K, 'min' => 1]),
            ],
            'decision_tree' => $tree,
            'random_forest' => [
                ...$tree,
                'trees' => $parameter('Number of trees', 'integer', self::FOREST_TREES, 'fixed', ['min' => 1]),
                'subsample_ratio' => $parameter('Bootstrap sample ratio', 'percent', self::FOREST_RATIO, 'fixed', ['min_exclusive' => 0, 'max' => 1]),
                'balanced_sampling' => $parameter('Balanced sampling', 'boolean', false, 'fixed'),
            ],
            'neural_network' => [
                'hidden_units' => $parameter('Hidden layer units', 'integer_list', self::HIDDEN_UNITS, 'fixed'),
                'activation' => $parameter('Hidden activation', 'text', 'ReLU', 'fixed'),
                'batch_size' => $parameter('Batch size', 'integer', self::BATCH_SIZE, 'fixed', ['min' => 1]),
                'epochs' => $parameter('Maximum epochs', 'integer', self::EPOCHS, 'fixed', ['min' => 1]),
                'window' => $parameter('Early stopping window', 'integer', self::WINDOW, 'fixed', ['min' => 0]),
            ],
            default => throw new InvalidArgumentException('Unknown research learner.'),
        };
    }

    /** Optional model statistics are measured from the trained learner, not guessed from its limits. */
    public static function statistics(ClassificationTree|RandomForest|MultilayerPerceptron|null $model): array
    {
        if ($model instanceof ClassificationTree) {
            $leaves = 0;
            foreach ($model as $node) {
                $leaves += (int) ($node instanceof Outcome);
            }

            return ['leaf_count' => AlgorithmDiagnostics::metric('Observed leaf count', 'integer', $leaves),
                'tree_height' => AlgorithmDiagnostics::metric('Observed tree height', 'integer', $model->height()),
                'tree_balance' => AlgorithmDiagnostics::metric('Tree balance', 'integer', $model->balance())];
        }
        if ($model instanceof RandomForest) {
            // Indexes refer to the saved feature schema order, not to feature names inferred from data.
            return ['feature_importances' => ['label' => 'Feature importance (schema order)', 'format' => 'number_list',
                'value' => array_map(static fn ($v): ?float => is_finite((float) $v) ? (float) $v : null, $model->featureImportances())]];
        }
        if ($model instanceof MultilayerPerceptron) {
            $losses = $model->losses() ?? [];

            return [
                'recorded_epochs' => AlgorithmDiagnostics::metric('Recorded training epochs', 'integer', count($losses)),
                'last_recorded_loss' => AlgorithmDiagnostics::metric('Last recorded training loss', 'number', $losses === [] ? null : end($losses)),
            ];
        }

        return [];
    }

    /** Diagnostics are observational; a missing optional statistic must not invalidate an evaluation. */
    public static function measuredStatistics(ClassificationTree|RandomForest|MultilayerPerceptron|null $model): array
    {
        try {
            return self::statistics($model);
        } catch (\Throwable) {
            return [];
        }
    }
}
