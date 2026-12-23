<?php

namespace App\Domain\Intelligence;

use Rubix\ML\Datasets\Labeled;
use Rubix\ML\Datasets\Unlabeled;
use Rubix\ML\Learner;
use Rubix\ML\Online;
use Rubix\ML\Probabilistic;
use RuntimeException;

abstract class RubixResearchDefinition implements ResearchLearnerDefinition, ResearchStateCodec
{
    abstract protected function estimator(): Learner&Probabilistic;

    abstract protected function estimatorClass(): string;

    public function targets(): array
    {
        return ['outcome', 'action'];
    }

    public function researchSettings(array $intelligence): array
    {
        return [];
    }

    public function shadowParameters(int $trainingRows): array
    {
        return $this->parameters($trainingRows);
    }

    public function shadowFormat(): string
    {
        return 'rubix-estimator-shadow-v1';
    }

    protected function estimatorForSettings(array $settings): Learner&Probabilistic
    {
        return $this->estimator();
    }

    public function fit(array $training, string $target, array $settings): array
    {
        $model = $this->estimatorForSettings($settings);
        $size = $this->trainingBatchSize($settings);
        if ($size === null) {
            $model->train(new Labeled(array_column($training, 'vector'), array_column($training, 'label')));
        } else {
            if (! $model instanceof Online) {
                throw new RuntimeException('Batched training requires an online learner.');
            }
            foreach (ResearchPipeline::batches($training, $size) as $index => $batch) {
                $data = new Labeled(array_column($batch, 'vector'), array_column($batch, 'label'));
                if ($index === 0) {
                    $model->train($data);
                } else {
                    $model->partial($data);
                }
            }
        }

        return ['estimator' => $model, 'training' => []];
    }

    /** Only opt in when the registered training policy explicitly uses partial fits.
     * The MLP manages its own mini-batches internally. */
    protected function trainingBatchSize(array $settings): ?int
    {
        return null;
    }

    public function exportState(array $state): array
    {
        $this->fitted($state);

        return $state;
    }

    public function restoreState(array $payload): array
    {
        $this->fitted($payload);

        return $payload;
    }

    protected function fitted(array $state): Probabilistic
    {
        $model = $state['estimator'] ?? null;
        $class = $this->estimatorClass();
        if (! $model instanceof $class || ! $model instanceof Probabilistic || ! $model instanceof Learner || ! $model->trained()) {
            throw new RuntimeException('Invalid fitted research estimator.');
        }

        return $model;
    }

    public function probabilities(array $state, array $batch, string $target, array $settings): array
    {
        return $this->fitted($state)->proba(new Unlabeled(array_column($batch, 'vector')));
    }

    public function shadowPrediction(array $state, array $vector, int $decisionAt, string $target): array
    {
        $probs = $this->probabilities($state, [['vector' => $vector]], $target, [])[0] ?? [];
        arsort($probs);
        $supported = $probs !== [] && (float) reset($probs) >= ResearchAlgorithmParameters::MINIMUM_PREDICTION_PROBABILITY;

        return ['probabilities' => $probs, 'supported' => $supported, 'reason' => $supported ? 'supported' : 'weak_consensus'];
    }

    public function replayPrediction(array $state, array $vector, int $decisionAt, string $target): array
    {
        $prediction = $this->shadowPrediction($state, $vector, $decisionAt, $target);
        $votes = $prediction['probabilities'];
        arsort($votes);
        $confidence = (float) (reset($votes) ?: 0);
        $supported = $prediction['supported'];

        return [
            'action' => $target === 'action' && $supported ? array_key_first($votes) : 'hodl',
            'outcome' => $target === 'outcome' && $supported ? array_key_first($votes) : 'neutral',
            'confidence' => $confidence, 'reason' => $prediction['reason'], 'votes' => $votes,
        ];
    }

    protected function treeParameters(array $settings = []): array
    {
        $parameter = AlgorithmDiagnostics::parameter(...);

        return [
            'max_height' => $parameter('Maximum tree height', 'integer', ($settings['max_height'] ?? ResearchAlgorithmParameters::TREE_HEIGHT), 'fixed', ['min' => 1]),
            'max_leaf_size' => $parameter('Maximum leaf sample size', 'integer', ($settings['max_leaf_size'] ?? ResearchAlgorithmParameters::TREE_LEAF_SIZE), 'fixed', ['min' => 1]),
            'split_criterion' => $parameter('Split criterion', 'text', 'Gini impurity', 'fixed'),
        ];
    }
}
