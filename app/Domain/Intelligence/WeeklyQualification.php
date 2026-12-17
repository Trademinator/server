<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Production authorization is derived from the paired ledger, never from historical rank alone. */
final class WeeklyQualification
{
    public function __construct(private FairShadowSession $shadows, private TournamentDispatchCandidates $candidates) {}

    public static function verdict(array $session): string
    {
        $m = $session['manifest'];
        if ($session['status'] !== 'closed' || $m['version'] !== FairShadowSession::VERSION
            || $m['target'] !== 'action' || $m['decision_policy'] !== SignalDecisionMatrix::VERSION
            || ! $session['complete_paired_evidence'] || ! $session['history_integrity_current']
            || ! $session['incumbent_still_current'] || ! FairShadowPaper::isBalanceExecution($session['paper']['basis'])
            || ! isset($session['paper']['accounts']['challenger'], $session['paper']['accounts']['incumbent'])) {
            return 'incomplete_or_invalid_evidence';
        }
        if (($session['relative_quality']['quality_gate_passed'] ?? null) !== true) {
            return 'directional_precision_not_established';
        }

        // Sales depend on the market. A complete paired path can legitimately have no sales.
        $comparison = FairShadowPaper::comparison($session['paper']['accounts']);

        return match ($comparison['leader']) {
            'challenger' => 'qualified',
            'incumbent' => 'incumbent_won_shadow',
            default => 'profit_and_inventory_tied',
        };
    }

    public static function summary(array $session): array
    {
        $m = $session['manifest'];
        $accounts = [];
        foreach ($session['paper']['accounts'] ?? [] as $arm => $wallet) {
            $accounts[$arm] = array_intersect_key($wallet, array_flip(['realized_profit', 'base', 'quote', 'equity', 'fees_quote', 'sells', 'drawdown']));
        }

        return [
            'algorithm' => $m['algorithm'], 'artifact' => $m['fit']['sha256'], 'baseline' => $m['incumbent']['algorithms']['action'],
            'run_report' => $m['run_report_sha256'], 'session_hash' => ComparisonDigest::hash($m),
            'ledger_sha256' => $session['ledger_sha256'], 'counts' => $session['counts'], 'quality' => $session['relative_quality'], 'balances' => $accounts,
            'comparison' => $session['paper']['comparison'] ?? null,
        ];
    }

