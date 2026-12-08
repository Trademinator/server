<?php

namespace App\Domain\Intelligence;

/** A learner owns one target only; its settings and validation policy are frozen at selection. */
interface ProductionTargetAlgorithm
{
    public function id(): string;

    public function target(): string;

    public function policy(): string;

    public function settings(): array;

    /** Minimum confidence for this target's source fusion, not a probability of profit. */
    public function minimumConfidence(): float;

    public function validateRows(iterable $rows): void;

    public function train(TrainingRows $rows, float $deadline, array $context = []): array;

    public function ready(array $training): bool;

    public function report(array $training): array;

    public function unavailableReason(): string;

    public function trainingStage(): string;

    public function minimumRows(int $horizon, bool $fullFold = false): int;

    public function predict(array $model, array $prepared, int $inferenceAt): array;

    public function predictionDiagnostics(array $model, array $prediction): array;

    /** Compatibility fields for consumers of this learner's historic report format. */
    public function legacyMetadata(array $training): array;

    public function legacySignal(array $model, array $prediction): array;

    public function readinessDiagnostics(array $report, array $outcomeSettings): array;
}
