<?php

namespace App\Domain\Intelligence;

use Rubix\ML\Classifiers\ClassificationTree;
use Rubix\ML\Graph\Nodes\Outcome;

final class DecisionTreeDefinition extends RubixResearchDefinition
{
    public function id(): string
    {
        return 'decision_tree';
    }

    public function label(): string
    {
        return 'Classification Tree';
    }

    public function researchPolicy(): string
    {
        return 'rubix-classification-tree-fixed-v1';
    }

    protected function estimator(): ClassificationTree
    {
        return new ClassificationTree(ResearchAlgorithmParameters::TREE_HEIGHT, ResearchAlgorithmParameters::TREE_LEAF_SIZE);
    }

    protected function estimatorClass(): string
    {
        return ClassificationTree::class;
    }

    public function parameters(int $trainingRows, array $settings = []): array
    {
        return $this->treeParameters();
    }

    public function statistics(array $state): array
    {
        $model = $this->fitted($state);
        $leaves = 0;
        foreach ($model as $node) {
            $leaves += (int) ($node instanceof Outcome);
        }

        return [
            'leaf_count' => AlgorithmDiagnostics::metric('Observed leaf count', 'integer', $leaves),
            'tree_height' => AlgorithmDiagnostics::metric('Observed tree height', 'integer', $model->height()),
            'tree_balance' => AlgorithmDiagnostics::metric('Tree balance', 'integer', $model->balance()),
        ];
    }
}
