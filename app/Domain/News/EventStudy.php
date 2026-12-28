<?php

namespace App\Domain\News;

use App\Domain\MarketData\CandleTimeframe;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\DB;

final class EventStudy
{
    public function __construct(private TickerRepository $tickers, private CandleTimeframe $clock) {}

    public function run(): int
    {
        $now = now()->timestamp;
        $count = 0;
        $this->contexts = [];
        $this->training = [];
        $windows = DB::table('scheduled_windows as w')->join('scheduled_revisions as r', 'r.id', '=', 'w.revision_id')->where('due', '<=', $now)->orderBy('due')->orderBy('w.id')->limit(12)->get(['w.*', 'r.notice', 'r.category', 'r.event_id']);
        $deadline = microtime(true) + 18;
        foreach ($windows as $w) {
            if (str_starts_with($w->phase, 'pre') && $w->finish <= $now && (json_decode($w->notice, true)['precision'] ?? null) === 'block') {
                $current = DB::table('scheduled_revisions')->where('event_id', $w->event_id)->where('current', true)->value('notice');
                $notice = json_decode($current ?? '{}', true);
                if (! ($notice['executed'] ?? false)) {
                    $retry = ($notice['cancelled'] ?? false) || ($notice['postponed'] ?? false) ? null : $now + 300;
                    DB::table('scheduled_windows')->where('id', $w->id)->where('due', $w->due)->update(['due' => $retry]);

                    continue;
                }
            }
            $rows = DB::table('market_subscriptions as s')->join('markets as m', 's.market_id', '=', 'm.market_id')->join('exchanges as e', 'm.exchange_id', '=', 'e.exchange_id')->join('market_feeds as f', 'f.market_id', '=', 'm.market_id')->where('s.active', true)->whereNotNull('f.selected_period')->when($w->cursor, fn ($q) => $q->where('m.market_id', '>', $w->cursor))->distinct()->orderBy('m.market_id')->limit(64)->get(['m.market_id', 'm.symbol', 'e.class as venue', 'f.selected_period as period']);
            $cursor = null;
            foreach ($rows as $m) {
                try {
                    $this->sample($w, $m, $now);
                } catch (\Throwable $error) {
                    report($error);
                }
                $cursor = $m->market_id;
                $count++;
                if (microtime(true) > $deadline) {
                    break;
                }
            }
            unset($this->training[$w->id]);
            $more = count($rows) === 64 || ($cursor && $cursor !== $rows->last()->market_id);
            $due = $more ? $now : ($now < $w->finish ? ($now < $w->anchor + 300 ? min($w->finish, $w->anchor + 300) : $w->finish) : ($now < $w->finish + 1800 ? $now + 300 : null));
            DB::table('scheduled_windows')->where('id', $w->id)->where('due', $w->due)->where('finish', $w->finish)->update(['cursor' => $more ? $cursor : null, 'due' => $due]);
            if (microtime(true) > $deadline) {
                break;
            }
        }

        return $count;
    }

    private function bars(object $m, int $at, int $span): array
    {
        $end = $at * 1000;
        $step = $end - $this->clock->previous($end, $m->period);
        if ($step > $span * 1000) {
            return [];
        }
        $bars = [];
        foreach ($this->tickers->streamHistory($m->venue, $m->symbol, $m->period, max(0, $end - 6 * $step), $end) as $time => $bar) {
            $closed = $this->clock->next($time, $m->period);
            if ($closed <= $end && NewsMeasures::valid($bar)) {
                $bars[$closed] = $bar;
            }
        }
        if (! $bars || array_key_last($bars) <= $end - $step) {
            return [];
        }

        return array_values($bars);
    }

