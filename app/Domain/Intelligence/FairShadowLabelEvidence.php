<?php

namespace App\Domain\Intelligence;

use App\Domain\MarketData\CandleTimeframe;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\DB;

/** Read independent OHLCV-derived labels, never the tournament's held-out labels. */
final class FairShadowLabelEvidence
{
    public function __construct(private FinalizedShadowLabels $finalized, private AlgorithmicLabelSets $sets, private CandleTimeframe $timeframe) {}

    public function actionSet(array $manifest, int $asOf): ?array
    {
        $stream = array_intersect_key($manifest, array_flip(['exchange', 'symbol', 'period']));
        $row = DB::table('algorithmic_label_sets')->where($stream)->where('as_of_ms', '<=', $asOf)
            ->where('action_version', AlgorithmicLabelSets::ACTION_VERSION)
            ->where('outcome_version', SemanticLabels::VERSION)
            ->where('profile_sha256', $this->sets->profile($manifest['exchange'], $manifest['symbol']))
            ->orderByDesc('as_of_ms')->orderByDesc('history_revision')->first(['as_of_ms']);
        if ($row === null) {
            return null;
        }
        $revision = $this->sets->revision($manifest['exchange'], $manifest['symbol'], $manifest['period']);
        $set = $this->sets->find($manifest['exchange'], $manifest['symbol'], $manifest['period'], (int) $row->as_of_ms);
        if ($set === null) {
            return null;
        }
        foreach (['taker_fee', 'history_policy', 'formula'] as $field) {
            if (! isset($set['action'][$field], $manifest['action_label_analysis'][$field])
                || (string) $set['action'][$field] !== (string) $manifest['action_label_analysis'][$field]) {
                return null;
            }
        }

        return $revision === $this->sets->revision($manifest['exchange'], $manifest['symbol'], $manifest['period'])
            ? [...$set, 'verified_history_revision' => $revision] : null;
    }

    public function label(array $manifest, array $observation, ?array $actionSet, int $asOf): ?array
    {
        $decision = $observation['decision_at_ms'];
        // A historical correction can change the target or the original inputs.
        // Fail closed rather than combine incompatible evidence revisions.
        $revision = $this->sets->revision($manifest['exchange'], $manifest['symbol'], $manifest['period']);
        if (! $this->sets->unchangedThrough($manifest['exchange'], $manifest['symbol'], $manifest['period'],
            $asOf, $observation['history_revision'], $revision)) {
            return ['status' => 'invalid', 'actual' => null, 'available_at_ms' => $asOf, 'reason' => 'history_revision_changed'];
        }
        if ($manifest['target'] === 'outcome') {
            $label = $this->finalized->outcome($manifest['exchange'], $manifest['symbol'], $manifest['period'], $decision,
                $manifest['label_definition']['horizon'], $manifest['label_definition']['lookback'], $asOf);
            if ($label === null) {
                return null;
            }
            $label['source'] = 'independent_finalized_ohlcv_outcome';
        } else {
            if ($actionSet === null || ($actionSet['verified_history_revision'] ?? null) !== $revision) {
                return null; // Wait for independently generated immutable Action labels.
            }
            $stamp = $this->timeframe->previous($decision, $manifest['period']);
            $actual = $actionSet['action_labels'][$stamp] ?? null;
            $available = $actionSet['action_available_at_ms'][$stamp] ?? null;
            if (! is_string($actual) || ! is_int($available) || $available > $asOf || $available > $actionSet['as_of_ms']) {
                return null;
            }
            $label = ['actual' => $actual, 'available_at_ms' => $available, 'source' => 'independent_algorithmic_label_set',
                'label_set_id' => $actionSet['label_set_id'], 'label_set_sha256' => $actionSet['label_set_sha256'],
                'label_set_as_of_ms' => $actionSet['as_of_ms']];
        }
        if (! in_array($label['actual'], TournamentComparison::TARGETS[$manifest['target']], true)
            || $label['available_at_ms'] <= $decision || $label['available_at_ms'] <= $observation['recorded_at_ms']) {
            return [...$label, 'status' => 'invalid', 'reason' => 'label_already_mature_at_capture_or_invalid'];
        }

        return ['status' => 'scored', ...$label];
    }
}
