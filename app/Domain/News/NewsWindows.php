<?php

namespace App\Domain\News;

use ccxt\Exchange;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NewsWindows
{
    public static function changed(string $eventId): void
    {
        $old = DB::table('news_windows')->where('event_id', $eventId)->value('published_ms');
        $new = DB::table('news_events')->where('id', $eventId)->value('published_ms');
        // Only immediate neighbours can become isolated after a move or split.
        $todo = [$eventId => (int) $new];
        foreach (array_unique(array_filter([$old, $new])) as $time) {
            foreach (['<=' => 'desc', '>=' => 'asc'] as $op => $direction) {
                $q = DB::table('news_events')->where('active', true)->where('id', '!=', $eventId)
                    ->where('published_ms', $op, $time)->orderBy('published_ms', $direction);
                foreach ($q->limit(2)->get(['id', 'published_ms']) as $r) {
                    $todo[$r->id] = $r->published_ms;
                }
            }
        }
        ksort($todo);
        foreach ($todo as $id => $at) {
            DB::table('news_dirty')->upsert([['event_id' => $id, 'priority' => $at, 'token' => (string) Str::uuid()]], ['event_id']);
        }
    }

    public static function periods(string $exchange): array
    {
        if (! preg_match('/^[a-z][a-z0-9_]+$/D', $exchange)) {
            return [];
        }
        $class = 'ccxt\\'.$exchange;
        if (! is_subclass_of($class, Exchange::class)) {
            return [];
        }
        $client = new $class;
        if (($client->has['fetchOHLCV'] ?? false) !== true) {
            return [];
        }
        $periods = [];
        foreach (array_keys($client->timeframes ?? []) as $p) {
            if (! preg_match('/^([1-9][0-9]{0,5})([mhdw])$/D', $p, $m)) {
                continue;
            }
            $step = (int) $m[1] * ['m' => 60000, 'h' => 3600000, 'd' => 86400000, 'w' => 604800000][$m[2]];
            if ($step < 1800000 || $step > 604800000) {
                continue;
            }
            $anchor = Cache::remember("news:phase:$exchange:$p", 3600, static function () use ($exchange, $p) {
                $confirmed = DB::table('news_intake_state')->where('key', "grid:$exchange:$p")->value('value');
                if ($confirmed !== null) {
                    return (int) $confirmed;
                }
                $symbol = DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
                    ->join('market_subscriptions as s', 's.market_id', '=', 'm.market_id')
                    ->where('e.class', $exchange)->where('s.active', true)->value('m.symbol');

                return $symbol ? DB::table('tickers')->where(['exchange' => $exchange, 'symbol' => $symbol, 'period' => $p])->max('microtimestamp') ?? -1 : -1;
            });
            // Thursday epoch. Confirm the phase on receipt of every page.
            $periods[$p] = [$step, ($anchor >= 0 ? $anchor : ($p === '1w' ? 345600000 : 0)) % $step];
        }

        return $periods;
    }

    /** Learn a nonstandard native boundary only from three adjacent real candles. */
    public static function confirmGrid(string $venue, string $period, object $w, array $rows): bool
    {
        if (count($rows) < 3) {
            return false;
        }
        $step = $w->step_ms;
        $start = $w->c0_ms - 20 * $step;
        $opens = [];
        foreach ($rows as $row) {
            $t = (int) ($row['microtimestamp'] ?? 0);
            if ($t < $start || $t > $w->c0_ms + $step || ! NewsMeasures::valid($row)) {
                continue;
            }
            if ($t % $step === $w->phase_ms) {
                return false;
            }
            $opens[] = $t;
        }
        if (count($opens) < 3) {
            return false;
        }
        sort($opens, SORT_NUMERIC);
        foreach ($opens as $i => $at) {
            if ($i && $at - $opens[$i - 1] !== $step) {
                return false;
            }
        }
        $phase = $opens[0] % $step;
        $key = "grid:$venue:$period";
        DB::table('news_intake_state')->insertOrIgnore(['key' => $key, 'value' => (string) $phase]);
        if ((int) DB::table('news_intake_state')->where('key', $key)->value('value') !== $phase) {
            return false;
        }
        Cache::forget("news:phase:$venue:$period");
        Cache::forget("news:grids:$venue");
        self::changed($w->event_id);

        return true;
    }

    public static function catalogue(): array
    {
        $out = [];
        $exchanges = DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->distinct()->pluck('e.class');
        foreach ($exchanges as $venue) {
            $periods = Cache::remember('news:grids:'.$venue, 600, static fn () => self::periods($venue));
            foreach ($periods as $period => [$step,$phase]) {
                $out["$step:$phase"][$venue][] = $period;
            }
        }

        return $out;
    }

    public static function evaluate(object $event, int $step, int $phase): array
    {
        $at = (int) $event->published_ms;
        $c0 = $at - ($at - $phase) % $step;
        $reject = match (true) {
            ! $event->active => 'withdrawn',
            $event->coverage === 'pending' => 'pending',
            $at + max(1, $event->precision_ms) > $c0 + $step => 'ambiguous_time',
            $event->coverage !== 'verified' && ! config('news.partial_history') => 'partial',
            default => null
        };
        if ($reject) {
            return [$c0, 0, $reject];
        }
        $other = DB::table('news_events')->where('active', true)->where('id', '!=', $event->id)
            ->where('published_ms', '>=', $c0 - 86400000)->where('published_ms', '<', $c0 + 2 * $step)
            ->whereRaw('published_ms + precision_ms > ?', [$c0])->min('published_ms');
        if ($other === null) {
            return [$c0, 15, 'clear'];
        }

        return $other < $c0 + $step ? [$c0, 0, 'overlap_first'] : [$c0, 1, 'overlap_second'];
    }

    public function analyze(array $catalogue, int $limit): int
    {
        $dirty = DB::table('news_dirty')->orderByDesc('priority')->limit($limit)->get();
        foreach ($dirty as $entry) {
            $event = DB::table('news_events')->find($entry->event_id);
            if (! $event) {
                continue;
            }
            foreach ($catalogue as $key => $venues) {
                [$step,$phase] = array_map('intval', explode(':', $key));
                [$c0,$mask,$reason] = self::evaluate($event, $step, $phase);
                $query = DB::table('news_windows')->where(['event_id' => $event->id, 'step_ms' => $step, 'phase_ms' => $phase]);
                $old = $query->first();
                if ($old && $old->revision === $event->revision && $old->mask === $mask && $old->reason === $reason) {
                    continue;
                }
                $data = ['revision' => $event->revision, 'published_ms' => $event->published_ms, 'c0_ms' => $c0, 'mask' => $mask, 'reason' => $reason, 'checked_at' => now(),
                    'due_ms' => $mask ? now()->getTimestampMs() : null, 'cursor' => null];
                if ($old) {
                    $query->update($data);
                    $affected = DB::table('news_observations')->where('event_id', $event->id)->where('c0_ms', $old->c0_ms)
                        ->where('c1_ms', $old->c0_ms + $step);
                    foreach ($affected->lazyById(100) as $obs) {
                        if (($obs->mask & $mask) === $obs->mask && $obs->published_ms === $event->published_ms) {
                            continue;
                        }
                        self::revoke($obs, $obs->published_ms === $event->published_ms ? $mask : 0);
                    }
                } else {
                    DB::table('news_windows')->insert($data + ['event_id' => $event->id, 'step_ms' => $step, 'phase_ms' => $phase]);
                }
            }
            if (! $event->active) {
                DB::table('news_gaps')->where('event_id', $event->id)->delete();
            }
            DB::table('news_dirty')->where('event_id', $event->id)->where('token', $entry->token)->delete();
        }

        return count($dirty);
    }

    public static function revoke(object $obs, int $mask): void
    {
        DB::transaction(function () use ($obs, $mask) {
            DB::table('news_observations')->where('id', $obs->id)->update(['mask' => $mask, 'updated_at' => now()]);
            app(NewsTournament::class)->invalidate($obs->id, $mask);
        }, 3);
    }
}
