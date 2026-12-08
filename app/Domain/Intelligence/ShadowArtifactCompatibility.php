<?php

namespace App\Domain\Intelligence;

/** Validate immutable shadow identity before dispatching the saved estimator. */
final class ShadowArtifactCompatibility
{
    public static function matches(array $artifact, string $algorithm, string $target, ResearchLearnerDefinition $definition): bool
    {
        if (($artifact['algorithm'] ?? null) !== $algorithm || ($artifact['task'] ?? null) !== $target
            || $definition->id() !== $algorithm || ! in_array($target, $definition->targets(), true)
            || ! is_array($artifact['keys'] ?? null) || $artifact['keys'] === []) {
            return false;
        }

        $legacy = in_array($algorithm, ResearchTournament::CANDIDATES, true);
        if (! $legacy && (! isset($artifact['learner_policy']) || ! isset($artifact['shadow_format']))) {
            return false;
        }

        return (! array_key_exists('learner_policy', $artifact) || $artifact['learner_policy'] === $definition->researchPolicy())
            && (! array_key_exists('shadow_format', $artifact) || $artifact['shadow_format'] === $definition->shadowFormat());
    }
}
