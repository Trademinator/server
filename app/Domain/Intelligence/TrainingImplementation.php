<?php

namespace App\Domain\Intelligence;

final class TrainingImplementation
{
    public const VERSION = 'knn-training-implementation-v2';

    public static function fingerprint(?array $targets = null): string
    {
        // Loaded policy identifiers remain accurate when a worker outlives a deployment.
        $targets ??= ProductionTargetSelector::configurationIdentity((array) config('intelligence', []));
        $parts = [self::VERSION, self::policy($targets, 'outcome'), self::policy($targets, 'action'), SignalDecisionMatrix::VERSION];
        if ($targets !== []) {
            $parts[] = json_encode($targets, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }

        return hash('sha256', implode('|', $parts));
    }

    public static function metadata(?array $targets = null): array
    {
        $targets ??= ProductionTargetSelector::configurationIdentity((array) config('intelligence', []));

        return [
            'version' => self::VERSION,
            'outcome_policy' => self::policy($targets, 'outcome'),
            'action_policy' => self::policy($targets, 'action'),
            'decision_policy' => SignalDecisionMatrix::VERSION,
            'fingerprint' => self::fingerprint($targets),
        ];
    }

    private static function policy(array $targets, string $target): string
    {
        if ($target === 'action' && isset($targets[$target]['weekly'])) {
            return WeeklyAction::POLICY;
        }

        return AlgorithmRegistry::current()->production($target, $targets[$target]['algorithm'] ?? WeightedKnnAlgorithm::ID)->productionPolicy($target);
    }
}
