<?php

namespace App\Domain\News;

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\FairTournamentRanking as Ranking;
use App\Domain\Intelligence\RelativePrimaryQuality as Quality;
use App\Domain\Intelligence\WeeklyTournament;
use App\Jobs\EvaluateNewsCandidate;
use Illuminate\Support\Facades\DB;

final class NewsTournament
{
    public static function enabled(): bool
    {
        return in_array(config('news.mode'), ['shadow', 'paper', 'live'], true);
    }

    public static function scope(object $run): array
    {
        return ['market_id' => $run->market_id, 'period' => $run->period, 'target' => $run->target];
    }

    public static function close(int $runId, string $reason, string $status = 'closed'): void
    {
        DB::transaction(function () use ($runId, $reason, $status) {
            DB::table('news_tournaments')->where('id', $runId)->update(['status' => $status, 'reason' => $reason, 'updated_at' => now()]);
            DB::table('news_predictions')->where('run_id', $runId)->update(['valid' => false]);
            if ($status !== 'retired') {
                DB::table('news_candidates')->where('run_id', $runId)->update(['artifact' => null]);
            }
        });
    }

    /** Called in the same transaction as withdrawal or revision of source evidence. */
    public function invalidate(int $observationId, int $remaining = 0): void
    {
        $o = DB::table('news_observations')->find($observationId);
        DB::table('news_inputs')->where('observation_id', $observationId)->delete();
        $affected = array_keys(array_filter(NewsEvaluation::TARGETS, fn ($spec) => ! ($spec[0] & $remaining)));
        DB::table('news_predictions')->where('observation_id', $observationId)->whereIn('target', $affected)->update(['valid' => false]);
        if (! $o) {
            return;
        }
        $runs = DB::table('news_tournaments')->where(['market_id' => $o->market_id, 'period' => $o->period])
            ->whereIn('status', ['validation', 'holdout', 'shadow', 'active', 'retired'])->whereIn('target', $affected)
            ->lockForUpdate()->get();
        foreach ($runs as $run) {
            $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
            if (in_array($observationId, $manifest['ids'], true) || in_array($observationId, $manifest['paired_ids'] ?? [], true)) {
                self::close($run->id, 'source_revision');
            }
        }
    }

    /** Advance durable stages. Dispatch may be retried even after a worker or broker restart. */
    public function dispatch(): void
    {
        if (! self::enabled()) {
            return;
        }
        $now = now()->getTimestampMs();
        $open = ['validation', 'holdout', 'shadow'];
        foreach (DB::table('news_tournaments')->whereIn('status', [...$open, 'retired'])->where('expires_ms', '<=', $now)->pluck('id') as $id) {
            // A promotion or rollback can race the initial scan.
            DB::transaction(function () use ($id, $open, $now) {
                $run = DB::table('news_tournaments')->lockForUpdate()->find($id);
                if ($run && in_array($run->status, [...$open, 'retired'], true) && $run->expires_ms <= $now) {
                    self::close($id, 'expired');
                }
            });
        }
        foreach (DB::table('news_tournaments')->where('status', 'shadow')->get() as $run) {
            app(NewsShadow::class)->review($run);
        }
        if (WeeklyTournament::intakeWindow()) {
            $slots = FairShadowSession::MAX_SESSIONS - DB::table('news_tournaments')->whereIn('status', $open)->count();
            if ($slots > 0) {
                $this->intake($slots);
            }
        }
        foreach (DB::table('news_tournaments')->whereIn('status', ['validation', 'holdout'])->get() as $run) {
            DB::transaction(fn () => $this->advance($run->id));
            $pending = DB::table('news_candidates')->where('run_id', $run->id)
                ->where('step', $run->status === 'validation' ? '<' : '=', 3)->get(['id', 'step']);
            foreach ($pending as $candidate) {
                EvaluateNewsCandidate::dispatch($candidate->id, $candidate->step);
            }
        }
    }

