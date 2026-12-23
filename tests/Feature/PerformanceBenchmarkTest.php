<?php

use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\ResearchPipeline;
use App\Domain\Intelligence\RubixResearchDefinition;
use Illuminate\Support\Facades\Artisan;
use Rubix\ML\Classifiers\GaussianNB;
use Tests\Support\RegisteredResearchTree;

it('discovers registered learners for each permitted target and verifies private round trips without publication', function () {
    config(['intelligence.algorithm_definitions' => [RegisteredResearchTree::class]]);
    expect(Artisan::call('trademinator:performance-benchmark', ['--json' => true, '--rows' => 120, '--plans' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $registry = AlgorithmRegistry::current();
    foreach (['action', 'outcome'] as $target) {
        $learners = $report['targets'][$target]['learners'];
        expect(array_keys($learners))->toBe($registry->researchIds($target));
        foreach ($learners as $learner) {
            expect($learner['round_trip_equal'])->toBeTrue()
                ->and($learner['predictions'])->toBe(50)
                ->and($learner['peak_extra_bytes'])->toBeGreaterThan(0);
        }
    }
    expect($registry->supportsProduction('action', 'fixture_action_tree'))->toBeFalse()
        ->and(fn () => $registry->storage('action', 'decision_tree'))->toThrow(InvalidArgumentException::class)
        ->and($report['indicators'])->toHaveKeys(['min_max', 'ichimoku', 'md', 'inflexion'])
        ->and($report['plans'])->toHaveKeys(['history', 'derived', 'model_head', 'tournament', 'subscriptions', 'dashboard', 'archive']);
    foreach ($report['plans'] as $plan) {
        expect($plan)->not->toBeEmpty();
    }
    $this->assertDatabaseCount('intelligence_models', 0);
    $this->assertDatabaseCount('intelligence_heads', 0);
});

it('rejects oversized diagnostics before training', function () {
    $this->artisan('trademinator:performance-benchmark', ['--rows' => 2001])->assertExitCode(2);
});

it('keeps label times local to the selected target and rejects inconsistent vectors', function () {
    $row = ['decision_at_ms' => 1, 'action_label_available_at_ms' => 2, 'label_available_at_ms' => 3, 'action' => 'buy', 'outcome' => 'bull', 'vector' => [0.5, 0.25]];
    expect(ResearchPipeline::training([$row], 'action'))->toBe([['vector' => [0.5, 0.25], 'feature_weights' => [1.0, 1.0], 'decision_at_ms' => 1, 'label_available_at_ms' => 2, 'label' => 'buy']])
        ->and(fn () => ResearchPipeline::training([$row, [...$row, 'vector' => [0.5]]], 'action'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ResearchPipeline::training([[...$row, 'vector' => [NAN]]], 'outcome'))->toThrow(InvalidArgumentException::class)
        ->and(iterator_to_array(ResearchPipeline::batches([1, 2, 3], 2)))->toBe([[1, 2], [3]]);
});

it('runs opt-in online learner batches without changing full-fit learners', function () {
    $definition = new class extends RubixResearchDefinition
    {
        public function id(): string
        {
            return 'online_nb';
        }

        public function label(): string
        {
            return 'Batch test';
        }

        public function researchPolicy(): string
        {
            return 'batch-test-v1';
        }

        public function parameters(int $trainingRows, array $settings = []): array
        {
            return [];
        }

        public function statistics(array $state): array
        {
            return [];
        }

        protected function trainingBatchSize(array $settings): ?int
        {
            return 4;
        }

        protected function estimatorClass(): string
        {
            return GaussianNB::class;
        }

        protected function estimator(): GaussianNB
        {
            return new GaussianNB;
        }
    };
    $rows = [];
    foreach ([0.1, 0.2, 0.7, 0.8, 0.3, 0.4, 0.5, 0.6] as $i => $value) {
        $rows[] = ['vector' => [$value], 'label' => $i < 4 ? 'buy' : 'sell'];
    }
    $state = $definition->fit($rows, 'action', []);
    $answer = $definition->probabilities($state, [['vector' => [0.51]]], 'action', []);
    expect($answer[0])->toHaveKeys(['buy', 'sell']);
});
