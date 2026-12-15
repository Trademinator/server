<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Research-only frozen comparison inputs. The source is verified with a
 * disk-backed index; only the bounded sample is materialized in PHP.
 */
final class TournamentComparison
{
    public const VERSION = 'tournament-comparison-v1';

    public const TARGETS = [
        'outcome' => SemanticLabels::OUTCOMES,
        'action' => ['buy', 'hodl', 'sell'],
    ];

    public function __construct(private DatasetStore $datasets) {}

    /** Verify and prepare without writing anything. */
    public function prepare(string $datasetId, int $maxRows = ResearchTournament::DEFAULT_MAX_ROWS): array
    {
        if ($maxRows < 100 || $maxRows > 4000) {
            throw new InvalidArgumentException('Tournament sample cap must be between 100 and 4000.');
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
            $row = $dataset->at($position);
            $vector = NormalizedVector::from($row['vector'], $manifest['keys']);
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
            $rows[] = [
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
        $sampleHash = ComparisonDigest::hash($rows);
        $targets = [];
        foreach (self::TARGETS as $target => $classes) {
            $targets[$target] = $this->target($rows, $sampleHash, $target, $classes, $asOfMs);
        }

        return [
            'version' => self::VERSION, 'dataset_id' => $datasetId,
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
            'window_rows' => $eligibleCount, 'sample_limit' => $maxRows, 'sampled_rows' => count($rows),
            'sample_policy' => 'uniform_30_day_history_same_for_all_candidates',
            'missing_policy' => 'reject_invalid_features_exclude_unavailable_target_labels_record_legacy_action_time',
            'sample_sha256' => $sampleHash, 'rows' => $rows, 'targets' => $targets,
            'qualification' => 'research_only_not_production_evidence',
        ];
    }

    /** Persist exactly one immutable copy of a verified bounded comparison. */
    public function freeze(string $datasetId, int $maxRows = ResearchTournament::DEFAULT_MAX_ROWS): string
    {
        return $this->persist($this->prepare($datasetId, $maxRows));
    }

    /** @return array{market: string, reason?: string, hash?: string, balance?: array} */
    public function forEligibleDispatch(string $datasetId, int $maxRows, bool $preview): array
    {
        $cohort = $this->prepare($datasetId, $maxRows);
        $market = implode(' ', [$cohort['exchange'], $cohort['symbol'], $cohort['period']]);
        $check = app(TournamentBalanceComparison::class)->preflight($cohort, $preview);
        if (isset($check['reason'])) {
            return ['market' => $market, 'reason' => $check['reason']];
        }
        if ($preview) {
            return ['market' => $market];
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
        if (($cohort['version'] ?? null) !== self::VERSION || $cohort['dataset_id'] !== $record->dataset_id
            || self::marketKey($cohort) !== $record->market_key
            || $cohort['feature_version'] !== FeatureEngine::VERSION
            || $cohort['schema_version'] !== FeatureSchema::VERSION || $cohort['normalization'] !== NormalizedVector::VERSION
            || $cohort['label_definition']['version'] !== SemanticLabels::VERSION
            || $cohort['sampled_rows'] !== count($cohort['rows'])
            || count($cohort['rows']) > 4000 || ! hash_equals($cohort['sample_sha256'], ComparisonDigest::hash($cohort['rows']))) {
            throw new RuntimeException('Incompatible tournament comparison.');
        }
        foreach (self::TARGETS as $target => $classes) {
            // Verify target membership, chronology, and every split digest.
            $expected = $this->target($cohort['rows'], $cohort['sample_sha256'], $target, $classes, $cohort['history_as_of_ms']);
            if (ComparisonDigest::hash($cohort['targets'][$target]) !== ComparisonDigest::hash($expected)) {
                throw new RuntimeException('Tournament comparison split mismatch.');
            }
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
        $timeKey = $target === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms';
        $indices = [];
        $excluded = ['missing_label' => 0, 'invalid_label' => 0, 'missing_or_invalid_label_time' => 0, 'immature_label' => 0];
        $legacyTimes = 0;
        foreach ($rows as $index => $row) {
            if ($row[$target] === null) {
                $excluded['missing_label']++;
            } elseif (! in_array($row[$target], $classes, true)) {
                $excluded['invalid_label']++;
            } elseif (! is_int($row[$timeKey]) || $row[$timeKey] <= $row['decision_at_ms']) {
                $excluded['missing_or_invalid_label_time']++;
            } elseif ($row[$timeKey] > $asOfMs) {
                $excluded['immature_label']++;
            } else {
                $indices[] = $index;
                $legacyTimes += (int) ($target === 'action' && $row['action_time_basis'] === 'legacy_shared_timestamp');
            }
        }
        $cut = (int) floor(count($indices) * 0.8);
        $test = array_slice($indices, $cut);
        $holdout = $this->split($rows, $sampleHash, $target, $timeKey, array_slice($indices, 0, $cut), $test);
        $train = $holdout['train'];
        $warmup = (int) floor(count($train) * 0.4);
        $step = max(1, (int) floor((count($train) - $warmup) / 3));
        $folds = [];
        for ($i = 0; $i < 3; $i++) {
            $end = $warmup + $step * $i;
            $foldTest = array_slice($train, $end, $step);
            if ($foldTest !== []) {
                $folds[] = $this->split($rows, $sampleHash, $target, $timeKey, array_slice($train, 0, $end), $foldTest);
            }
        }

        return [
            'classes' => $classes, 'label_time_key' => $timeKey, 'indices' => $indices,
            'excluded' => $excluded, 'legacy_action_times' => $legacyTimes,
            'target_sha256' => ComparisonDigest::hash(['sample_sha256' => $sampleHash, 'target' => $target, 'indices' => $indices]),
            'holdout' => $holdout, 'folds' => $folds,
        ];
    }

    private function split(array $rows, string $sampleHash, string $target, string $timeKey, array $train, array $test): array
    {
        $cutoff = $test === [] ? null : $rows[$test[0]]['decision_at_ms'];
        $beforePurge = count($train);
        $train = array_values(array_filter($train, static fn (int $i): bool => $cutoff === null || $rows[$i][$timeKey] < $cutoff));
        $split = [
            'train' => $train, 'test' => $test, 'test_from_ms' => $cutoff,
            'test_until_ms' => $test === [] ? null : $rows[$test[array_key_last($test)]]['decision_at_ms'],
            'train_labels_available_by_ms' => $train === [] ? null : max(array_map(static fn (int $i): int => $rows[$i][$timeKey], $train)),
            'purged_rows' => $beforePurge - count($train),
        ];

        return [...$split, 'split_sha256' => ComparisonDigest::hash(['sample_sha256' => $sampleHash, 'target' => $target, ...$split])];
    }
}
