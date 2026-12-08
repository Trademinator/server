<?php

namespace Tests\Support;

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\RubixResearchDefinition;
use Rubix\ML\Classifiers\ClassificationTree;

/** Test-only fifth learner. Deliberately registered for Action only. */
final class RegisteredResearchTree extends RubixResearchDefinition
{
    public function id(): string
    {
        return 'fixture_action_tree';
    }

    public function label(): string
    {
        return 'Fixture Action Tree';
    }

    public function targets(): array
    {
        return ['action'];
    }

    public function researchPolicy(): string
    {
        return 'fixture-action-tree-v1';
    }

    protected function estimator(): ClassificationTree
    {
        return new ClassificationTree(3, 6);
    }

    protected function estimatorClass(): string
    {
        return ClassificationTree::class;
    }

    public function parameters(int $trainingRows, array $settings = []): array
    {
        return ['max_height' => AlgorithmDiagnostics::parameter('Maximum tree height', 'integer', 3, 'fixed')];
    }

    public function statistics(array $state): array
    {
        return ['height' => AlgorithmDiagnostics::metric('Observed tree height', 'integer', $this->fitted($state)->height())];
    }
}
