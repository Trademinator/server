<?php

namespace App\Domain\Intelligence;

/** Validation-only selection and independent holdout confirmation. */
final class FairTournamentRanking
{
    public static function usesRelativeQuality(array $thresholds): bool
    {
        $policy = $thresholds['quality_policy'] ?? null;
        if ($policy !== null && $policy !== RelativePrimaryQuality::VERSION) {
            throw new \RuntimeException('Unknown frozen tournament quality policy.');
        }

        return $policy === RelativePrimaryQuality::VERSION;
    }

    public static function validate(array $folds, array $baselines, string $target, array $thresholds): array
    {
        $relative = self::usesRelativeQuality($thresholds);
        $evaluated = array_values(array_filter($folds, static fn (array $fold): bool => ($fold['status'] ?? null) === 'evaluated'));
        $scored = array_values(array_filter($evaluated, static fn (array $fold): bool => is_numeric($fold['score'] ?? null)));
        $scores = array_column($scored, 'score');
        $complete = count($evaluated) === $thresholds['minimum_folds'] && count($folds) === $thresholds['minimum_folds'];
        $mean = $scores === [] ? null : array_sum($scores) / count($scores);
        $minimum = $scores === [] ? null : min($scores);
        $n = array_sum(array_column($evaluated, 'evaluated'));
        $supported = array_sum(array_column($evaluated, 'supported'));
        $coverage = $n ? $supported / $n : null;
        $directions = array_sum(array_column($evaluated, 'directional_predictions'));
        $wilson = FairTournamentMetrics::wilson(array_sum(array_column($evaluated, 'directional_correct')), $directions);
        $baselineScores = array_values(array_filter(array_column($baselines, 'score'), 'is_numeric'));
        $reference = count($baselineScores) === $thresholds['minimum_folds'] ? array_sum($baselineScores) / count($baselineScores) : null;
        $calibration = FairTournamentMetrics::pooledCalibration($evaluated);
        $reasons = [];
        if (! $complete) {
            $reasons[] = 'incomplete_walk_forward';
        }
        if (count($scores) !== $thresholds['minimum_folds']) {
            $reasons[] = 'missing_primary_score';
        }
        if (! $relative && ($mean === null || $mean < $thresholds['minimum_mean_score'])) {
            $reasons[] = 'low_or_unavailable_validation_quality';
        }
        if (! $relative && ($minimum === null || $minimum < $thresholds['minimum_fold_score'])) {
            $reasons[] = 'unstable_or_unavailable_fold_quality';
        }
        if ($coverage === null || $coverage < $thresholds['minimum_coverage']) {
            $reasons[] = 'low_or_unavailable_coverage';
        }
        if (! $relative && ($reference === null || $mean === null || $mean <= $reference + $thresholds['minimum_baseline_margin_exclusive'])) {
            $reasons[] = 'baseline_superiority_not_established';
        }
        if ($calibration['error'] === null || $calibration['error'] > $thresholds['maximum_calibration_error']) {
            $reasons[] = 'calibration_unavailable_or_failed';
        }
        if ($target === 'action' && ($directions < $thresholds['minimum_directional_predictions']
                || $wilson === null || $wilson < $thresholds['minimum_directional_wilson_lower_95'])) {
            $reasons[] = 'insufficient_directional_evidence';
        }

        $balance = null;
        if ($target === 'action' && isset($thresholds['balance'])) {
            if (($thresholds['profit_window'] ?? null) !== DailyTournamentWindows::SELECTION) {
                $balance = TournamentBalanceReplay::run($thresholds['balance'], $folds);
                if ($balance['status'] !== 'evaluated') {
                    $reasons[] = $balance['reason'];
                }
            }
            foreach ($evaluated as $fold) {
                if (! is_numeric($fold['macro_f1'] ?? null) || ! RelativePrimaryQuality::measurable($fold, 'action')) {
                    $reasons[] = 'missing_action_quality';
                    break;
                }
            }
        }

        return [...($balance === null ? [] : ['balance' => $balance]), 'complete' => $complete, 'validation_eligible' => $reasons === [], 'failed_gates' => $reasons,
            'walk_forward_mean' => $mean, 'walk_forward_min' => $minimum, 'walk_forward_coverage' => $coverage,
            'walk_forward_baseline' => $reference, 'baseline_margin' => $reference !== null && $mean !== null ? $mean - $reference : null,
            'evaluated_folds' => count($evaluated), 'directional_predictions' => $directions, 'directional_wilson_lower_95' => $wilson,
            'calibration' => $calibration['bins'], 'calibration_error' => $calibration['error'], 'calibration_samples' => $calibration['supported']];
    }