    private function sample(object $w, object $m, int $now): void
    {
        $key = ['market_id' => $m->market_id, 'window_id' => $w->id];
        $q = DB::table('scheduled_samples')->where($key);
        $sample = (clone $q)->first();
        if ($sample && ($sample->available || $now < $w->finish)) {
            return;
        }
        if ($sample) {
            $m->period = $sample->period;
        }
        $span = $w->finish - $w->anchor;
        if ($span <= 0) {
            return;
        }
        if (! $sample) {
            $bars = $this->bars($m, $w->anchor, $span);
            if (! $bars) {
                return;
            }
            $bar = end($bars);
            $n = json_decode($w->notice, true);
            $features = $this->context($m->market_id, $w->anchor, $n['family']) + ['close' => $bar['close'], 'trend' => log((float) $bar['close'] / $bars[0]['open']), 'range' => ($bar['high'] - $bar['low']) / $bar['close'], 'volume' => log1p((float) $bar['volume']), 'direct' => count(array_intersect($n['assets'] ?? [], explode('/', $m->symbol))) > 0, 'exchange_match' => ($n['exchange'] ?? null) === $m->venue, 'precision' => $n['precision'], 'event_family' => $n['family']];
            $forecast = $this->predict($w, $m, $features);
            DB::table('scheduled_samples')->insertOrIgnore($key + ['symbol' => $m->symbol, 'venue' => $m->venue, 'period' => $m->period, 'features' => json_encode($features, JSON_THROW_ON_ERROR), 'forecast' => json_encode($forecast, JSON_THROW_ON_ERROR)]);
            $base = $bar['close'];
        } else {
            $base = json_decode($sample->features, true)['close'];
        }
        if ($now < $w->finish) {
            return;
        }
        $bars = $this->bars($m, $w->finish, $span);
        if ($bars) {
            $q->whereNull('available')->update(['change' => (float) bcsub(bcdiv((string) end($bars)['close'], (string) $base, 24), '1', 24), 'available' => $now]);
        }
    }

    private array $contexts = [];

    private array $training = [];

    public function context(string $market, int $at, string $family): array
    {
        $key = $market.'|'.$at.'|'.$family;
        if (isset($this->contexts[$key])) {
            return $this->contexts[$key];
        }
        $range = [($at - 86400) * 1000, $at * 1000];
        $signal = DB::table('market_signals')->where('market_id', $market)->whereBetween('recorded_at_ms', $range)->orderByDesc('recorded_at_ms')->first(['action', 'payload']);
        $action = $signal?->action;
        $gecko = json_decode($signal?->payload ?? '{}', true)['coingecko_insight']['outcome'] ?? null;
        $overlap = DB::table('sei_events')->where('family', '!=', $family)->whereBetween('at', [$at - 86400, $at + 86400])->where(fn ($q) => $q->where('known', '<=', $at)->orWhere('at', '<=', $at))->count();
        $btc = DB::table('market_signals as s')->join('markets as m', 'm.market_id', '=', 's.market_id')->where('m.symbol', 'like', 'BTC/%')->whereBetween('s.recorded_at_ms', $range)->orderByDesc('s.recorded_at_ms')->orderBy('s.market_id')->value('s.action');
        $news = DB::table('news_predictions as p')->join('news_observations as o', 'o.id', '=', 'p.observation_id')->where('o.market_id', $market)->whereBetween('p.predicted_ms', $range)->where('p.valid', true)->whereColumn('o.version', 'p.version')->orderByDesc('p.predicted_ms')->value('p.outcome');

        return $this->contexts[$key] = ['overlap' => $overlap, 'btc' => match ($btc) {
            'buy' => 1,'sell' => -1,default => 0
        }, 'gecko' => match ($gecko) {
            'bull','super_bull' => 1,'bear','super_bear' => -1,default => 0
        }, 'coverage' => ['news' => $news !== null, 'action' => $action !== null, 'gecko' => $gecko !== null, 'btc' => $btc !== null], 'action' => match ($action) {
            'buy' => 1,'sell' => -1,default => 0
        }, 'news' => match ($news) {
            'bull','super_bull' => 1,'bear','super_bear' => -1,default => 0
        }];
    }

    private function predict(object $w, object $m, array $features): array
    {
        $rows = $this->training[$w->id] ??= (function () use ($w) {
            $live = DB::table('scheduled_samples as s')->join('scheduled_windows as w', 'w.id', '=', 's.window_id')->join('scheduled_revisions as r', 'r.id', '=', 'w.revision_id')->where('w.phase', $w->phase)->where('r.category', $w->category)->where('s.available', '<', $w->anchor)->where('r.event_id', '!=', $w->event_id)->orderByDesc('s.available')->limit(4000)->get(['s.symbol', 's.venue', 's.change', 's.features', 's.available', 'w.anchor']);

            $archive = DB::table('sei_samples')->where('category', $w->category)->where('phase', $w->phase)->where('available', '<', $w->anchor)->orderByDesc('available')->orderBy('work_id')->limit(4000)->get(['symbol', 'venue', 'change', 'features', 'available', 'anchor']);

            return $live->concat($archive)->unique(function ($row) {
                return json_decode($row->features, true)['event_family'].'|'.$row->symbol.'|'.$row->venue;
            });
        })();

        return $this->tournament($rows, $m, $features);
    }

