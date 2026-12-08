<?php

namespace App\Domain\Intelligence;

use App\Domain\Research\SemanticLabels;

/** Neutral failure payloads, independent of the learner that produced (or could not produce) evidence. */
final class SignalAbstention
{
    public static function action(string $reason): array
    {
        return ['action' => 'hodl', 'confidence' => 0.0, 'reason' => $reason,
            'neighbors' => 0, 'effective_neighbors' => 0.0, 'similarity' => 0.0,
            'votes' => ['buy' => 0.0, 'hodl' => 0.0, 'sell' => 0.0]];
    }

    public static function outcome(string $reason): array
    {
        return ['outcome' => 'neutral', 'confidence' => 0.0, 'reason' => $reason,
            'neighbors' => 0, 'effective_neighbors' => 0.0, 'similarity' => 0.0,
            'votes' => array_fill_keys(SemanticLabels::OUTCOMES, 0.0)];
    }
}
