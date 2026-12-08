<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Compare the actual pinned automatic production learner, not a newly fitted proxy. */
final class FairIncumbentComparison
{
    public function __construct(private ModelStore $models, private ProductionTargetSelector $targets) {}

    public function pin(array $cohort): array
    {
        $row = DB::table('intelligence_heads as h')
            ->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
            ->where('h.market_key', TournamentComparison::marketKey($cohort))
            ->first(['m.model_id', 'm.sha256', 'm.created_at', 'h.updated_at', 'm.report']);
        if ($row === null) {
            return ['status' => 'unavailable', 'reason' => 'no_published_incumbent'];
        }
        $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
        $published = max((int) strtotime($row->created_at), (int) strtotime($row->updated_at)) * 1000;

        return [
            'status' => 'pinned', 'model_id' => $row->model_id, 'artifact_sha256' => $row->sha256,
            'publication_or_activation_ms' => $published,
            'trained_as_of_ms' => $report['trained_as_of_ms'] ?? null,
            'available_at_ms' => $report['available_at_ms'] ?? null,
            'dataset_id' => $report['dataset_id'] ?? null,
            'algorithms' => [
                'outcome' => ProductionTargetSelector::storedIdentity($report, 'outcome'),
                'action' => ProductionTargetSelector::storedIdentity($report, 'action'),
            ],
            'model_age_days' => KnowledgeWindow::days(),
            'basis' => 'pinned_automatic_target_not_production_fusion',
        ];
    }