    public function tournament(iterable $rows, object $market, array $query): array
    {
        $sets = ['specific' => [], 'currency' => [], 'general' => [], 'isolated' => []];
        foreach ($rows as $row) {
            $x = json_decode($row->features, true);
            $group = $x['event_family'];
            if ($group === $query['event_family']) {
                continue;
            }
            foreach (array_keys($sets) as $level) {
                if ($level === 'isolated' && ($x['overlap'] ?? 1) > 0) {
                    continue;
                }
                if ($level === 'specific' && ($market->venue !== $row->venue || $market->symbol !== $row->symbol)) {
                    continue;
                }
                if ($level === 'currency' && explode('/', $row->symbol)[0] !== explode('/', $market->symbol)[0]) {
                    continue;
                }
                $sets[$level][$group][] = ['x' => $x, 'y' => (float) $row->change, 'at' => $row->anchor, 'known' => $row->available];
            }
        }
        $winner = null;
        $report = [];
        foreach ($sets as $level => $groups) {
            $events = [];
            foreach ($groups as $items) {
                $x = [];
                foreach (['trend', 'range', 'volume', 'direct', 'exchange_match', 'news', 'action', 'overlap', 'btc', 'gecko'] as $name) {
                    $x[$name] = array_sum(array_column(array_column($items, 'x'), $name)) / count($items);
                }
                $events[] = ['x' => $x, 'y' => array_sum(array_column($items, 'y')) / count($items), 'at' => min(array_column($items, 'at')), 'known' => max(array_column($items, 'known'))];
            }
            usort($events, fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $report[$level] = ['events' => count($events), 'mean_return' => $events ? array_sum(array_column($events, 'y')) / count($events) : null];
            foreach (['mean', 'nearest', 'news', 'action', 'combined', 'context'] as $method) {
                $hits = $total = 0;
                foreach (array_slice($events, -30) as $test) {
                    $past = array_filter($events, fn (array $e): bool => $e['known'] < $test['at']);
                    if (count($past) < 4) {
                        continue;
                    }
                    $result = $this->estimate($past, $test['x'], $method);
                    $hits += (int) (($result <=> 0) === ($test['y'] <=> 0));
                    $total++;
                }
                $score = $total ? $hits / $total : 0;
                $report[$level][$method] = ['validation_events' => $total, 'accuracy' => $score];
                if (($level !== 'isolated' || ($query['overlap'] ?? 1) === 0) && $total >= 6 && $score > 0.5 && $score > ($winner['confidence'] ?? 0)) {
                    $winner = ['level' => $level, 'method' => $method, 'confidence' => $score, 'expected_return' => $this->estimate($events, $query, $method)];
                }
            }
        }

        return ['winner' => $winner, 'history' => $report, 'mode' => 'shadow', 'context' => array_intersect_key($query, array_flip(['news', 'action', 'direct', 'exchange_match']))];
    }

    private function estimate(array $events, array $x, string $method): float
    {
        if ($method !== 'mean') {
            $distance = static fn (array $e): float => abs($x['trend'] - $e['x']['trend']) + abs($x['range'] - $e['x']['range']) + 0.01 * abs($x['volume'] - $e['x']['volume']) + abs($x['direct'] - $e['x']['direct']) + abs($x['exchange_match'] - $e['x']['exchange_match'])
            + (in_array($method, ['news', 'combined', 'context'], true) ? abs(($x['news'] ?? 0) - $e['x']['news']) : 0)
            + (in_array($method, ['action', 'combined', 'context'], true) ? abs(($x['action'] ?? 0) - $e['x']['action']) : 0) + ($method === 'context' ? abs(($x['overlap'] ?? 0) - $e['x']['overlap']) + abs(($x['btc'] ?? 0) - $e['x']['btc']) + abs(($x['gecko'] ?? 0) - $e['x']['gecko']) : 0);
            usort($events, fn (array $a, array $b): int => $distance($a) <=> $distance($b));
            $events = array_slice($events, 0, 3);
        }

        return array_sum(array_column($events, 'y')) / count($events);
    }
}
