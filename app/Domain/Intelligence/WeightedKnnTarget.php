<?php

namespace App\Domain\Intelligence;

use App\Domain\Research\FeatureSchema;
use InvalidArgumentException;

/** One independent target using the existing, qualified KNN implementation. */
final class WeightedKnnTarget implements ProductionTargetAlgorithm
{
    public function __construct(private ProductionAlgorithm $learner, private string $name, private array $frozenSettings)
    {
        if (! in_array($name, ['outcome', 'action'], true)) {
            throw new InvalidArgumentException('Unknown production target.');
        }
    }

    public function id(): string
    {
        return WeightedKnnAlgorithm::ID;
    }

    public function target(): string
    {
        return $this->name;
    }

    public function policy(): string
    {
        return $this->name === 'outcome' ? OutcomeKnnTuner::POLICY_VERSION : KnnTuner::POLICY_VERSION;
    }

    public function settings(): array
    {
        return $this->frozenSettings;
    }

    public function minimumConfidence(): float
    {
        return (float) $this->frozenSettings['min_confidence'];
    }

    public function validateRows(iterable $rows): void
    {
        $this->learner->validateRows($rows, $this->frozenSettings);
    }

    public function train(TrainingRows $rows, float $deadline, array $context = []): array
    {
        return $this->name === 'outcome'
            ? $this->learner->trainOutcome($rows, $context['stacked_rows'] ?? null, $context['pattern_keys'] ?? [],
                $context['pattern_known_at'] ?? null, $this->frozenSettings, $deadline)
            : $this->learner->trainAction($rows, $this->frozenSettings, $deadline);
    }

    public function ready(array $training): bool
    {
        return $this->learner->ready($training);
    }

    public function report(array $training): array
    {
        return $this->learner->report($this->name, $training, $this->frozenSettings);
    }

    public function unavailableReason(): string
    {
        return $this->learner->unavailableReason($this->name);
    }

    public function trainingStage(): string
    {
        return $this->learner->trainingStage($this->name);
    }

    public function minimumRows(int $horizon, bool $fullFold = false): int
    {
        // Action pivots finalize at their own availability timestamps. Outcome H
        // is not a required waiting period for an Action training attempt.
        return $this->learner->minimumRows($this->frozenSettings, $this->name === 'action' ? 0 : $horizon, $fullFold);
    }

    public function predict(array $model, array $prepared, int $inferenceAt): array
    {
        // The legacy adapter reads top-level settings. Pass a target-local copy,
        // without modifying the immutable shared artifact or human configuration.
        $model['settings'] = $this->frozenSettings;

        return $this->name === 'outcome'
            ? $this->learner->predictOutcome($model, $prepared, $inferenceAt)
            : $this->learner->predictAction($model, $prepared, $inferenceAt);
    }

    public function predictionDiagnostics(array $model, array $prediction): array
    {
        return KnnDiagnostics::prediction($model, $this->name, $prediction);
    }

    public function legacyMetadata(array $training): array
    {
        $common = ['knn_schema_version' => FeatureSchema::VERSION, 'knn_engine' => 'rubix-ml-3.1-weighted'];
        if ($this->name === 'action') {
            return [...$common, 'action_k' => $training['selection']['k'], 'action_selection' => $training['selection'],
                'action_holdout' => $training['holdout']];
        }

        return [...$common, 'k' => $training['selection']['k'], 'selection' => $training['selection'],
            'holdout' => $training['holdout'], 'holdout_from_ms' => $training['holdout_from_ms'],
            'holdout_training_labels_available_by_ms' => $training['holdout_training_labels_available_by_ms']];
    }

    public function legacySignal(array $model, array $prediction): array
    {
        return [$this->name.'_knn' => $prediction,
            ($this->name === 'outcome' ? 'k' : 'action_k') => $model[$this->name]['algorithmic']['k'] ?? null];
    }

    public function readinessDiagnostics(array $report, array $outcomeSettings): array
    {
        if ($this->name !== 'outcome') {
            return [];
        }

        return $this->learner->readinessDiagnostics($report, $this->frozenSettings, $outcomeSettings);
    }
}