    public static function order(array $variants): array
    {
        $reference = null;
        foreach ($variants as $variant) {
            $balance = $variant['validation']['balance'] ?? null;
            if (($balance['status'] ?? null) === 'evaluated') {
                if ($reference !== null) {
                    TournamentProfit::assertComparable($reference, $balance);
                }
                $reference = $balance;
            }
        }
        uksort($variants, static function (string $left, string $right) use ($variants): int {
            $a = $variants[$left]['validation'];
            $b = $variants[$right]['validation'];
            if (isset($a['balance'], $b['balance'])) {
                $qualified = $b['validation_eligible'] <=> $a['validation_eligible'];
                if ($qualified !== 0) {
                    return $qualified;
                }
                $available = ($b['balance']['status'] === 'evaluated') <=> ($a['balance']['status'] === 'evaluated');
                if ($available !== 0) {
                    return $available;
                }
                if ($a['balance']['status'] === 'evaluated') {
                    // The identifier stabilizes display and equivalent parameter variants only.
                    return TournamentBalanceReplay::compare($b['balance'], $a['balance']) ?: strcmp($left, $right);
                }
            }
            foreach (['validation_eligible', 'complete', 'walk_forward_mean', 'walk_forward_min', 'walk_forward_coverage'] as $key) {
                $cmp = ($b[$key] ?? -1) <=> ($a[$key] ?? -1);
                if ($cmp) {
                    return $cmp;
                }
            }

            return strcmp($left, $right);
        });

        return $variants;
    }

    /** One frozen variant per learner. Only its final-window balance can affect the daily profit order. */
    public static function dailyProfit(array $candidates, bool $complete): array
    {
        $entries = [];
        $available = $complete;
        foreach ($candidates as $name => $candidate) {
            $balance = $candidate['holdout']['balance'] ?? ['status' => 'unavailable'];
            $available = $available && $balance['status'] === 'evaluated';
            $entries[$name] = ['validation' => [
                'validation_eligible' => $candidate['validation']['validation_eligible'], 'balance' => $balance,
            ]];
        }
        $rank = array_keys(self::order($entries));
        $best = $rank[0] ?? null;
        $tied = [];
        if (! $available || $best === null || ! $entries[$best]['validation']['validation_eligible']) {
            $best = null;
        } else {
            foreach ($rank as $name) {
                if ($entries[$name]['validation']['validation_eligible'] && TournamentBalanceReplay::compare(
                    $entries[$name]['validation']['balance'], $entries[$best]['validation']['balance']) === 0) {
                    $tied[] = $name;
                }
            }
        }

        return [
            'profit_rank' => $rank, 'profit_leader' => count($tied) > 1 ? null : $best,
            'balance_tie' => count($tied) > 1 ? $tied : [],
        ];
    }

    /** Recompute the recorded order before presenting or publishing a daily result. */
    public static function selectedLeader(array $task, string $target, array $manifest): ?string
    {
        $policy = $manifest['thresholds']['action']['balance'] ?? null;
        if ($target === 'action' && $policy !== null) {
            foreach ($task['candidates'] ?? [] as $candidate) {
                foreach (['validation', 'holdout'] as $phase) {
                    if (($candidate[$phase]['balance']['status'] ?? null) === 'evaluated') {
                        TournamentProfit::assertResultPolicy($candidate[$phase]['balance'], $policy);
                    }
                }
            }
        }
        if ($target !== 'action' || ($manifest['comparison_version'] ?? null) !== DailyTournamentWindows::VERSION) {
            return $task['validation_leader'] ?? null;
        }
        if (($manifest['selection_policy'] ?? null) !== DailyTournamentWindows::SELECTION
            || ($manifest['thresholds']['action']['profit_window'] ?? null) !== DailyTournamentWindows::SELECTION) {
            throw new \RuntimeException('Incompatible daily selection policy.');
        }
        $profit = self::dailyProfit($task['candidates'], $task['complete_evaluation']);
        foreach ($profit as $key => $value) {
            if (! array_key_exists($key, $task) || $task[$key] !== $value) {
                throw new \RuntimeException('Daily profit evidence does not match the recorded ranking.');
            }
        }

        return $profit['profit_leader'];
    }

    public static function confirm(array $holdout, string $target, array $thresholds): array
    {
        $relative = self::usesRelativeQuality($thresholds);
        $reasons = [];
        if (($holdout['status'] ?? null) !== 'evaluated' || ! is_numeric($holdout['score'] ?? null)
            || ($relative ? ! RelativePrimaryQuality::measurable($holdout, $target) : $holdout['score'] < $thresholds['minimum_holdout_score'])) {
            $reasons[] = 'holdout_quality_not_established';
        }
        if (! is_numeric($holdout['coverage'] ?? null) || $holdout['coverage'] < $thresholds['minimum_holdout_coverage']) {
            $reasons[] = 'holdout_coverage_not_established';
        }
        if (! is_numeric($holdout['calibration_error'] ?? null) || $holdout['calibration_error'] > $thresholds['maximum_calibration_error']) {
            $reasons[] = 'holdout_calibration_not_established';
        }
        if ($target === 'action' && (($holdout['directional_predictions'] ?? 0) < $thresholds['minimum_directional_predictions']
                || ! is_numeric($holdout['directional_wilson_lower_95'] ?? null)
                || $holdout['directional_wilson_lower_95'] < $thresholds['minimum_directional_wilson_lower_95'])) {
            $reasons[] = 'holdout_directional_evidence_not_established';
        }

        if ($target === 'action' && isset($thresholds['balance'])) {
            if (! is_numeric($holdout['macro_f1'] ?? null)) {
                $reasons[] = 'missing_action_quality';
            }
            if (($holdout['balance']['status'] ?? null) !== 'evaluated') {
                $reasons[] = 'holdout_balance_unavailable';
            } else {
                TournamentProfit::assertResultPolicy($holdout['balance'], $thresholds['balance']);
            }
        }

        return ['holdout_confirmed' => $reasons === [], 'holdout_failed_gates' => $reasons];
    }
}
