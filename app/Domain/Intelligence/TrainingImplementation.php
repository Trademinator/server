<?php

namespace App\Domain\Intelligence;

final class TrainingImplementation
{
    public const VERSION = 'knn-training-implementation-v1';

    public static function fingerprint(?array $targets = null): string
    {
        // Loaded policy identifiers remain accurate when a worker outlives a deployment.
        $parts = [self::VERSION, OutcomeKnnTuner::POLICY_VERSION, KnnTuner::POLICY_VERSION];
        $targets ??= ProductionTargetSelector::configurationIdentity((array) config('intelligence', []));
        if ($targets !== []) {
            $parts[] = json_encode($targets, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }

        return hash('sha256', implode('|', $parts));
    }

    public static function metadata(?array $targets = null): array
    {
        return [
            'version' => self::VERSION,
            'outcome_policy' => OutcomeKnnTuner::POLICY_VERSION,
            'action_policy' => KnnTuner::POLICY_VERSION,
            'fingerprint' => self::fingerprint($targets),
        ];
    }
}
