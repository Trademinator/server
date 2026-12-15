<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;

/** The two learners may differ; the pair only coordinates shared market inputs. */
final class ProductionTargetPair
{
    public function __construct(
        public readonly ProductionTargetAlgorithm $outcome,
        public readonly ProductionTargetAlgorithm $action,
        public readonly ?array $sharedSettings = null,
        public readonly array $configurationIdentity = [],
    ) {
        if ($outcome->target() !== 'outcome' || $action->target() !== 'action') {
            throw new InvalidArgumentException('Production learner target mismatch.');
        }
    }

    public function forTarget(string $target): ProductionTargetAlgorithm
    {
        return match ($target) {
            'outcome' => $this->outcome,
            'action' => $this->action,
            default => throw new InvalidArgumentException('Unknown production target.'),
        };
    }

    public function assertApproved(): void
    {
        foreach ([$this->outcome, $this->action] as $learner) {
            if (! ($learner instanceof WeeklyAction) && ! ProductionTargetSelector::supports($learner->target(), $learner->id())) {
                throw new InvalidArgumentException('Unsupported production algorithm for '.$learner->target().'.');
            }
        }
    }

    public function minimumRows(int $horizon, bool $fullFold = false): int
    {
        return $this->action->minimumRows($horizon, $fullFold);
    }

    public function describeTraining(string $target, array $training, array $manifest): array
    {
        $learner = $this->forTarget($target);
        // Identity and provenance are set by the dispatcher, not inferred from K
        // or from the active config when someone reads a historical report.
        $report = $learner->report($training);
        $report['algorithm'] = $learner->id();
        $report['status'] = $learner->ready($training) ? 'ready' : 'abstaining';
        $report['settings'] = $learner->settings();
        $report['provenance'] = [
            ...($learner instanceof WeeklyAction ? $learner->provenance($training['fit']) : []),
            'version' => 'production-target-v1',
            'target' => $target, 'algorithm' => $learner->id(), 'policy' => $learner->policy(),
            'dataset_id' => $manifest['dataset_id'],
            'source_rows_sha256' => $manifest['rows_sha256'],
            'trained_as_of_ms' => $manifest['as_of_ms'],
            'holdout_from_ms' => $training['holdout_from_ms'] ?? null,
            'holdout_training_labels_available_by_ms' => $training['holdout_training_labels_available_by_ms'] ?? null,
        ];

        return $report;
    }

    public function signalMetadata(array $model, array $outcome, array $action): array
    {
        $result = [];
        foreach (['outcome' => $outcome, 'action' => $action] as $target => $prediction) {
            $metadata = self::targetSignalMetadata($this->forTarget($target), $model, $prediction);
            $diagnostics = $metadata['algorithm_diagnostics'];
            unset($metadata['algorithm_diagnostics']);
            $result = array_replace($result, $metadata);
            $result['algorithm_diagnostics'][$target] = $diagnostics[$target];
        }

        return $result;
    }

    public static function targetSignalMetadata(ProductionTargetAlgorithm $learner, array $model, array $prediction): array
    {
        $target = $learner->target();

        return [...$learner->legacySignal($model, $prediction), 'algorithm_diagnostics' => [$target => [
            ...$learner->predictionDiagnostics($model, $prediction['sources']['components']['algorithmic'] ?? []),
            'version' => AlgorithmDiagnostics::VERSION,
            'algorithm' => $learner->id(), 'target' => $target, 'source' => 'algorithmic',
            'policy' => $model[$target]['algorithmic']['provenance']['policy'] ?? null,
            'model_id' => $model['model_id'] ?? null,
        ]]];
    }
}
