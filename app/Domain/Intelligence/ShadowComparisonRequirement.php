<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Target-local, read-only planning advice. Keeping the existing production
 * policy is not promotion of a research fit, even when both use the same name.
 * Weekly decisions are persisted separately from this current advisory view.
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
        foreach (TournamentComparison::TARGETS as $target => $_) {
            foreach (DB::table(ModelStore::headTable($target).' as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
                ->whereIn('h.market_key', array_unique($marketKeys))->get([
                    'h.market_key', 'h.model_id', DB::raw("CASE WHEN JSON_VALID(m.report) THEN $projection ELSE NULL END AS summary"),
                ]) as $row) {
                try {
                    $report = json_decode($row->summary ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($report) || ! isset($report['exchange'], $report['symbol'], $report['period'])
                        || ModelStore::marketKey($report['exchange'], $report['symbol'], $report['period']) !== $row->market_key) {
                        continue;
                    }
                    $algorithm = ProductionTargetSelector::storedIdentity($report, $target);
                    $context[$row->market_key]['incumbents'][$target] = [
                        'model_id' => $row->model_id,
                        'algorithm' => is_string($algorithm) ? $algorithm : null,
                        'ready' => ModelStore::intelligenceReadiness($report)[$target]['ready']
                            && ($report['feature_version'] ?? null) === FeatureEngine::VERSION
                            && ($report[$target]['algorithmic']['status'] ?? null) === 'ready'
                            && ModelStore::supportsProductionTarget($report, $target),
                        'policy' => $report[$target]['algorithmic']['provenance']['policy'] ?? null,
                    ];
                } catch (Throwable) {
                    // Unknown readiness is not a reason to skip qualification.
                }
            }
        }
        foreach (DB::table('fair_shadow_sessions')->whereIn('market_key', array_unique($marketKeys))
            ->whereIn('status', ['collecting', 'draining'])->get(['session_id', 'run_id', 'market_key', 'target', 'status']) as $row) {
            $context[$row->market_key]['active'][$row->target] = (array) $row;
        }

        foreach (DB::table('weekly_tournament_cycles')->whereIn('market_key', array_unique($marketKeys))
            ->where('state', 'qualified')->get(['market_key', 'run_id', 'session_id', 'incumbent_id']) as $row) {
            $context[$row->market_key]['qualified'][$row->run_id] = (array) $row;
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
        $qualified = $market['qualified'][$row->run_id] ?? null;
        if ($target === 'action' && $qualified !== null && $qualified['incumbent_id'] === $incumbent['model_id']) {
            return $this->result('not_required', 'Evidence already sufficient — no repeat',
                'This exact run has a completed paired comparison. The Saturday switch rechecks the evidence and incumbent.',
                $incumbent, $qualified);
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
