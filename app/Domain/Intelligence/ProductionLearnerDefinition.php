<?php

namespace App\Domain\Intelligence;

/** A declared implementation is not an approval to trade. */
interface ProductionLearnerDefinition extends AlgorithmDefinition
{
    public function productionPolicy(string $target): string;

    public function productionStorage(): string;

    public function productionStorageFormat(): string;

    public function productionValidation(string $target, array $intelligence): array;

    public function productionParameters(): array;

    public function productionOverrides(array $settings): array;

    public function targetSettings(array $intelligence, array $sharedSettings, array $overrides): array;

    public function productionTarget(string $target, array $settings): ProductionTargetAlgorithm;

    public function productionRuns(string $target, array $intelligence, array $overrides): array;
}
