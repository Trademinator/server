<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Target-local, read-only planning advice. Keeping the existing production
 * policy is not promotion of a research fit, even when both use the same name.
 * M5.4.7 will persist qualification decisions and automate the weekly cycle.
 */
final class ShadowComparisonRequirement
{
    public const VERSION = 'shadow-requirement-v1';

    public function context(array $marketKeys): array
    {
        if ($marketKeys === []) {
            return [];
        }
        $context = [];
        // Use the existing compact production readiness projection. Do not
        // hydrate artifacts, fit learners or query their knowledge sidecars.
        $projection = ModelStore::readinessReportSql('m.report');
        foreach (DB::table('intelligence_heads as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
            ->whereIn('h.market_key', array_unique($marketKeys))->get([
                'h.market_key', 'h.model_id', DB::raw("CASE WHEN JSON_VALID(m.report) THEN $projection ELSE NULL END AS summary"),
            ]) as $row) {
            try {
                $report = json_decode($row->summary ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($report) || ! isset($report['exchange'], $report['symbol'], $report['period'])
                    || ModelStore::marketKey($report['exchange'], $report['symbol'], $report['period']) !== $row->market_key) {
                    continue;
                }
                foreach (TournamentComparison::TARGETS as $target => $_) {
                    $algorithm = ProductionTargetSelector::storedIdentity($report, $target);
                    $context[$row->market_key]['incumbents'][$target] = [
                        'model_id' => $row->model_id,
                        'algorithm' => is_string($algorithm) ? $algorithm : null,
                        'ready' => ModelStore::isReadyReport($report)
                            && ($report['feature_version'] ?? null) === FeatureEngine::VERSION
                            && ($report[$target]['algorithmic']['status'] ?? null) === 'ready'
                            && ProductionTargetSelector::supports($target, $algorithm),
                        'policy' => $report[$target]['algorithmic']['provenance']['policy'] ?? null,
                    ];
                }
            } catch (Throwable) {
                // Unknown readiness is not a reason to skip qualification.
            }
        }
        foreach (DB::table('fair_shadow_sessions')->whereIn('market_key', array_unique($marketKeys))
            ->whereIn('status', ['collecting', 'draining'])->get(['session_id', 'run_id', 'market_key', 'target', 'status']) as $row) {
            $context[$row->market_key]['active'][$row->target] = (array) $row;
        }

        return $context;
    }

    /**
     * A tournament has only a research leader, not an approved replacement.
     * The no-change result below applies exclusively to retaining the current
     * model/policy; it cannot authorize any new fit or different settings.
     */
    public function assess(array $run, string $target, array $context, bool $cohortError = false): array
    {
        $row = $run['row'];
        $market = $context[$row->market_key] ?? [];
        $incumbent = $market['incumbents'][$target] ?? null;
        $active = $market['active'][$target] ?? null;
        $task = $run['report']['tasks'][$target] ?? null;

        if ($active !== null) {
            return $this->result('active', 'Shadow already active', $active['run_id'] === $row->run_id
                ? 'Continue the existing session; do not launch a duplicate.'
                : 'Another run has an active session for this market, period and target. Review its evidence separately; do not launch a duplicate.',
                $incumbent, $active);
        }
        if ($run['kind'] !== 'fair' || $row->status !== 'completed' || ! is_array($task) || $cohortError
            || ! ($task['complete_evaluation'] ?? false)) {
            return $this->result('pending', 'Shadow decision pending', 'Incomplete or unverified fair evidence. No replacement or qualification exemption established.', $incumbent);
        }
        $leader = $task['research_leader'] ?? null;
        if ($leader === null) {
            return $this->result('not_applicable', 'No challenger — no new shadow', 'No confirmed research leader; no replacement is proposed. Existing readiness rules still apply.', $incumbent);
        }
        if (! ($incumbent['ready'] ?? false)) {
            return $this->result('blocked', 'Qualification review needed', 'No ready approved incumbent is established by current metadata. Do not bypass qualification or manufacture a paired baseline.', $incumbent);
        }
        if ($leader === $incumbent['algorithm']) {
            return $this->result('not_required', 'Shadow not required — retain incumbent', 'The current approved algorithm is the confirmed leader. No additional shadow is needed to keep its existing production policy. A different fitted research artifact, material policy change or unverified retraining contract is not exempt.', $incumbent);
        }

        return $this->result('required', 'Shadow required for replacement', 'The confirmed research leader differs from the current automatic production algorithm. Prospective qualification is required before a replacement can be authorized.', $incumbent);
    }

    private function result(string $state, string $label, string $reason, ?array $incumbent, ?array $session = null): array
    {
        return [
            'version' => self::VERSION, 'state' => $state, 'label' => $label, 'reason' => $reason,
            'incumbent' => $incumbent, 'session_id' => $session['session_id'] ?? null,
            'basis' => 'current_metadata_advisory_not_promotion_decision',
        ];
    }
}
