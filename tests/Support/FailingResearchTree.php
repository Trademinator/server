<?php

namespace Tests\Support;

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\RubixResearchDefinition;
use Rubix\ML\Classifiers\ClassificationTree;
use RuntimeException;

/** Deliberate research-only failure. Never registered by default. */
final class FailingResearchTree extends RubixResearchDefinition
{
    public function id(): string
    {
        return 'fixture_failing_tree';
    }

    public function label(): string
    {
        return 'Fixture Failing Tree';
    }

    public function targets(): array
    {
        return ['action'];
    }

    public function researchPolicy(): string
    {
        return 'fixture-failing-tree-v1';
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

    public function fit(array $training, string $target, array $settings): array
    {
        throw new RuntimeException('Fixture learner fit failed.');
    }

    public function statistics(array $state): array
    {
        return [];
    }
}
