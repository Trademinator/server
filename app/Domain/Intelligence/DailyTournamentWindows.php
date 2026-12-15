<?php

namespace App\Domain\Intelligence;

use RuntimeException;

/** Tune on three prior 30-day periods. The final 30 days carry the only balance. */
final class DailyTournamentWindows
{
    public const VERSION = 'tournament-comparison-daily-v3';

    public const SELECTION = 'daily_three_prior_windows_then_30d_realized_profit_and_base_v1';

    private const DAY = 86400000;

    private const LENGTH = ResearchTournament::HISTORY_DAYS * self::DAY;

    public static function applies(array $cohort): bool
    {
        return ($cohort['version'] ?? null) === self::VERSION;
    }

    public static function targets(array $rows, int $sampleCount, string $hash, int $asOf): array
    {
        // Scoring rows are the prefix, followed by the older training rows. Keep their frozen indexes.
        $positions = array_column($rows, 'source_index');
        asort($positions, SORT_NUMERIC);
        $ordered = array_keys($positions);
        $start = max(0, $asOf - self::LENGTH);
        $last = null;
        foreach ($ordered as $i) {
            $at = $rows[$i]['decision_at_ms'];
            if (($last !== null && $at <= $last) || $at > $asOf || ($i < $sampleCount) !== ($at >= $start)) {
                throw new RuntimeException('Daily comparison dates or scoring boundary are inconsistent.');
            }
            $last = $at;
        }

        $targets = [];
        foreach (TournamentComparison::TARGETS as $target => $classes) {
            $timeKey = TournamentComparison::timeKey($target);
            $valid = $folds = [];
            $legacy = 0;
            $excluded = ['missing_label' => 0, 'invalid_label' => 0, 'missing_or_invalid_label_time' => 0,
                'immature_label' => 0, 'incomplete_fill_window' => 0];
            foreach ($ordered as $i) {
                $row = $rows[$i];
                $reason = TournamentComparison::exclusion($row, $target, $classes, $timeKey, $asOf);
                if ($reason === null && $target === 'action' && $asOf < $row['decision_at_ms'] + 2 * self::DAY) {
                    $reason = 'incomplete_fill_window';
                }
                if ($reason === null) {
                    $valid[] = $i;
                    $legacy += (int) ($target === 'action' && $row['action_time_basis'] === 'legacy_shared_timestamp');
                } elseif ($i < $sampleCount) {
                    $excluded[$reason]++;
                }
            }

            for ($back = 3; $back >= 0; $back--) {
                $begin = $start - $back * self::LENGTH;
                $end = $back === 0 ? $asOf : $begin + self::LENGTH;
                $train = $test = [];
                foreach ($valid as $i) {
                    $row = $rows[$i];
                    if ($row['decision_at_ms'] < $begin) {
                        $train[] = $i;
                    } elseif ($row['decision_at_ms'] < $end && ($back === 0 || $row[$timeKey] < $end)
                        && ($target !== 'action' || $end >= $row['decision_at_ms'] + 2 * self::DAY)) {
                        $test[] = $i;
                    }
                }
                $window = ['window_from_ms' => $begin, 'window_until_ms' => $end];
                if ($back === 0 && $target === 'action' && $test !== []) {
                    // All closeable decisions, even if the first or last has no finalized Action label.
                    $lastFill = $sampleCount - 1;
                    while ($lastFill >= 0 && $rows[$lastFill]['decision_at_ms'] + 2 * self::DAY > $asOf) {
                        $lastFill--;
                    }
                    $window['balance_first'] = 0;
                    $window['balance_last'] = $lastFill;
                }
                $folds[] = TournamentComparison::split($rows, $hash, $target, $timeKey, $train, $test, $window);
            }
            $holdout = array_pop($folds);
            $first = $holdout['train'][0] ?? null;
            $targets[$target] = [
                'classes' => $classes, 'label_time_key' => $timeKey, 'indices' => $holdout['test'],
                'excluded' => $excluded, 'legacy_action_times' => $legacy,
                'training_from_ms' => $first === null ? null : $rows[$first]['decision_at_ms'],
                'target_sha256' => ComparisonDigest::hash([self::VERSION, $hash, $target, array_column($folds, 'split_sha256'), $holdout['split_sha256']]),
                'holdout' => $holdout, 'folds' => $folds,
            ];
        }

        return $targets;
    }
}
