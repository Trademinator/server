<?php

namespace App\Domain\Intelligence;

/**
 * A relative quality gate, not a production promotion decision.
 * Missing scores or incomparable observations never count as a tie.
 */
final class RelativePrimaryQuality
{
    public const VERSION = 'relative-primary-quality-v1';

    public const SELECTION_POLICY = 'folds_only_selection_relative_holdout_confirmation_no_fallback';

    public static function metric(string $target): string
    {
        return match ($target) {
            'outcome' => 'macro_f1',
            'action' => 'directional_precision',
            default => throw new \InvalidArgumentException('Unknown relative quality target.'),
        };
    }

    private static function number(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1;
    }

    public static function measurable(array $metrics, string $target): bool
    {
        $metric = self::metric($target);

        return ($metrics['status'] ?? null) === 'evaluated'
            && is_int($metrics['evaluated'] ?? null) && $metrics['evaluated'] > 0
            && is_int($metrics['supported'] ?? null) && $metrics['supported'] > 0
            && $metrics['supported'] <= $metrics['evaluated']
            && self::number($metrics['score'] ?? null) && self::number($metrics[$metric] ?? null)
            && (float) $metrics['score'] === (float) $metrics[$metric]
            && ($target !== 'action' || (is_int($metrics['directional_predictions'] ?? null)
                && $metrics['directional_predictions'] > 0 && $metrics['directional_predictions'] <= $metrics['supported']));
    }

    /**
     * Matching ordered timestamps AND finalized labels, not just sample counts.
     * The immutable observation digests are independently checked.
     */
    public static function sameHoldout(array $left, array $right): bool
    {
        $a = $left['observations'] ?? null;
        $b = $right['observations'] ?? null;
        if (! is_string($left['split_sha256'] ?? null) || $left['split_sha256'] !== ($right['split_sha256'] ?? null)
            || ! is_array($a) || ! is_array($b) || ! array_is_list($a) || ! array_is_list($b)
            || count($a) !== ($left['evaluated'] ?? null) || count($b) !== ($right['evaluated'] ?? null)
            || count($a) !== count($b) || $a === []
            || ! hash_equals((string) ($left['observations_sha256'] ?? ''), ComparisonDigest::hash($a))
            || ! hash_equals((string) ($right['observations_sha256'] ?? ''), ComparisonDigest::hash($b))) {
            return false;
        }
        $previous = null;
        foreach ($a as $i => $row) {
            $time = $row['decision_at_ms'] ?? null;
            $label = $row['actual'] ?? null;
            if (! is_int($time) || ! is_string($label) || ($previous !== null && $time <= $previous)
                || $time !== ($b[$i]['decision_at_ms'] ?? null) || $label !== ($b[$i]['actual'] ?? null)) {
                return false;
            }
            $previous = $time;
        }

        return true;
    }

    /**
     * The strongest measurable losing learner's selected holdout is the
     * conservative research benchmark. No holdout result can select a new
     * leader or a new variant; it may only confirm or veto the frozen leader.
     */
    public static function research(string $target, ?string $leader, array $candidates, bool $complete): array
    {
        $base = [
            'version' => self::VERSION, 'basis' => 'strongest_measurable_other_selected_holdout',
            'metric' => self::metric($target), 'algorithm' => $leader, 'comparator_algorithm' => null,
            'challenger_score' => null, 'comparator_score' => null, 'score_delta' => null,
            'quality_gate_passed' => null, 'status' => 'unavailable', 'reason' => 'no_validation_selected_leader',
            'unavailable_comparators' => [],
        ];
        if ($leader === null || ! $complete) {
            return [...$base, 'reason' => $complete ? $base['reason'] : 'incomplete_tournament_evidence'];
        }
        $challenger = $candidates[$leader]['holdout'] ?? [];
        if (! self::measurable($challenger, $target)) {
            return [...$base, 'reason' => 'leader_primary_score_unavailable'];
        }
        $strongest = null;
        $best = null;
        $unavailable = [];
        // Deterministic tie ordering by algorithm ID, independent of report order.
        ksort($candidates, SORT_STRING);
        foreach ($candidates as $algorithm => $candidate) {
            if ($algorithm === $leader) {
                continue;
            }
            $other = $candidate['holdout'] ?? [];
            if (! self::measurable($other, $target)) {
                $unavailable[] = $algorithm;

                continue;
            }
            if (! self::sameHoldout($challenger, $other)) {
                return [...$base, 'reason' => 'incomparable_holdout_membership', 'unavailable_comparators' => $unavailable];
            }
            if ($best === null || $other['score'] > $best['score']) {
                $strongest = $algorithm;
                $best = $other;
            }
        }
        if ($best === null) {
            return [...$base, 'reason' => 'no_measurable_losing_algorithm', 'unavailable_comparators' => $unavailable];
        }

        $comparison = self::compare($target, $challenger, $best, true);
        if ($comparison['status'] === 'equal') {
            $comparison['reason'] = 'equal_holdout_quality';
        }

        return [...$base, ...$comparison, 'comparator_algorithm' => $strongest, 'unavailable_comparators' => $unavailable];
    }

    /** Call only with a verified shared observation/label contract. */
    public static function compare(string $target, array $challenger, array $comparator, bool $comparable): array
    {
        $base = [
            'version' => self::VERSION, 'metric' => self::metric($target),
            'challenger_score' => null, 'comparator_score' => null, 'score_delta' => null,
            'quality_gate_passed' => null, 'status' => 'unavailable', 'reason' => 'comparable_evidence_unavailable',
        ];
        if (! $comparable || ! self::measurable($challenger, $target) || ! self::measurable($comparator, $target)
            || $challenger['evaluated'] !== $comparator['evaluated']) {
            return $base;
        }
        $new = (float) $challenger['score'];
        $old = (float) $comparator['score'];
        $delta = $new - $old;

        return [...$base, 'challenger_score' => $new, 'comparator_score' => $old, 'score_delta' => $delta,
            'quality_gate_passed' => $new >= $old,
            'status' => $new > $old ? 'better' : ($new === $old ? 'equal' : 'worse'),
            'reason' => $new > $old ? 'primary_score_improved' : ($new === $old ? 'equal_quality_retain_incumbent_on_tie' : 'primary_score_regressed')];
    }

    public static function prospective(string $target, array $metrics, bool $complete, bool $current, bool $integrity, bool $policyCurrent): array
    {
        $result = self::compare($target, $metrics['challenger'] ?? [], $metrics['incumbent'] ?? [], $complete && $current && $integrity && $policyCurrent);
        if (! $integrity) {
            $result['reason'] = 'history_integrity_invalidated';
        } elseif (! $policyCurrent) {
            $result['reason'] = 'decision_policy_changed';
        } elseif (! $current) {
            $result['reason'] = 'incumbent_changed_or_missing';
        } elseif (! $complete) {
            $result['reason'] = 'paired_evidence_incomplete';
        }

        return [...$result, 'basis' => 'actual_pinned_current_incumbent_prospective_pairs',
            // No minimum sample count, paper/risk gates or activation policy
            // have been agreed. Even a better score is not authorization.
            'production_eligible' => false, 'qualification' => 'relative_quality_gate_only_pending_remaining_production_gates'];
    }
}