    /** Verify the exact published challenger and pinned production model before writing private files. */
    public function authorize(string $cycleId): array
    {
        $cycle = DB::table('weekly_tournament_cycles')->where('cycle_id', $cycleId)->first();
        if (! config('intelligence.enabled') || ! WeeklyTournament::switchWindow() || $cycle === null || $cycle->state !== 'qualified') {
            throw new RuntimeException('Activation requires a pending qualified Saturday decision.');
        }
        $session = $this->shadows->inspect($cycle->session_id);
        $m = $session['manifest'];
        $event = DB::table('weekly_tournament_events')->where('cycle_id', $cycleId)
            ->where('state', 'qualified')->where('reason', 'qualified')->first();
        if ($event === null || ! hash_equals($event->sha256, hash('sha256', $event->evidence))
            || ! hash_equals($event->evidence, WeeklyTournament::evidence($cycle, self::summary($session)))
            || self::verdict($session) !== 'qualified' || ! self::fresh($m)
            || ($m['weekly_cycle'] ?? null) !== $cycleId || ($m['qualification'] ?? null) !== WeeklyTournament::POLICY
            || ($m['label_profile'] ?? null) !== app(AlgorithmicLabelSets::class)->profile($m['exchange'], $m['symbol'])
            || $m['run_id'] !== $cycle->run_id || $m['incumbent']['model_id'] !== $cycle->incumbent_id
            || $m['algorithm'] === $m['incumbent']['algorithms']['action']
            || ! WeeklyAction::supports($m['algorithm']) || ! $this->candidates->stillSelected($m)) {
            throw new RuntimeException('Stale, unmatched or no longer eligible weekly evidence.');
        }
        $source = $this->shadows->verifiedSource($cycle->run_id, 'action');
        $manifest = $source['manifest'];
        $cohort = $source['cohort'];
        $rules = FairShadowPaper::policy($manifest['thresholds']['action']['balance'], $cohort['symbol'], '5');
        if ($source['run']->market_key !== $cycle->market_key || $source['run']->report_sha256 !== $m['run_report_sha256']
            || $source['run']->cohort_sha256 !== $m['cohort_sha256'] || $source['leader'] !== $m['algorithm']
            || $m['variant_id'] !== $source['fit']['variant_id'] || $m['minimum_probability'] !== $source['fit']['minimum_probability']
            || ComparisonDigest::hash($source['pointer']) !== ComparisonDigest::hash($m['fit'])
            || ComparisonDigest::hash($m['paper']) !== ComparisonDigest::hash($rules)
            || ComparisonDigest::hash($m['incumbent']) !== ComparisonDigest::hash($manifest['incumbent'])
            || ComparisonDigest::hash($m['runtime']) !== ComparisonDigest::hash($manifest['runtime'])
            || $m['feature_keys'] !== $cohort['feature_keys'] || $m['feature_version'] !== $cohort['feature_version']
            || $m['normalization'] !== $cohort['normalization'] || $cohort['history_as_of_ms'] >= $m['published_at_ms']
            || $manifest['dataset_id'] !== $cycle->dataset_id || $m['period'] !== $cohort['period']
            || $m['exchange'] !== $cohort['exchange'] || $m['symbol'] !== $cohort['symbol']
            || $manifest['training_policy'] !== TournamentComparison::TRAINING_POLICY
            || $manifest['selection_policy'] !== TournamentBalanceComparison::selection($cohort)
            || $source['fit']['trained_until_ms'] >= $m['published_at_ms']
            || $source['fit']['trained_until_ms'] >= $cohort['targets']['action']['holdout']['test_from_ms']
            || ! FairTournamentRanking::usesRelativeQuality($manifest['thresholds']['action'])
            || $m['expected_candles'] !== $this->shadows->defaultCandles($m['period'])) {
            throw new RuntimeException('The fitted action or accounting contract changed.');
        }
        $model = $this->shadows->verifiedIncumbent($m);
        if (! ModelStore::isReadyReport($model) || $model['model_id'] !== $cycle->incumbent_id) {
            throw new RuntimeException('The current production model is ineligible.');
        }

        return [
            'cycle' => $cycle, 'model' => $model, 'session' => [...$session, 'dataset_id' => $manifest['dataset_id'], 'source_rows_sha256' => $manifest['source_rows_sha256']],
            'fit' => $source['encoded'],
            'holdout' => WeeklyAction::holdout($source['candidate']['holdout'], $cohort['targets']['action']['holdout']),
        ];
    }

    /** A completed comparison is usable for one Saturday, once, against exactly the same head. */
    public static function fresh(array $manifest): bool
    {
        $now = now()->getTimestampMs();

        return $manifest['last_decision_ms'] < $now && $now < $manifest['last_decision_ms'] + 7 * 86_400_000
            && $manifest['score_until_ms'] === $manifest['published_at_ms'] + 7 * 86_400_000;
    }

    /** Called from ModelStore inside the transaction holding the production head lock. */
    public function commit(string $id, ?array $current, array $approval): void
    {
        $cycle = $approval['cycle'];
        $m = $approval['session']['manifest'];
        $row = DB::table('fair_shadow_sessions')->where('session_id', $cycle->session_id)->lockForUpdate()->first();
        $run = DB::table('intelligence_tournament_runs')->where('run_id', $cycle->run_id)->lockForUpdate()->first();
        $session = $this->shadows->inspect($cycle->session_id);
        if (! config('intelligence.enabled') || ! WeeklyTournament::switchWindow() || ! self::fresh($m)
            || ($current['model_id'] ?? null) !== $cycle->incumbent_id || ! ModelStore::isReadyReport($current)
            || $row->status !== 'closed' || $run->status !== 'completed'
            || ! hash_equals($m['run_report_sha256'], hash('sha256', $run->report))
            || ! hash_equals($run->manifest_sha256, hash('sha256', $run->manifest))
            || self::verdict($session) !== 'qualified' || ! $this->candidates->stillSelected($m)
            || ComparisonDigest::hash(self::summary($session)) !== ComparisonDigest::hash(self::summary($approval['session']))) {
            throw new RuntimeException('Production state or evidence changed while activating the Action winner.');
        }
        WeeklyTournament::advance($cycle, 'activated', 'saturday_action_switch', self::summary($session), ['activated_id' => $id, 'health' => 'verified', 'checked_at' => now()]);
    }
}
