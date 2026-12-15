<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\Research\DatasetRows;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

/**
 * Scoring uses a bounded chronological sample. Training includes all earlier
 * examples whose target label was available before the first test decision.
 */
final class TournamentComparison
{
    public const VERSION = 'tournament-comparison-v2';

    public const TRAINING_POLICY = 'all_eligible_history_before_each_test_v1';

    private const LEGACY_VERSION = 'tournament-comparison-v1';

    public const TARGETS = [
        'outcome' => SemanticLabels::OUTCOMES,
        'action' => ['buy', 'hodl', 'sell'],
    ];

    public function __construct(private DatasetStore $datasets) {}

    /** Verify and prepare without writing anything. */
    public function prepare(string $datasetId, int $maxRows = ResearchTournament::DEFAULT_MAX_ROWS): array
    {
        if ($maxRows < 100 || $maxRows > 4000) {
            throw new InvalidArgumentException('Tournament scoring sample cap must be between 100 and 4000.');
        }
        [$manifest, $dataset] = $this->datasets->open($datasetId);
        if (($manifest['feature_version'] ?? null) !== FeatureEngine::VERSION
            || ($manifest['label_definition']['version'] ?? null) !== SemanticLabels::VERSION
            || ! FeatureSchema::modelCompatible(['keys' => $manifest['keys'], 'outcome' => ['schema' => $manifest['schema']]])) {
            throw new InvalidArgumentException('Tournament requires a current feature schema and label definition.');
        }
        $asOfMs = $manifest['as_of_ms'] ?? null;
        if (! is_int($asOfMs) || $asOfMs < 1) {
            throw new InvalidArgumentException('Invalid frozen dataset cutoff.');
        }
        $fromMs = max(0, $asOfMs - ResearchTournament::HISTORY_DAYS * 86_400_000);
        $first = null;
        $eligibleCount = 0;
        foreach ($dataset->metadata() as $entry) {
            if ($entry['decision_at_ms'] < $fromMs) {
                continue;
            }
            if ($entry['decision_at_ms'] > $asOfMs) {
                break;
            }
            $first ??= $entry['index'];
            $eligibleCount++;
        }

        // Equivalent to the original chronological floor-crossing sampler.
        // Positions are derived from the verified index, not a full slice.
        $sampleCount = min($maxRows, $eligibleCount);
        $rows = [];
        for ($n = 1; $n <= $sampleCount; $n++) {
            $position = $first + intdiv($n * $eligibleCount + $sampleCount - 1, $sampleCount) - 1;
            $rows[] = $this->normalize($dataset->at($position), $position, $manifest['keys']);
        }
        $sampleHash = ComparisonDigest::hash($rows);
        $daily = $manifest['period'] === '1d';
        $targets = [];
        $cutoffs = [];
        foreach (self::TARGETS as $target => $classes) {
            if ($daily) {
                $cutoffs[$target] = $fromMs;
            } else {
                $targets[$target] = $this->target($rows, $sampleHash, $target, $classes, $asOfMs);
                $cutoffs[$target] = $targets[$target]['holdout']['test_from_ms'];
            }
        }

        $this->appendTrainingRows($dataset, $manifest['keys'], $rows, $cutoffs, $asOfMs);
        $historyHash = $this->historyHash($rows, $sampleCount, $sampleHash);
        if ($daily) {
            $targets = DailyTournamentWindows::targets($rows, $sampleCount, $historyHash, $asOfMs);
        } else {
            $this->expandTraining($rows, $targets, $historyHash, $sampleCount, $asOfMs);
        }

        return [
            'version' => $daily ? DailyTournamentWindows::VERSION : self::VERSION, 'dataset_id' => $datasetId,
            'exchange' => $manifest['exchange'], 'symbol' => $manifest['symbol'], 'period' => $manifest['period'],
            'source_rows' => count($dataset), 'source_rows_sha256' => $manifest['rows_sha256'],
            'source_manifest_sha256' => ComparisonDigest::hash($manifest),
            'feature_version' => $manifest['feature_version'], 'schema' => $manifest['schema'], 'feature_keys' => $manifest['keys'],
            'schema_version' => FeatureSchema::VERSION, 'normalization' => NormalizedVector::VERSION,
            'label_definition' => $manifest['label_definition'],
            'action_label_analysis' => isset($manifest['action_label_analysis']) ? array_intersect_key($manifest['action_label_analysis'],
                array_flip(['status', 'from_ms', 'as_of_ms', 'history_policy', 'taker_fee', 'minimum_distance_observations', 'horizon', 'formula'])) : null,
            'source_missing_policy' => $manifest['missing_policy'] ?? null,
            'history_days' => ResearchTournament::HISTORY_DAYS, 'history_from_ms' => $fromMs, 'history_as_of_ms' => $asOfMs,
            'window_rows' => $eligibleCount, 'sample_limit' => $maxRows, 'sampled_rows' => $sampleCount,
            'sample_policy' => $daily ? DailyTournamentWindows::SELECTION : 'uniform_30_day_scoring_same_for_all_candidates',
            'training_policy' => self::TRAINING_POLICY, 'training_history_sha256' => $historyHash,
            'supplemental_rows' => count($rows) - $sampleCount,
            'missing_policy' => 'reject_invalid_features_exclude_unavailable_target_labels_record_legacy_action_time',
            'sample_sha256' => $sampleHash, 'rows' => $rows, 'targets' => $targets,
            'qualification' => 'research_only_not_production_evidence',
        ];
    }

