<?php

namespace App\Domain\Intelligence;

use Rubix\ML\Classifiers\ClassificationTree;
use Rubix\ML\Classifiers\RandomForest;

final class RandomForestDefinition extends RubixResearchDefinition
{
    public function id(): string
    {
        return 'random_forest';
    }

    public function label(): string
    {
        return 'Random Forest';
    }

    public function researchPolicy(): string
    {
        return 'rubix-random-forest-fixed-v1';
    }

    protected function estimator(): RandomForest
    {
        return new RandomForest(new ClassificationTree(ResearchAlgorithmParameters::TREE_HEIGHT, ResearchAlgorithmParameters::TREE_LEAF_SIZE),
            ResearchAlgorithmParameters::FOREST_TREES, ResearchAlgorithmParameters::FOREST_RATIO, false);
    }

    protected function estimatorClass(): string
    {
        return RandomForest::class;
    }

    public function parameters(int $trainingRows, array $settings = []): array
    {
        $parameter = AlgorithmDiagnostics::parameter(...);

        return [
            ...$this->treeParameters(),
            'trees' => $parameter('Number of trees', 'integer', ResearchAlgorithmParameters::FOREST_TREES, 'fixed', ['min' => 1]),
            'subsample_ratio' => $parameter('Bootstrap sample ratio', 'percent', ResearchAlgorithmParameters::FOREST_RATIO, 'fixed', ['min_exclusive' => 0, 'max' => 1]),
            'balanced_sampling' => $parameter('Balanced sampling', 'boolean', false, 'fixed'),
        ];
    }

    public function statistics(array $state): array
    {
        return ['feature_importances' => ['label' => 'Feature importance (schema order)', 'format' => 'number_list',
            'value' => array_map(static fn ($v): ?float => is_finite((float) $v) ? (float) $v : null, $this->fitted($state)->featureImportances())]];
    }
}