    private function intake(int $slots): void
    {
        $cutoff = now(WeeklyTournament::ZONE)->startOfDay()->addHours(8)->getTimestampMs();
        foreach (NewsEvaluation::TARGETS as $target => [$bit,$label,$availability]) {
            $groups = DB::table('news_observations as o')->select('o.market_id', 'o.period')
                ->whereColumn('o.'.$availability, '>=', 'o.c1_ms')->where('o.'.$availability, '<', $cutoff)
                ->whereNotNull('o.'.$label)->whereRaw('(o.mask & ?) <> 0', [$bit])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_tournaments as r')
                    ->whereColumn('r.market_id', 'o.market_id')->whereColumn('r.period', 'o.period')
                    ->where('r.target', $target)->where('r.cutoff_ms', $cutoff))
                ->groupBy('o.market_id', 'o.period')->havingRaw('count(*) >= 250')
                ->orderByRaw('max(o.published_ms) desc')->limit(2)->get();
            foreach ($groups as $group) {
                $scope = ['market_id' => $group->market_id, 'period' => $group->period, 'target' => $target];
                $rows = NewsEvaluation::rows($group->market_id, $group->period, $target, $cutoff);
                $sample = ComparisonDigest::hash($rows);
                $split = NewsEvaluation::split($rows, $sample, $cutoff);
                $plans = [];
                if ($split) {
                    foreach (NewsLearner::plans(count($split['folds'][0]['train'])) as $name => [$alg,$set]) {
                        foreach ([256, 128, 64] as $dimensions) {
                            if (NewsCapacity::available($alg, count($split['holdout']['train']), $dimensions)) {
                                $plans[$name] = [$alg, $set, $dimensions];
                                break;
                            }
                        }
                    }
                }
                $status = $plans ? 'validation' : 'skipped';
                $manifest = $plans ? [...$split, 'ids' => array_column($rows, 'id'), 'plans' => $plans, 'policy' => NewsEvaluation::policy()] : [];
                DB::transaction(function () use ($scope, $status, $sample, $manifest, $cutoff, $plans, $split) {
                    $runId = DB::table('news_tournaments')->insertGetId([...$scope, 'cutoff_ms' => $cutoff, 'sample' => $sample,
                        'manifest' => ComparisonDigest::encode($manifest), 'status' => $status,
                        'reason' => $plans ? null : ($split ? 'capacity' : 'insufficient_history'),
                        'expires_ms' => $cutoff + config('intelligence.max_model_age_days', 14) * NewsEvaluation::DAY,
                        'created_at' => now(), 'updated_at' => now()]);
                    foreach ($plans as $name => $plan) {
                        DB::table('news_candidates')->insert(['run_id' => $runId, 'name' => $name]);
                    }
                });
                if ($plans && --$slots <= 0) {
                    return;
                }
            }
        }
    }

    /** The run row serializes phase changes and fences late queue results. */
    public function advance(int $runId): void
    {
        $run = DB::table('news_tournaments')->lockForUpdate()->find($runId);
        if (! $run || ! in_array($run->status, ['validation', 'holdout'], true)) {
            return;
        }
        $entries = [];
        foreach (DB::table('news_candidates')->where('run_id', $runId)->get(['step', 'name', 'evidence']) as $c) {
            if ($c->step < ($run->status === 'validation' ? 3 : 4)) {
                return;
            }
            $item = json_decode($c->evidence, true, flags: JSON_THROW_ON_ERROR);
            if (! isset($item['skipped'])) {
                $entries[$c->name] = $item;
            }
        }
        if ($run->status === 'validation') {
            $selected = [];
            foreach (Ranking::order($entries) as $name => $entry) {
                $key = str_ends_with($name, '.NEWS_F5') ? 'market' : explode('.', $name)[0];
                $selected[$key] ??= $name;
            }
            $benchmark = $selected['market'] ?? null;
            unset($selected['market']);
            $leader = array_values($selected)[0] ?? null;
            if (! $benchmark || ! $leader || ! $entries[$leader]['validation']['validation_eligible']) {
                self::close($runId, 'validation_or_benchmark_unavailable');

                return;
            }
            DB::table('news_candidates')->where('run_id', $runId)->whereNotIn('name', [$benchmark, ...array_values($selected)])->update(['step' => 4]);
            DB::table('news_tournaments')->where('id', $runId)->update(compact('leader', 'benchmark') + ['status' => 'holdout', 'updated_at' => now()]);

            return;
        }
        $finalists = array_filter($entries, static fn ($item) => isset($item['holdout']));
        $leader = $finalists[$run->leader]['holdout'] ?? [];
        $market = $finalists[$run->benchmark]['holdout'] ?? [];
        $policy = NewsEvaluation::policy();
        $report = ['confirmation' => Ranking::confirm($leader, 'outcome', $policy['thresholds']),
            'relative' => Quality::research('outcome', $run->leader, $finalists, true),
            'market' => Quality::compare('outcome', $leader, $market, Quality::sameHoldout($leader, $market))];
        DB::table('news_tournaments')->where('id', $runId)->update(['report' => ComparisonDigest::encode($report)]);
        if (! $report['confirmation']['holdout_confirmed'] || ! $report['relative']['quality_gate_passed']
           || $report['market']['status'] !== 'better' || ! self::productionGate($leader, $finalists[$run->leader]['baseline'])) {
            self::close($runId, 'holdout_not_confirmed');

            return;
        }
        $incumbent = DB::table('news_tournaments')->where(self::scope($run))->where('status', 'active')->value('id');
        DB::table('news_tournaments')->where('id', $runId)->update(['status' => 'shadow', 'incumbent_id' => $incumbent,
            'shadow_ms' => now()->getTimestampMs(), 'updated_at' => now()]);
    }

    public static function productionGate(array $metrics, array $baseline, bool $prospective = false): bool
    {
        $policy = config('intelligence.outcome');

        return $metrics['macro_f1'] >= $policy['min_macro_f1'] && $metrics['coverage'] >= $policy['min_coverage']
            && ($prospective || $metrics['supported'] >= $policy['min_supported_predictions'])
            && $metrics['macro_f1'] >= $baseline['macro_f1'] + $policy['min_baseline_improvement'];
    }
}
