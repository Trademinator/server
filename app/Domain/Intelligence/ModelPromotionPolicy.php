<?php

namespace App\Domain\Intelligence;

use App\Domain\Research\DatasetStore;

/**
 * A candidate is immutable even when not promoted. Compare only equivalent,
 * separately held-out evaluations; an incomparable result cannot displace
 * a functional incumbent.
 */
final class ModelPromotionPolicy
{
    private static function validSource(array $candidate): bool
    {
        try {
            $manifest = app(DatasetStore::class)->manifest((string) $candidate['dataset_id']);
        } catch (\Throwable) {
            return false;
        }
        if (($manifest['rows_sha256'] ?? null) !== ($candidate['source_rows_sha256'] ?? null)
            || ($manifest['feature_version'] ?? null) !== ($candidate['feature_version'] ?? null)
            || $manifest['keys'] !== ($candidate['keys'] ?? null)
            || [$manifest['exchange'], $manifest['symbol'], $manifest['period']]
                !== [$candidate['exchange'], $candidate['symbol'], $candidate['period']]) {
            return false;
        }

        return true;
    }

    public static function mayPromoteOutcome(array $candidate, ?array $incumbent): bool
    {
        if (! ModelStore::intelligenceReadiness($candidate)['outcome']['ready'] || ! self::validSource($candidate)) {
            return false;
        }
        if (! ModelStore::intelligenceReadiness($incumbent)['outcome']['ready']) {
            return true;
        }
        if ($candidate['trained_as_of_ms'] <= $incumbent['trained_as_of_ms']
            || ProductionTargetSelector::storedIdentity($candidate, 'outcome') !== ProductionTargetSelector::storedIdentity($incumbent, 'outcome')) {
            return false;
        }
        $new = $candidate['outcome']['algorithmic']['holdout'] ?? [];
        $old = $incumbent['outcome']['algorithmic']['holdout'] ?? [];

        // Compare only like-for-like evaluations. A new clock alone never wins.
        if (! is_int($candidate['outcome']['holdout_from_ms'] ?? null)
            || $candidate['outcome']['holdout_from_ms'] !== ($incumbent['outcome']['holdout_from_ms'] ?? null)
            || ($new['evaluated'] ?? null) !== ($old['evaluated'] ?? null)) {
            return false;
        }

        return is_numeric($new['macro_f1'] ?? null)
            && (! is_numeric($old['macro_f1'] ?? null) || $new['macro_f1'] > $old['macro_f1']);
    }

    public static function mayPromote(array $candidate, ?array $incumbent): bool
    {
        if (! ModelStore::isReadyReport($candidate) || ! self::validSource($candidate)) {
            return false;
        }

        $current = $incumbent['action']['algorithmic']['provenance'] ?? [];
        $next = $candidate['action']['algorithmic']['provenance'] ?? [];
        if (($current['policy'] ?? null) === WeeklyAction::POLICY || ($next['policy'] ?? null) === WeeklyAction::POLICY) {
            // A stale or failed model never restores the previous learner. Only this
            // exact policy may refresh through the ordinary training path.
            return WeeklyAction::approved($current) && WeeklyAction::approved($next)
                && ComparisonDigest::hash($current['contract']) === ComparisonDigest::hash($next['contract'])
                && ($candidate['action']['algorithmic']['status'] ?? null) === 'ready'
                && ($candidate['action']['algorithmic']['holdout']['eligible'] ?? false)
                && (($candidate['trained_as_of_ms'] ?? 0) > ($incumbent['trained_as_of_ms'] ?? 0)
                    || (($candidate['compacted_from_model_id'] ?? null) === ($incumbent['model_id'] ?? null)
                        && $next['fit_sha256'] === $current['fit_sha256'] && $candidate['dataset_id'] === $incumbent['dataset_id']));
        }

        if ($incumbent === null || ! ModelStore::isReadyReport($incumbent)) {
            return true;
        }

        // A lossless migration of the current active model is not a new
        // training competitor, and may retain the existing active position.
        if (($candidate['compacted_from_model_id'] ?? null) === ($incumbent['model_id'] ?? null)
            && ($candidate['trained_as_of_ms'] ?? null) === ($incumbent['trained_as_of_ms'] ?? null)
            && ($candidate['source_rows_sha256'] ?? null) === ($incumbent['source_rows_sha256'] ?? null)
            && ($candidate['dataset_id'] ?? null) === ($incumbent['dataset_id'] ?? null)
            && ($candidate['feature_version'] ?? null) === ($incumbent['feature_version'] ?? null)
            && ($candidate['keys'] ?? null) === ($incumbent['keys'] ?? null)
            && ($candidate['validation_version'] ?? null) === ($incumbent['validation_version'] ?? null)
            && ($candidate['action']['status'] ?? null) === ($incumbent['action']['status'] ?? null)) {
            return true;
        }

        if (($candidate['trained_as_of_ms'] ?? 0) <= ($incumbent['trained_as_of_ms'] ?? 0)) {
            return false;
        }

        // Only the executable Action target participates in promotion. Its
        // chronological holdout must remain comparable to the incumbent's.
        if (ProductionTargetSelector::storedIdentity($candidate, 'action') !== ProductionTargetSelector::storedIdentity($incumbent, 'action')) {
            return false;
        }
        $newCutoff = $candidate['action']['holdout_from_ms']
            ?? $candidate['action']['algorithmic']['provenance']['holdout_from_ms'] ?? null;
        $oldCutoff = $incumbent['action']['holdout_from_ms']
            ?? $incumbent['action']['algorithmic']['provenance']['holdout_from_ms'] ?? null;
        if (! is_int($newCutoff) || $newCutoff !== $oldCutoff) {
            return false;
        }
        $new = $candidate['action']['algorithmic']['holdout'] ?? null;
        $old = $incumbent['action']['algorithmic']['holdout'] ?? null;
        if (! is_array($new) || ! is_array($old)
            || ($new['evaluated'] ?? null) !== ($old['evaluated'] ?? null)) {
            return false;
        }

        $newAction = $new['semantic_precision'] ?? null;
        $oldAction = $old['semantic_precision'] ?? null;

        return is_numeric($newAction) && is_numeric($oldAction) && $newAction >= $oldAction;
    }
}
