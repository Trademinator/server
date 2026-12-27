<?php

namespace App\Domain\News;

use App\Domain\MarketData\CandleTimeframe;
use App\Models\Market;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class NewsChart
{
    /**
     * T1 is the news-containing candle. Prefer a recorded, valid prediction
     * over its eventual measurement; never synthesize a prediction from history.
     */
    public function forSeries(Market $market, ?string $period, array $series): array
    {
        if (! in_array($period, CandleTimeframe::SUPPORTED, true) || $series === []) {
            return [];
        }

        $opens = array_map(fn (array $candle): int => (int) $candle['time'] * 1000, $series);
        $now = now()->getTimestampMs();
        $end = (new CandleTimeframe)->next(max($opens), $period);
        $selected = $this->observations($market)
            ->where('o.period', $period)
            ->whereIn('o.c0_ms', $opens)
            ->whereBetween('o.published_ms', [min($opens), min($now, $end - 1)])
            ->orderBy('o.c0_ms')->orderBy('o.event_id')->get();
        if ($selected->isEmpty()) {
            return [];
        }

        $markers = [];
        foreach ($selected->chunk(100) as $chunk) {
            $observations = $this->observations($market)
                ->whereIn('o.event_id', $chunk->pluck('event_id')->all())
                ->get();
            $predictions = [];
            foreach ($observations->pluck('id')->chunk(100) as $ids) {
                $rows = DB::table('news_predictions as p')
                    ->join('news_observations as o', 'o.id', '=', 'p.observation_id')
                    ->join('news_events as e', 'e.id', '=', 'o.event_id')
                    ->join('news_tournaments as r', 'r.id', '=', 'p.run_id')
                    ->whereIn('p.observation_id', $ids->all())
                    ->where(['p.target' => 'T1', 'p.valid' => true])
                    ->whereColumn('r.target', 'p.target')->whereColumn('r.market_id', 'o.market_id')
                    ->whereColumn('r.period', 'o.period')
                    ->whereIn('p.outcome', ['super_bear', 'bear', 'neutral', 'bull', 'super_bull'])
                    ->whereColumn('p.predicted_ms', '>=', 'e.first_seen_ms')
                    ->whereColumn('p.predicted_ms', '>=', 'o.published_ms')
                    ->whereColumn('p.predicted_ms', '<', 'o.c1_ms')
                    ->where('p.predicted_ms', '<=', $now)
                    ->orderByDesc('p.qualified')->orderByDesc('p.predicted_ms')->orderByDesc('p.id')
                    ->get(['p.observation_id', 'p.outcome', 'p.mode', 'p.qualified']);
                foreach ($rows as $row) {
                    $predictions[$row->observation_id] ??= $row;
                }
            }

            $evaluations = [];
            foreach ($observations as $row) {
                $prediction = $predictions[$row->id] ?? null;
                $measured = $row->available1_ms !== null && $row->available1_ms >= $row->c1_ms && $row->available1_ms <= $now;
                $action = self::action($prediction?->outcome ?? ($measured ? $row->t1 : null));
                if ($action === null) {
                    continue;
                }
                $evaluations[$row->event_id][$row->period] = [
                    'period' => $row->period,
                    'action' => $action,
                    'source' => $prediction ? 'prediction' : 'measured',
                    'mode' => $prediction?->mode,
                    'qualified' => $prediction ? (bool) $prediction->qualified : false,
                    'step_ms' => (int) $row->c1_ms - (int) $row->c0_ms,
                ];
            }
            foreach ($chunk as $row) {
                $all = $evaluations[$row->event_id] ?? [];
                $current = $all[$period] ?? null;
                if ($current === null) {
                    continue;
                }
                $directions = array_values(array_filter($all, fn (array $item): bool => $item['action'] !== 'hold'));
                usort($directions, fn (array $a, array $b): int => [$a['step_ms'], $a['period']] <=> [$b['step_ms'], $b['period']]);
                $markers[] = [
                    'id' => $row->event_id, 'time' => intdiv((int) $row->c0_ms, 1000), 'title' => $row->title,
                    'period' => $period, 'action' => $current['action'], 'source' => $current['source'],
                    'mode' => $current['mode'], 'qualified' => $current['qualified'],
                    'evaluations' => array_map(fn (array $item): array => array_diff_key($item, ['step_ms' => true]), $directions),
                ];
            }
        }

        return $markers;
    }

    private function observations(Market $market): Builder
    {
        return DB::table('news_observations as o')
            ->join('news_events as e', 'e.id', '=', 'o.event_id')
            ->where('o.market_id', $market->getKey())
            ->where('e.active', true)
            ->whereIn('e.coverage', config('news.partial_history') ? ['verified', 'partial'] : ['verified'])
            ->whereColumn('o.revision', 'e.revision')->whereColumn('o.published_ms', 'e.published_ms')
            ->whereRaw('(o.mask & 1) <> 0')
            ->whereColumn('o.published_ms', '>=', 'o.c0_ms')
            ->whereRaw('o.published_ms + e.precision_ms <= o.c1_ms')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_dirty as d')->whereColumn('d.event_id', 'o.event_id'))
            // Apply the first-candle isolation rule of NewsWindows even when
            // a newly arrived competing event is still awaiting analysis.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_events as other')
                ->where('other.active', true)->whereColumn('other.id', '!=', 'e.id')
                ->whereRaw('other.published_ms >= o.c0_ms - 86400000')
                ->whereColumn('other.published_ms', '<', 'o.c1_ms')
                ->whereRaw('other.published_ms + other.precision_ms > o.c0_ms'))
            ->select(['o.id', 'o.event_id', 'o.period', 'o.c0_ms', 'o.c1_ms', 'o.t1', 'o.available1_ms', 'e.title']);
    }

    private static function action(?string $outcome): ?string
    {
        return match ($outcome) {
            'bull', 'super_bull' => 'buy',
            'bear', 'super_bear' => 'sell',
            'neutral' => 'hold',
            default => null,
        };
    }
}