    public function evaluate(array $pin, array $cohort, string $target, float $minimum, int $deadlineNs): array
    {
        $split = $cohort['targets'][$target]['holdout'];
        $unavailable = static fn (string $reason): array => [
            'status' => 'unavailable', 'reason' => $reason,
            'model_id' => $pin['model_id'] ?? null, 'split_sha256' => $split['split_sha256'],
            'score' => null, 'coverage' => null,
            'basis' => 'pinned_automatic_target_not_production_fusion',
        ];
        if ($pin['status'] !== 'pinned') {
            return $unavailable($pin['reason']);
        }
        if ($split['test_from_ms'] === null || count($split['test']) < 5) {
            return $unavailable('insufficient_holdout');
        }
        foreach (['trained_as_of_ms', 'available_at_ms', 'publication_or_activation_ms'] as $field) {
            if (! is_int($pin[$field] ?? null) || $pin[$field] < 1) {
                return $unavailable('incumbent_chronology_unrecorded');
            }
            if ($pin[$field] >= $split['test_from_ms']) {
                return $unavailable('incumbent_not_available_before_holdout');
            }
        }
        if ($pin['trained_as_of_ms'] <= $split['test_until_ms'] - $pin['model_age_days'] * 86400000) {
            return $unavailable('incumbent_expired_within_holdout');
        }
        if ($target === 'action' && ($cohort['targets']['action']['legacy_action_times'] ?? 0) > 0) {
            return $unavailable('legacy_action_label_maturity_unverified');
        }
        if (hrtime(true) >= $deadlineNs) {
            return $unavailable('evaluation_budget_exhausted');
        }

        try {
            $record = DB::table('intelligence_models')->where('model_id', $pin['model_id'])->first(['sha256', 'market_key']);
            if ($record === null || ! hash_equals($pin['artifact_sha256'], $record->sha256)
                || $record->market_key !== TournamentComparison::marketKey($cohort)) {
                return $unavailable('incumbent_identity_changed');
            }
            $model = $this->models->forPrediction($pin['model_id']);
            if (($model['feature_version'] ?? null) !== FeatureEngine::VERSION
                || ($model['normalization'] ?? null) !== NormalizedVector::VERSION
                || ($model['validation_version'] ?? null) !== IntelligenceTrainer::VERSION
                || ($model['keys'] ?? null) !== $cohort['feature_keys']
                || ! ModelStore::rubixCompatible($model)
                || ($model['pattern_keys'] ?? []) !== [] || ($model['lead_lag_keys'] ?? []) !== []) {
                return $unavailable('incumbent_feature_contract_not_comparable');
            }
            if (($model[$target]['algorithmic']['status'] ?? null) !== 'ready'
                || ($model['trained_as_of_ms'] ?? null) !== $pin['trained_as_of_ms']
                || ($model['available_at_ms'] ?? null) !== $pin['available_at_ms']) {
                return $unavailable('incumbent_target_not_ready_or_metadata_mismatch');
            }
            if ($target === 'outcome') {
                if (ComparisonDigest::hash($model['label_definition'] ?? []) !== ComparisonDigest::hash($cohort['label_definition'])) {
                    return $unavailable('incumbent_outcome_label_definition_differs');
                }
            } else {
                $fee = $model['action_label_analysis']['taker_fee'] ?? null;
                $cohortFee = $cohort['action_label_analysis']['taker_fee'] ?? null;
                if (! is_numeric($fee) || ! is_numeric($cohortFee) || (string) $fee !== (string) $cohortFee) {
                    return $unavailable('incumbent_action_label_fee_not_comparable');
                }
                foreach (['formula', 'history_policy'] as $field) {
                    $recorded = $model['action_label_analysis'][$field] ?? null;
                    if (! is_string($recorded) || $recorded !== ($cohort['action_label_analysis'][$field] ?? null)) {
                        return $unavailable('incumbent_action_label_policy_not_comparable');
                    }
                }
            }
            // Bounded preflight: exact automatic inference streams the complete
            // knowledge for each observation. Never silently evaluate a subset.
            $rows = $model['knowledge_rows'] ?? null;
            if (! is_int($rows) || $rows < 1 || $rows * count($split['test']) > 20_000_000) {
                return $unavailable('incumbent_scan_budget_exceeded');
            }
            $classes = TournamentComparison::TARGETS[$target];
            $learner = $this->targets->forModel($model)->forTarget($target);
            $test = TournamentComparison::materialize($cohort['rows'], $split['test']);
            // The saved model must not contain any knowledge from the holdout.
            // Action timestamps may be later than the Outcome timestamp.
            $known = 0;
            foreach ($this->models->knowledge($model) as $row) {
                if (hrtime(true) >= $deadlineNs) {
                    return $unavailable('evaluation_budget_exhausted');
                }
                $known++;
                $at = $target === 'action' ? ($row['action_label_available_at_ms'] ?? null) : ($row['label_available_at_ms'] ?? null);
                if ($target === 'action' && ! in_array($row['action_label'] ?? null, $classes, true)) {
                    continue;
                }
                if (! is_int($at) || $at >= $split['test_from_ms']
                    || ($row['decision_at_ms'] ?? PHP_INT_MAX) >= $split['test_from_ms']) {
                    return $unavailable('incumbent_knowledge_overlaps_holdout_or_maturity_unknown');
                }
            }
            if ($known !== $rows) {
                return $unavailable('incumbent_knowledge_count_mismatch');
            }
            $points = [];
            $start = hrtime(true);
            foreach ($test as $row) {
                if (hrtime(true) >= $deadlineNs) {
                    return $unavailable('evaluation_budget_exhausted');
                }
                // These cohorts contain normalized base features only; the
                // automatic production path has no extra feature weights here.
                if ($row['feature_weights'] !== [] && count(array_filter($row['feature_weights'], static fn ($weight): bool => (float) $weight !== 1.0)) > 0) {
                    return $unavailable('incumbent_query_weights_not_comparable');
                }
                $prediction = $learner->predict($model, ['vector' => $row['vector'], 'weights' => []], $row['decision_at_ms']);
                if (hrtime(true) >= $deadlineNs) {
                    return $unavailable('evaluation_budget_exhausted');
                }
                $points[] = FairTournamentMetrics::observation($row, $target, $classes,
                    ($prediction['reason'] ?? null) === 'supported' ? ($prediction['votes'] ?? []) : [], $minimum);
            }

            return [
                ...FairTournamentMetrics::summarize($points, $target, $classes),
                'model_id' => $pin['model_id'], 'artifact_sha256' => $pin['artifact_sha256'],
                'algorithm' => $learner->id(), 'split_sha256' => $split['split_sha256'],
                'basis' => 'pinned_automatic_target_not_production_fusion',
                'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 1), 'observations' => $points,
            ];
        } catch (Throwable $error) {
            return $unavailable('incumbent_artifact_or_inference_failed') + ['error_class' => $error::class];
        }
    }
}
