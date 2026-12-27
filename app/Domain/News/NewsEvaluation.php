<?php

namespace App\Domain\News;

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\FairTournamentMetrics as Metrics;
use App\Domain\Intelligence\FairTournamentRanking as Ranking;
use App\Domain\Intelligence\ResearchAlgorithmParameters as Parameters;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Rubix\ML\Probabilistic;
use RuntimeException;

final class NewsEvaluation
{
    public const DAY = 86400000;

    // Non-overlap bit, finalized class, label availability, decision deadline.
    public const TARGETS = [
        'T1' => [1, 't1', 'available1_ms', 'c1_ms'],
        'T2' => [2, 't2', 'available2_ms', 'c2_ms'],
        'T3' => [4, 't3', 'available2_ms', 'c2_ms'],
        'T4' => [8, 't3', 'available2_ms', 'c2_ms'],
    ];

    public static function policy(): array
    {
        return ['features' => NewsFeatures::VERSION, 'thresholds' => Parameters::relativeThresholds('outcome'),
            'production' => config('intelligence.outcome'), 'metrics' => Metrics::VERSION];
    }

    private static function version(object $row, string $target): string
    {
        return $target === 'T4' ? ComparisonDigest::hash([$row->initial_hash, $row->update_hash]) : ($row->initial_hash ?? $row->version);
    }

    public static function rows(string $market, string $period, string $target, int $cutoff, ?array $ids = null): array
    {
        [$bit,$label,$availability,$close] = self::TARGETS[$target];
        $query = DB::table('news_observations')->where(['market_id' => $market, 'period' => $period])
            ->when($ids !== null, fn ($q) => $q->whereIntegerInRaw('id', $ids))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_dirty as d')->whereColumn('d.event_id', 'news_observations.event_id'))
            ->whereRaw('(mask & ?) <> 0', [$bit])->whereIn($label, SemanticLabels::OUTCOMES)
            ->where($availability, '<', $cutoff)->whereColumn($availability, '>=', $close)
            ->when($target === 'T4', fn ($q) => $q->whereNotNull('update_features'))
            ->orderBy('published_ms')->orderBy('id');
        $rows = [];
        foreach ($query->cursor() as $o) {
            $rows[] = ['id' => $o->id, 'version' => self::version($o, $target), 'decision_at_ms' => NewsFeatures::at($o, $target),
                'start' => $o->c0_ms, 'available' => (int) $o->$availability, 'outcome' => $o->$label];
        }

        return $rows;
    }

    /** Score the most recent usable window. Every fit also sees the older eligible history. */
    public static function split(array $rows, string $sample, int $cutoff): ?array
    {
        foreach ([30, 60, 90, 180, 365] as $days) {
            $recent = array_slice(array_keys(array_filter($rows, static fn ($r) => $r['decision_at_ms'] >= $cutoff - $days * self::DAY)), -2400);
            if (count($recent) < max(50, 5 * config('intelligence.outcome.min_supported_predictions', 25))) {
                continue;
            }
            $split = static function (array $test) use ($rows, $sample) {
                $i = $test[0];

                return TournamentComparison::split($rows, $sample, 'outcome', 'available', $i ? range(0, $i - 1) : [], $test,
                    ['window_from_ms' => min($rows[$i]['start'] + 1, $rows[$i]['decision_at_ms'])]);
            };
            $cut = (int) floor(.8 * count($recent));
            $holdout = $split(array_slice($recent, $cut));
            $train = array_values(array_intersect($recent, $holdout['train']));
            $warm = (int) floor(.4 * count($train));
            $step = intdiv(count($train) - $warm, 3);
            if (! $step) {
                continue;
            }
            $folds = [];
            for ($i = 0; $i < 3; $i++) {
                $folds[] = $split(array_slice($train, $warm + $step * $i, $step));
            }
            if (count($folds[0]['train']) >= 250) {
                return compact('days', 'holdout', 'folds');
            }
        }

        return null;
    }

    /** The sparse input cache is shared across learners, never the fitted vocabulary. */
    private static function records(array $rows, string $target): \Generator
    {
        $revised = $target === 'T4';
        foreach (array_chunk($rows, 32) as $chunk) {
            $ids = array_column($chunk, 'id');
            $cached = DB::table('news_inputs')->whereIn('observation_id', $ids)->where('revised', $revised)->get()->keyBy('observation_id');
            foreach ($chunk as $row) {
                $item = $cached->get($row['id']);
                if ($item && $item->version === $row['version']) {
                    $terms = json_decode(gzuncompress(base64_decode($item->payload, true)), true, flags: JSON_THROW_ON_ERROR);
                } else {
                    $o = DB::table('news_observations')->find($row['id']);
                    if (! $o || self::version($o, $target) !== $row['version']) {
                        throw new RuntimeException('Observation changed');
                    }
                    $terms = app(NewsFeatures::class)->extract($o, $target);
                    DB::table('news_inputs')->upsert([['observation_id' => $row['id'], 'revised' => $revised, 'version' => self::version($o, $target),
                        'payload' => base64_encode(gzcompress(json_encode($terms, JSON_THROW_ON_ERROR), 1)), 'created_at' => now(), 'updated_at' => now()]],
                        ['observation_id', 'revised'], ['version', 'payload', 'updated_at']);
                }
                yield $row['id'] => $terms;
            }
        }
    }

