<?php

namespace App\Domain\Intelligence;

/** Production learner boundary. Research-only learners cannot be selected through it yet. */
interface ProductionAlgorithm
{
    public function settings(): array;

    public function schemaMetadata(string $schema): array;

    public function schemaFallbackVersion(): string;

    public function inspectSchema(string $exchange, string $symbol, string $period, int $from, int $to, int $asOf, int $horizon, float $deadline): array;

    public function validateRows(iterable $rows, array $settings): void;

    public function trainOutcome(TrainingRows $technicalRows, ?TrainingRows $stackedRows, array $candidatePatternKeys,
        ?int $patternKnownAt, array $settings, float $deadline): array;

    public function trainAction(TrainingRows $rows, array $settings, float $deadline): array;

    public function ready(array $training): bool;

    public function report(string $target, array $training, array $settings): array;

    public function unavailableReason(string $target): string;

    public function artifactMetadata(array $outcome, array $action): array;

    public function artifactPayload(TrainingRows $rows, float $deadline): array;

    public function predictOutcome(array $model, array $prepared, int $inferenceAt): array;

    public function predictAction(array $model, array $prepared, int $inferenceAt): array;

    public function signalMetadata(array $model, array $outcome, array $action): array;

    public function trainingStage(string $target): string;

    public function minimumRows(array $settings, int $horizon, bool $fullFold = false): int;

    public function readinessDiagnostics(array $report, array $settings, array $outcomeSettings): array;
}
