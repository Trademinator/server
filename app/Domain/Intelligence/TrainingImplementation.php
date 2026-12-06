<?php

namespace App\Domain\Intelligence;

final class TrainingImplementation
{
    public const VERSION = 'knn-training-implementation-v1';

    public static function fingerprint(): string
    {
        // Loaded policy identifiers remain accurate when a worker outlives a deployment.
        return hash('sha256', implode('|', [
            self::VERSION,
            OutcomeKnnTuner::POLICY_VERSION,
            KnnTuner::POLICY_VERSION,
        ]));
    }

    public static function metadata(): array
    {
        return [
            'version' => self::VERSION,
            'outcome_policy' => OutcomeKnnTuner::POLICY_VERSION,
            'action_policy' => KnnTuner::POLICY_VERSION,
            'fingerprint' => self::fingerprint(),
        ];
    }
}