    public static function evaluate(object $run, object $candidate, array $manifest): array
    {
        $step = (int) $candidate->step;
        $split = $step === 3 ? $manifest['holdout'] : $manifest['folds'][$step];
        [$alg,$set,$dimensions] = $manifest['plans'][$candidate->name];
        $rows = self::rows($run->market_id, $run->period, $run->target, $run->cutoff_ms, $manifest['ids']);
        if (ComparisonDigest::hash($rows) !== $run->sample || $manifest['policy'] != self::policy()) {
            throw new RuntimeException('News sample or policy changed');
        }
        $train = TournamentComparison::materialize($rows, $split['train']);
        $test = TournamentComparison::materialize($rows, $split['test']);
        $transform = NewsFeatures::fit(self::records($train, $run->target), $set, $dimensions);
        $training = [];
        $indexed = array_column($rows, null, 'id');
        foreach (self::records($train, $run->target) as $id => $terms) {
            if (NewsFeatures::supports($terms, $set)) {
                $training[] = ['label' => $indexed[$id]['outcome'], 'vector' => NewsFeatures::vector($transform, $terms)];
            }
        }
        $evidence = json_decode($candidate->evidence ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if (count($training) < NewsLearner::MINIMUM[$alg] || count(array_unique(array_column($training, 'label'))) < 2) {
            return ['step' => 4, 'evidence' => ComparisonDigest::encode([...$evidence, 'skipped' => 'insufficient_training_data'])];
        }
        if (! NewsCapacity::allows($alg, count($training), $dimensions)) {
            throw new RuntimeException('Capacity no longer available');
        }
        $fit = [$transform, NewsLearner::fit($alg, $training)];
        unset($training);
        $points = [];
        foreach (self::records($test, $run->target) as $id => $terms) {
            $points[] = Metrics::observation($indexed[$id], 'outcome', SemanticLabels::OUTCOMES, self::scores($fit, $terms), Parameters::MINIMUM_PREDICTION_PROBABILITY);
        }
        $metrics = Metrics::summarize($points, 'outcome', SemanticLabels::OUTCOMES);
        $metrics['split_sha256'] = $split['split_sha256'];
        $metrics['dimensions'] = $transform['dimensions'];
        $metrics['training'] = $transform['rows'];
        $baseline = Metrics::baseline($train, $test, 'outcome', SemanticLabels::OUTCOMES);
        unset($metrics['trace'],$baseline['trace']);
        $artifact = null;
        if ($step < 3) {
            $evidence['folds'][] = $metrics;
            $evidence['baselines'][] = $baseline;
            if ($step === 2) {
                $evidence['validation'] = Ranking::validate($evidence['folds'], $evidence['baselines'], 'outcome', $manifest['policy']['thresholds']);
            }
        } else {
            $evidence['holdout'] = $metrics + ['observations' => $points];
            $evidence['baseline'] = $baseline;
            if (in_array($candidate->name, [$run->leader, $run->benchmark], true)) {
                // Retain the exact evaluated fit. No refit using confirmation labels.
                $artifact = Crypt::encryptString(base64_encode(gzcompress(serialize([$run->sample, $candidate->name, $run->id, $fit]), 1)));
            }
        }

        return ['evidence' => ComparisonDigest::encode($evidence), 'artifact' => $artifact, 'step' => $step + 1];
    }

    public static function restore(object $run, string $name): array
    {
        $blob = DB::table('news_candidates')->where(['run_id' => $run->id, 'name' => $name])->value('artifact');
        // Authenticated application-owned bytes only. A copied artifact cannot change market or target.
        [$sample,$candidate,$id,$fit] = unserialize(gzuncompress(base64_decode(Crypt::decryptString($blob), true)));
        if ($sample !== $run->sample || $id !== $run->id || $candidate !== $name || ! $fit[1] instanceof Probabilistic) {
            throw new RuntimeException('Incompatible news fit');
        }

        return $fit;
    }

    public static function scores(array $fit, array $terms): array
    {
        [$transform,$model] = $fit;

        return NewsFeatures::supports($terms, $transform['set']) ?
            NewsLearner::scores($model, NewsFeatures::vector($transform, $terms)) : [];
    }
}
