<?php

namespace App\Domain\News;

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\FairTournamentMetrics as Metrics;
use App\Domain\Intelligence\FairTournamentRanking as Ranking;
use App\Domain\Intelligence\RelativePrimaryQuality as Quality;
use App\Domain\Intelligence\ResearchAlgorithmParameters as Parameters;
use App\Domain\Intelligence\WeeklyTournament;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\DB;

final class NewsShadow
{
    private const COLLECT = 5 * NewsEvaluation::DAY;

    public function capture(): void
    {
        if (! NewsTournament::enabled()) {
            return;
        }
        $runs = DB::table('news_tournaments')->where('status', 'active')
            ->orWhere(fn ($q) => $q->where('status', 'shadow')->where('expires_ms', '>', now()->getTimestampMs()))
            ->orderBy('status')->get();
        foreach ($runs as $run) {
            try {
                $this->observe($run);
            } catch (\Throwable $e) {
                report($e);
                NewsTournament::close($run->id, 'prediction_error');
            }
        }
    }

    private function observe(object $run): void
    {
        $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['policy'] != NewsEvaluation::policy()) {
            NewsTournament::close($run->id, 'policy_changed');

            return;
        }
        $shadow = $run->status === 'shadow';
        $now = now()->getTimestampMs();
        if ($shadow && $now >= $run->shadow_ms + self::COLLECT) {
            return;
        }
        [$bit,$label] = NewsEvaluation::TARGETS[$run->target];
        $deadline = $run->target === 'T4' ? 'c2_ms' : 'c1_ms';
        $pending = DB::table('news_observations as o')->where(['market_id' => $run->market_id, 'period' => $run->period])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_dirty as d')->whereColumn('d.event_id', 'o.event_id'))
            ->whereNull($label)->whereRaw('(o.mask & ?) <> 0', [$bit])
            ->where($deadline, '>', $now)->whereBetween('published_ms', [$run->shadow_ms, $now])
            ->when($run->target === 'T4', fn ($q) => $q->whereNotNull('update_features')->where('c1_ms', '<=', $now)->where('available1_ms', '<=', $now))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_predictions as p')->where('p.run_id', $run->id)
                ->whereColumn('p.observation_id', 'o.id'))
            ->orderByDesc('published_ms')->limit(16)->get();
        if ($pending->isEmpty()) {
            return;
        }
        $fits = ['leader' => NewsEvaluation::restore($run, $run->leader)];
        if ($shadow) {
            $fits['market'] = NewsEvaluation::restore($run, $run->benchmark);
            if ($run->incumbent_id) {
                $current = DB::table('news_tournaments')->where('status', 'active')->find($run->incumbent_id);
                if (! $current) {
                    NewsTournament::close($run->id, 'incumbent_changed');

                    return;
                }
                $fits['incumbent'] = NewsEvaluation::restore($current, $current->leader);
            }
        }
        foreach ($pending as $observation) {
            try {
                $terms = app(NewsFeatures::class)->extract($observation, $run->target);
            } catch (\UnexpectedValueException) {
                // A newer article is waiting for its observation revision.
                continue;
            }
            $scores = array_map(static fn ($fit) => NewsEvaluation::scores($fit, $terms), $fits);
            $prediction = Metrics::prediction(SemanticLabels::OUTCOMES, $scores['leader'], Parameters::MINIMUM_PREDICTION_PROBABILITY);
            DB::transaction(function () use ($run, $observation, $prediction, $scores, $deadline, $shadow) {
                $current = DB::table('news_observations')->lockForUpdate()->find($observation->id);
                $locked = DB::table('news_tournaments')->lockForUpdate()->find($run->id);
                $at = now()->getTimestampMs();
                if (! $current || ! $locked || $current->version !== $observation->version || $locked->status !== $run->status
                    || $at >= $current->$deadline
                    || ($shadow && ($at >= $locked->expires_ms || $at >= $locked->shadow_ms + self::COLLECT))) {
                    return;
                }
                $mode = config('news.mode');
                DB::table('news_predictions')->insertOrIgnore([
                    'observation_id' => $current->id, 'run_id' => $run->id, 'version' => $current->version, 'target' => $run->target,
                    'mode' => $shadow ? 'shadow' : $mode, 'predicted_ms' => $at, 'outcome' => $prediction['predicted'],
                    'confidence' => $prediction['confidence'], 'evidence' => ComparisonDigest::encode($scores),
                    'qualified' => ! $shadow && $prediction['supported'] && in_array($mode, ['paper', 'live'], true),
                ]);
            });
        }
    }

    public function review(object $run): void
    {
        $now = now()->getTimestampMs();
        if ($now < $run->shadow_ms + self::COLLECT || ! WeeklyTournament::switchWindow()) {
            return;
        }
        DB::transaction(function () use ($run, $now) {
            $run = DB::table('news_tournaments')->lockForUpdate()->find($run->id);
            if (! $run || $run->status !== 'shadow' || $run->expires_ms <= $now) {
                return;
            }
            $incumbent = DB::table('news_tournaments')->where(NewsTournament::scope($run))->where('status', 'active')->lockForUpdate()->first();
            if ($run->incumbent_id !== ($incumbent->id ?? null) || json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR)['policy'] != NewsEvaluation::policy()) {
                NewsTournament::close($run->id, 'comparison_changed');

                return;
            }
            $summary = $this->measure($run, $now);
            if ($summary === null) {
                return;
            }
            $history = json_decode($run->report, true, flags: JSON_THROW_ON_ERROR);
            DB::table('news_tournaments')->where('id', $run->id)->update(['report' => ComparisonDigest::encode([...$history, 'prospective' => $summary])]);
            if (! $summary['passed']) {
                NewsTournament::close($run->id, 'prospective_not_confirmed');

                return;
            }
            // Re-open the authenticated bytes before handing this model to the live lane.
            try {
                NewsEvaluation::restore($run, $run->leader);
            } catch (\Throwable $e) {
                report($e);
                NewsTournament::close($run->id, 'invalid_artifact');

                return;
            }
            $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
            $manifest['paired_ids'] = DB::table('news_predictions')->where(['run_id' => $run->id, 'valid' => true])->pluck('observation_id')->all();
            if ($incumbent) {
                NewsTournament::close($incumbent->id, 'superseded', 'retired');
            }
            DB::table('news_tournaments')->where('id', $run->id)->update(['status' => 'active', 'manifest' => ComparisonDigest::encode($manifest), 'updated_at' => now()]);
        }, 3);
    }

    private function measure(object $run, int $now): ?array
    {
        [$bit,$label,$availability,$close] = NewsEvaluation::TARGETS[$run->target];
        $winner = DB::table('news_candidates')->where(['run_id' => $run->id, 'name' => $run->leader])->value('evidence');
        $class = json_decode($winner, true, flags: JSON_THROW_ON_ERROR)['baseline']['class'];
        $rows = DB::table('news_predictions as p')->leftJoin('news_observations as o', 'o.id', '=', 'p.observation_id')
            ->where('p.run_id', $run->id)->orderBy('p.predicted_ms')->get(['o.*', 'p.valid', 'p.evidence', 'p.predicted_ms']);
        $clean = $all = [];
        $missing = 0;
        foreach ($rows as $row) {
            if (! $row->id || $row->$label === null || $row->$availability === null || $now < $row->$availability) {
                if ($row->id && $now < $row->$close) {
                    return null;
                }
                $missing++;

                continue;
            }
            $scores = json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR);
            $scores['baseline'] = [$class => 1.0];
            foreach ($scores as $name => $probabilities) {
                $point = Metrics::observation(['decision_at_ms' => $row->predicted_ms, 'outcome' => $row->$label],
                    'outcome', SemanticLabels::OUTCOMES, $probabilities, Parameters::MINIMUM_PREDICTION_PROBABILITY);
                $all[$name][] = $point;
                if ($row->valid && ($row->mask & $bit)) {
                    $clean[$name][] = $point;
                }
            }
        }
        $summarize = static fn ($points) => Metrics::summarize($points, 'outcome', SemanticLabels::OUTCOMES);
        $metrics = array_map($summarize, $clean);
        $observed = array_map($summarize, $all);
        $leader = $metrics['leader'] ?? [];
        $passed = $missing === 0 && $leader && NewsTournament::productionGate($leader, $metrics['baseline'], true)
            && Ranking::confirm($leader, 'outcome', Parameters::relativeThresholds('outcome'))['holdout_confirmed']
            && Quality::compare('outcome', $leader, $metrics['market'], true)['status'] === 'better'
            && (! $run->incumbent_id || Quality::compare('outcome', $leader, $metrics['incumbent'], true)['status'] === 'better');

        return compact('metrics', 'observed', 'missing', 'passed');
    }

    /** Restore only the directly superseded, unexpired fit with intact source evidence. */
    public function rollback(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $run = DB::table('news_tournaments')->where('status', 'active')->lockForUpdate()->find($id);
            if (! $run || ! $run->incumbent_id) {
                return false;
            }
            $previous = DB::table('news_tournaments')->where(NewsTournament::scope($run))->where('status', 'retired')
                ->where('expires_ms', '>', now()->getTimestampMs())->lockForUpdate()->find($run->incumbent_id);
            if (! $previous || json_decode($previous->manifest, true, flags: JSON_THROW_ON_ERROR)['policy'] != NewsEvaluation::policy()) {
                return false;
            }
            NewsEvaluation::restore($previous, $previous->leader);
            NewsTournament::close($run->id, 'operator_rollback');
            DB::table('news_tournaments')->where('id', $previous->id)->update(['status' => 'active', 'reason' => 'restored', 'updated_at' => now()]);

            return true;
        });
    }
}
