<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;

final class SignalDecisionMatrix
{
    public const VERSION = 'action-only-v1';

    public static function decide(string $action, ?string $outcome = null): string
    {
        if (! in_array($action, ['buy', 'hodl', 'sell'], true)) {
            throw new InvalidArgumentException('Unknown Action class.');
        }

        return $action;
    }

    /** Outcome arguments remain accepted for existing callers; only Action can determine a decision. */
    public static function resolve(array $action, array $outcome = []): array
    {
        if (($action['reason'] ?? null) === 'supported'
            && in_array($action['action'] ?? null, ['buy', 'hodl', 'sell'], true)) {
            return [
                'action' => self::decide($action['action']),
                'reason' => 'supported',
                'mode' => 'action_only',
                'confidence' => (float) $action['confidence'],
                'neighbors' => (int) $action['neighbors'],
                'effective_neighbors' => (float) $action['effective_neighbors'],
                'similarity' => (float) $action['similarity'],
            ];
        }

        return ['action' => 'hodl', 'reason' => 'knn_abstention', 'mode' => 'abstaining',
            'confidence' => 0.0, 'neighbors' => 0, 'effective_neighbors' => 0.0, 'similarity' => 0.0];
    }
}
