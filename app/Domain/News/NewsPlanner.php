<?php

namespace App\Domain\News;

use App\Jobs\MeasureNewsWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class NewsPlanner
{
    public function plan(array $catalogue, int $budget, bool $acquire): int
    {
        $now = now()->getTimestampMs();
        $sent = 0;
        if (config('platform.distributed')) {
            $queued = Queue::size(config('history_backfill.queue', 'history'));
            $budget = min($budget, max(1, 4 * $budget - $queued));
        }
        $windows = DB::table('news_windows')->where('due_ms', '<=', $now)->where('mask', '>', 0)
            ->orderByDesc('published_ms')->orderBy('id')->limit($budget)->get();
        foreach ($windows as $w) {
            $venues = $catalogue[$w->step_ms.':'.$w->phase_ms] ?? [];
            // A close may fall between two pages of the same market fan-out.
            $cursor = $w->cursor;
            foreach ([1, 2] as $n) {
                $boundary = $w->c0_ms + $n * $w->step_ms + 5000;
                if ($w->due_ms < $boundary && $boundary <= $now) {
                    $cursor = null;
                }
            }
            $exhausted = true;
            $active = DB::table('market_subscriptions as s')->whereColumn('s.market_id', 'm.market_id')->where('s.active', true);
            foreach ([true, false] as $live) {
                if (! $live && (! config('news.inactive') || ! $exhausted)) {
                    break;
                }
                $prefix = $live ? '0' : '1';
                if ($cursor && $cursor[0] > $prefix) {
                    continue;
                }
                $markets = DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
                    ->whereIn('e.class', array_keys($venues))->whereExists(clone $active, 'and', ! $live)
                    ->when($cursor && $cursor[0] === $prefix, fn ($q) => $q->where('m.market_id', '>=', substr($cursor, 1, 36)))
                    ->orderBy('m.market_id')->limit($budget + 2)->get(['m.market_id', 'e.class as venue']);
                foreach ($markets as $market) {
                    $periods = $venues[$market->venue];
                    sort($periods, SORT_STRING);
                    foreach ($periods as $p) {
                        $token = $prefix.$market->market_id.':'.$p;
                        if ($cursor && strcmp($token, $cursor) <= 0) {
                            continue;
                        }
                        if ($sent >= $budget) {
                            $exhausted = false;
                            break 2;
                        }
                        MeasureNewsWindow::dispatch($w->id, $market->market_id, $p, $live && $acquire)
                            ->onQueue(config('history_backfill.queue', 'history'));
                        $sent++;
                        $cursor = $token;
                    }
                }
            }
            $next = null;
            foreach ([1, 2] as $n) {
                $close = $w->c0_ms + $n * $w->step_ms + 5000;
                if ($close > $now && ($n === 1 || ($w->mask & 2))) {
                    $next = $close;
                    break;
                }
            }
            DB::table('news_windows')->where(['id' => $w->id, 'revision' => $w->revision, 'mask' => $w->mask])
                ->update(['due_ms' => $exhausted ? $next : $now, 'cursor' => $exhausted ? null : $cursor]);
            if ($sent >= $budget) {
                break;
            }
        }
        if ($sent < $budget) {
            $gaps = DB::table('news_gaps as g')->join('markets as m', 'm.market_id', '=', 'g.market_id')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
                ->where('g.retry_ms', '<=', $now)->orderBy('g.retry_ms')->limit($budget - $sent)->get(['g.*', 'e.class as venue']);
            foreach ($gaps as $gap) {
                foreach ($catalogue as $grid => $venues) {
                    if (! in_array($gap->period, $venues[$gap->venue] ?? [], true)) {
                        continue;
                    }
                    [$step,$phase] = explode(':', $grid);
                    $id = DB::table('news_windows')->where(['event_id' => $gap->event_id, 'step_ms' => $step, 'phase_ms' => $phase])->where('mask', '>', 0)->value('id');
                    if (! $id) {
                        continue;
                    }
                    MeasureNewsWindow::dispatch($id, $gap->market_id, $gap->period, $acquire)->onQueue(config('history_backfill.queue', 'history'));
                    $sent++;
                }
                DB::table('news_gaps')->where('id', $gap->id)->where('retry_ms', $gap->retry_ms)->update(['retry_ms' => $now + 300000]);
            }
        }

        return $sent;
    }
}
