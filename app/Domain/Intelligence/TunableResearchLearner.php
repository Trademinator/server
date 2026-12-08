<?php

namespace App\Domain\Intelligence;

/** Bounded, declared research search space; does not alter production defaults. */
interface TunableResearchLearner extends ResearchLearnerDefinition
{
    public function searchSettings(array $base): array;
}