    private function normalize(array $row, int $position, array $keys): array
    {
        $vector = NormalizedVector::from($row['vector'], $keys);
        $weights = $row['feature_weights'] ?? [];
        if (! is_array($weights) || ! array_is_list($weights) || ($weights !== [] && count($weights) !== count($vector))) {
            throw new InvalidArgumentException('Invalid comparison feature weights.');
        }
        foreach ($weights as $weight) {
            if ((! is_int($weight) && ! is_float($weight)) || ! is_finite((float) $weight) || $weight < 0 || $weight > 1) {
                throw new InvalidArgumentException('Invalid comparison feature weight.');
            }
        }
        $legacyActionTime = ! array_key_exists('action_label_available_at_ms', $row);

        return [
            'source_index' => $position,
            'decision_at_ms' => $row['decision_at_ms'],
            'label_available_at_ms' => $row['label_available_at_ms'],
            // Only an absent historic field can use the original fallback.
            // A present null is not a finalized Action label.
            'action_label_available_at_ms' => $legacyActionTime ? $row['label_available_at_ms'] : $row['action_label_available_at_ms'],
            'action_time_basis' => $legacyActionTime ? 'legacy_shared_timestamp' : 'explicit',
            'feature_weights' => $weights, 'vector' => $vector,
            'outcome' => $row['label'] ?? null, 'action' => $row['action_label'] ?? null,
        ];
    }

    /**
     * Preserve the scoring prefix, including unlabelled decisions used by the balance replay.
     * Append training-only rows once, even when both targets can use them. This includes
     * days before the scoring window and rows skipped by the scoring sampler.
     */
    private function appendTrainingRows(DatasetRows $dataset, array $keys, array &$rows, array $cutoffs, int $asOfMs): void
    {
        $until = max($cutoffs);
        if ($until === null) {
            return;
        }
        $sampled = array_flip(array_column($rows, 'source_index'));
        $initial = memory_get_usage();
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        foreach ($dataset->metadata() as $entry) {
            if ($entry['decision_at_ms'] >= $until) {
                break;
            }
            $index = $entry['index'];
            if (isset($sampled[$index])) {
                continue;
            }
            $row = $this->normalize($dataset->at($index), $index, $keys);
            foreach (self::TARGETS as $target => $classes) {
                if ($cutoffs[$target] !== null && $row['decision_at_ms'] < $cutoffs[$target]
                    && self::exclusion($row, $target, $classes, self::timeKey($target), $asOfMs) === null) {
                    $rows[] = $row;
                    break;
                }
            }
            // Reserve space for split indices, canonical JSON and worker inputs.
            // A history that cannot fit must be reported in full as unavailable.
            if (count($rows) % 256 === 0 && $limit > 0 && $initial + 5 * (memory_get_usage() - $initial) > $limit) {
                throw new OverflowException('Full tournament training history exceeds the available memory budget.');
            }
        }
    }

