<?php

namespace App\Domain\Intelligence;

/** Research-only learners receive chronological, normalized, target-local rows. */
interface ResearchLearnerDefinition extends AlgorithmDefinition
{
    public function researchPolicy(): string;

    public function shadowFormat(): string;

    public function researchSettings(array $intelligence): array;

    public function parameters(int $trainingRows, array $settings = []): array;

    public function shadowParameters(int $trainingRows): array;

    public function fit(array $training, string $target, array $settings): array;

    public function probabilities(array $state, array $batch, string $target, array $settings): array;

    public function statistics(array $state): array;

    public function shadowPrediction(array $state, array $vector, int $decisionAt, string $target): array;

    /** Preserve the version-one Client replay payload, including learner-specific evidence. */
    public function replayPrediction(array $state, array $vector, int $decisionAt, string $target): array;
}