    public static function timeKey(string $target): string
    {
        return $target === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms';
    }

    public static function exclusion(array $row, string $target, array $classes, string $timeKey, int $asOfMs): ?string
    {
        return match (true) {
            $row[$target] === null => 'missing_label',
            ! in_array($row[$target], $classes, true) => 'invalid_label',
            ! is_int($row[$timeKey]) || $row[$timeKey] <= $row['decision_at_ms'] => 'missing_or_invalid_label_time',
            $row[$timeKey] > $asOfMs => 'immature_label',
            default => null,
        };
    }

    private function historyHash(array $rows, int $sampleCount, string $sampleHash): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, self::TRAINING_POLICY.$sampleHash);
        for ($i = $sampleCount; $i < count($rows); $i++) {
            hash_update($hash, ComparisonDigest::encode($rows[$i])."\n");
        }

        return hash_final($hash);
    }

    /** Choose all evaluation dates before expanding any training split. */
    private function expandTraining(array $rows, array &$targets, string $historyHash, int $sampleCount, int $asOfMs): void
    {
        $positions = array_column($rows, 'source_index');
        asort($positions, SORT_NUMERIC);
        foreach ($targets as $target => &$task) {
            $timeKey = $task['label_time_key'];
            $cutoff = $task['holdout']['test_from_ms'];
            $pool = [];
            foreach ($positions as $i => $_) {
                $row = $rows[$i];
                if ($cutoff === null || $row['decision_at_ms'] >= $cutoff) {
                    break;
                }
                if (self::exclusion($row, $target, $task['classes'], $timeKey, $asOfMs) === null) {
                    $pool[] = $i;
                    if ($i >= $sampleCount && $row[$timeKey] < $cutoff && $target === 'action' && $row['action_time_basis'] === 'legacy_shared_timestamp') {
                        $task['legacy_action_times']++;
                    }
                }
            }
            foreach ($task['folds'] as $ordinal => $fold) {
                $past = [];
                foreach ($pool as $i) {
                    if ($rows[$i]['decision_at_ms'] >= $fold['test_from_ms']) {
                        break;
                    }
                    $past[] = $i;
                }
                $task['folds'][$ordinal] = self::split($rows, $historyHash, $target, $timeKey, $past, $fold['test']);
            }
            $task['holdout'] = self::split($rows, $historyHash, $target, $timeKey, $pool, $task['holdout']['test']);
            $first = $task['holdout']['train'][0] ?? null;
            $task['training_from_ms'] = $first === null ? null : $rows[$first]['decision_at_ms'];
            $task['target_sha256'] = ComparisonDigest::hash(['training_history_sha256' => $historyHash,
                'target' => $target, 'indices' => $task['indices']]);
        }
        unset($task);
    }

    /** Persist exactly one immutable copy of a verified comparison. */
    public function freeze(string $datasetId, int $maxRows = ResearchTournament::DEFAULT_MAX_ROWS): string
    {
        return $this->persist($this->prepare($datasetId, $maxRows));
    }

    /** @return array{market: string, reason?: string, hash?: string, balance?: array, assumptions?: list<string>} */
    public function forEligibleDispatch(string $datasetId, int $maxRows, bool $preview): array
    {
        try {
            $cohort = $this->prepare($datasetId, $maxRows);
        } catch (OverflowException $error) {
            $source = $this->datasets->manifest($datasetId);

            return ['market' => implode(' ', [$source['exchange'], $source['symbol'], $source['period']]), 'reason' => $error->getMessage()];
        }
        $market = implode(' ', [$cohort['exchange'], $cohort['symbol'], $cohort['period']]);
        $check = app(TournamentBalanceComparison::class)->preflight($cohort, $preview);
        if (isset($check['reason'])) {
            return ['market' => $market, 'reason' => $check['reason']];
        }
        if ($preview) {
            return ['market' => $market, 'assumptions' => $check['balance']['rules']['assumptions'] ?? []];
        }

        return ['market' => $market, 'hash' => $this->persist($cohort), 'balance' => $check['balance']];
    }

    private function persist(array $cohort): string
    {
        $bytes = ComparisonDigest::encode($cohort);
        $hash = hash('sha256', $bytes);
        DB::transaction(function () use ($cohort, $hash, $bytes): void {
            $this->assertSource($cohort);
            DB::table('tournament_comparison_cohorts')->insertOrIgnore([
                'cohort_sha256' => $hash, 'dataset_id' => $cohort['dataset_id'],
                'market_key' => self::marketKey($cohort), 'payload' => $bytes, 'created_at' => now(),
            ]);
            // Detect an insertion failure or an inconsistent pre-existing row.
            $stored = DB::table('tournament_comparison_cohorts')->where('cohort_sha256', $hash)->first();
            if ($stored === null || $stored->dataset_id !== $cohort['dataset_id']
                || $stored->market_key !== self::marketKey($cohort) || ! hash_equals($hash, hash('sha256', $stored->payload))) {
                throw new RuntimeException('Could not persist verified tournament comparison.');
            }
        });

        return $hash;
    }

    /** Does not open the original source files. A pruned source cannot change a saved sample. */
    public function load(string $hash): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new InvalidArgumentException('Invalid comparison digest.');
        }
        $record = DB::table('tournament_comparison_cohorts')->where('cohort_sha256', $hash)->first();
        if ($record === null || ! hash_equals($hash, hash('sha256', $record->payload))) {
            throw new RuntimeException('Tournament comparison missing or checksum mismatch.');
        }
        $cohort = json_decode($record->payload, true, flags: JSON_THROW_ON_ERROR);
        $sampleCount = $cohort['sampled_rows'] ?? -1;
        $daily = DailyTournamentWindows::applies($cohort);
        $current = $daily || ($cohort['version'] ?? null) === self::VERSION;
        if ($daily && ($cohort['period'] !== '1d' || $cohort['sample_policy'] !== DailyTournamentWindows::SELECTION
            || $cohort['history_days'] !== ResearchTournament::HISTORY_DAYS
            || $cohort['history_from_ms'] !== max(0, $cohort['history_as_of_ms'] - ResearchTournament::HISTORY_DAYS * 86400000))) {
            throw new RuntimeException('Incompatible daily tournament windows.');
        }
        if ((! $current && ($cohort['version'] ?? null) !== self::LEGACY_VERSION) || $cohort['dataset_id'] !== $record->dataset_id
            || self::marketKey($cohort) !== $record->market_key
            || $cohort['feature_version'] !== FeatureEngine::VERSION
            || $cohort['schema_version'] !== FeatureSchema::VERSION || $cohort['normalization'] !== NormalizedVector::VERSION
            || $cohort['label_definition']['version'] !== SemanticLabels::VERSION
            || ! is_int($sampleCount) || $sampleCount < 0 || $sampleCount > 4000 || $sampleCount > $cohort['sample_limit']
            || $sampleCount + ($current ? $cohort['supplemental_rows'] : 0) !== count($cohort['rows'])
            || count($cohort['rows']) > $cohort['source_rows']) {
            throw new RuntimeException('Incompatible tournament comparison.');
        }
        $sample = array_slice($cohort['rows'], 0, $sampleCount);
        if (! hash_equals($cohort['sample_sha256'], ComparisonDigest::hash($sample))) {
            throw new RuntimeException('Tournament scoring sample mismatch.');
        }
        $expected = [];
        if (! $daily) {
            foreach (self::TARGETS as $target => $classes) {
                $expected[$target] = $this->target($sample, $cohort['sample_sha256'], $target, $classes, $cohort['history_as_of_ms']);
            }
        }
        if ($current) {
            $historyHash = $this->historyHash($cohort['rows'], $sampleCount, $cohort['sample_sha256']);
            if ($cohort['training_policy'] !== self::TRAINING_POLICY || ! hash_equals($historyHash, $cohort['training_history_sha256'])) {
                throw new RuntimeException('Tournament training history mismatch.');
            }
            if ($daily) {
                $expected = DailyTournamentWindows::targets($cohort['rows'], $sampleCount, $historyHash, $cohort['history_as_of_ms']);
            } else {
                $this->expandTraining($cohort['rows'], $expected, $historyHash, $sampleCount, $cohort['history_as_of_ms']);
            }
        }
        if (ComparisonDigest::hash($cohort['targets']) !== ComparisonDigest::hash($expected)) {
            throw new RuntimeException('Tournament comparison split mismatch.');
        }

        return $cohort;
    }

    /** Call inside a transaction before writing cohort/run records. */
    public function assertSource(array $cohort): void
    {
        $row = DB::table('research_datasets')->where('dataset_id', $cohort['dataset_id'])->lockForUpdate()->first(['manifest']);
        if ($row === null || ! hash_equals($cohort['source_manifest_sha256'],
            ComparisonDigest::hash(json_decode($row->manifest, true, flags: JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('Frozen comparison source identity changed or was removed.');
        }
    }

    public static function marketKey(array $cohort): string
    {
        return ModelStore::marketKey($cohort['exchange'], $cohort['symbol'], $cohort['period']);
    }

    public static function materialize(array $rows, array $indices): array
    {
        return array_map(static fn (int $index): array => $rows[$index], $indices);
    }

    private function target(array $rows, string $sampleHash, string $target, array $classes, int $asOfMs): array
    {
        $timeKey = self::timeKey($target);
        $indices = [];
        $excluded = ['missing_label' => 0, 'invalid_label' => 0, 'missing_or_invalid_label_time' => 0, 'immature_label' => 0];
        $legacyTimes = 0;
        foreach ($rows as $index => $row) {
            $reason = self::exclusion($row, $target, $classes, $timeKey, $asOfMs);
            if ($reason !== null) {
                $excluded[$reason]++;
            } else {
                $indices[] = $index;
                $legacyTimes += (int) ($target === 'action' && $row['action_time_basis'] === 'legacy_shared_timestamp');
            }
        }
        $cut = (int) floor(count($indices) * 0.8);
        $test = array_slice($indices, $cut);
        $holdout = self::split($rows, $sampleHash, $target, $timeKey, array_slice($indices, 0, $cut), $test);
        $train = $holdout['train'];
        $warmup = (int) floor(count($train) * 0.4);
        $step = max(1, (int) floor((count($train) - $warmup) / 3));
        $folds = [];
        for ($i = 0; $i < 3; $i++) {
            $end = $warmup + $step * $i;
            $foldTest = array_slice($train, $end, $step);
            if ($foldTest !== []) {
                $folds[] = self::split($rows, $sampleHash, $target, $timeKey, array_slice($train, 0, $end), $foldTest);
            }
        }

        return [
            'classes' => $classes, 'label_time_key' => $timeKey, 'indices' => $indices,
            'excluded' => $excluded, 'legacy_action_times' => $legacyTimes,
            'target_sha256' => ComparisonDigest::hash(['sample_sha256' => $sampleHash, 'target' => $target, 'indices' => $indices]),
            'holdout' => $holdout, 'folds' => $folds,
        ];
    }

    public static function split(array $rows, string $sampleHash, string $target, string $timeKey, array $train, array $test, array $window = []): array
    {
        $cutoff = $test === [] ? null : $rows[$test[0]]['decision_at_ms'];
        $boundary = $window['window_from_ms'] ?? $cutoff;
        $beforePurge = count($train);
        $train = array_values(array_filter($train, static fn (int $i): bool => $boundary === null || $rows[$i][$timeKey] < $boundary));
        $split = [
            ...$window,
            'train' => $train, 'test' => $test, 'test_from_ms' => $cutoff,
            'test_until_ms' => $test === [] ? null : $rows[$test[array_key_last($test)]]['decision_at_ms'],
            'train_labels_available_by_ms' => $train === [] ? null : max(array_map(static fn (int $i): int => $rows[$i][$timeKey], $train)),
            'purged_rows' => $beforePurge - count($train),
        ];

        return [...$split, 'split_sha256' => ComparisonDigest::hash(['sample_sha256' => $sampleHash, 'target' => $target, ...$split])];
    }
}
