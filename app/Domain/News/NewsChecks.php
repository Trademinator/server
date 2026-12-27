<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NewsChecks
{
    public function allowed(?array $row, string $mode): bool
    {
        return in_array($mode, ['paper', 'live'], true) && in_array(config('news.mode'), $mode === 'paper' ? ['paper', 'live'] : ['live'], true)
            && ($row['owned_by_this_instance'] ?? false) && ($row['permissions']['intelligence'] ?? false)
            && ($row['permissions'][$mode.'_trading'] ?? false)
            && in_array($row['subscription_id'], config('news.pilots', []), true);
    }

    /** A qualified C1 update supersedes only its own continuation estimate. */
    public function times(array $markets, int $now): array
    {
        if (! $markets) {
            return [];
        }
        $candidates = DB::table('news_predictions as p')
            ->join('news_tournaments as r', 'p.run_id', '=', 'r.id')->join('news_observations as o', 'o.id', '=', 'p.observation_id')
            ->join('news_events as e', 'o.event_id', '=', 'e.id')
            ->whereIn('o.market_id', $markets)->where('o.c2_ms', '>', $now - 305000)
            ->where(['e.active' => true, 'e.coverage' => 'verified', 'p.valid' => true, 'p.qualified' => true, 'p.mode' => config('news.mode'), 'r.status' => 'active'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('news_dirty as d')->whereColumn('d.event_id', 'o.event_id'))
            ->whereColumn('e.revision', 'o.revision')->whereColumn('o.published_ms', 'e.published_ms')
            ->whereColumn('p.target', 'r.target')->whereColumn('r.market_id', 'o.market_id')->whereColumn('r.period', 'o.period')
            ->where('p.predicted_ms', '<=', $now)->where('r.expires_ms', '>', $now)
            ->orderByDesc('p.predicted_ms')->limit(2048)->get(['o.id', 'o.market_id', 'o.mask', 'o.c0_ms', 'o.c1_ms', 'o.c2_ms',
                'p.target', 'p.predicted_ms', 'p.outcome', 'e.id as event_id', 'e.precision_ms', 'e.published_ms', 'e.first_seen_ms', 'e.coverage', 'e.active']);
        $times = [];
        $masks = [];
        foreach ($candidates->groupBy('id') as $oId => $group) {
            $o = $group->first();
            $step = $o->c1_ms - $o->c0_ms;
            if ($step < 1800000 || $step > 604800000 || $o->c2_ms !== $o->c1_ms + $step) {
                continue;
            }
            $key = $o->event_id.':'.$o->c0_ms.':'.$step;
            $event = clone $o;
            $event->id = $o->event_id;
            $masks[$key] ??= NewsWindows::evaluate($event, $step, $o->c0_ms % $step)[1];
            $valid = [];
            foreach ($group as $row) {
                if (! isset(NewsEvaluation::TARGETS[$row->target])) {
                    continue;
                }
                [$bit,,,$end] = NewsEvaluation::TARGETS[$row->target];
                if (! ($bit & $masks[$key] & $row->mask) || $row->predicted_ms < max($o->published_ms, $o->first_seen_ms)
                    || $row->predicted_ms >= ($row->target === 'T4' ? $o->c2_ms : $o->c1_ms)
                    || ($row->target === 'T4' && $row->predicted_ms < $o->c1_ms)) {
                    continue;
                }
                $valid[$row->target] ??= [$row->outcome, $row->$end + 5000];
            }
            if (isset($valid['T4'])) {
                unset($valid['T3']);
            }
            foreach ($valid as [$outcome,$at]) {
                if ($at + 300000 > $now && $at <= $now + 7 * 86400000 && in_array($outcome, ['super_bear', 'bear', 'bull', 'super_bull'], true)) {
                    $times[$o->market_id][$at] = true;
                }
            }
        }

        return $times;
    }

    public function appendix(array $snapshot, string $instance, array $request): ?array
    {
        if (($request['version'] ?? null) !== 1 || ($request['instance_id'] ?? null) !== $instance
            || ! is_array($request['markets'] ?? null) || count($request['markets']) > 100
            || ! is_array($request['acks'] ?? null) || count($request['acks']) > 100) {
            return null;
        }
        $now = now()->getTimestampMs();
        $accounts = array_column($snapshot['markets'], null, 'subscription_id');
        unset($accounts['']);
        if (! $accounts) {
            return ['version' => 1, 'server_ms' => $now, 'instructions' => []];
        }
        $requested = [];
        foreach ($request['markets'] as $m) {
            if (! is_array($m) || ! is_string($m['subscription_id'] ?? null) || ! Str::isUuid($m['subscription_id']) || ! is_int($m['next_regular_ms'] ?? null) || ! in_array($m['mode'] ?? null, ['live', 'paper'], true)) {
                continue;
            }
            $requested[$m['subscription_id']][$m['mode']] = $m['next_regular_ms'];
        }
        $ids = array_intersect(array_keys($requested), array_keys($accounts), config('news.pilots', []));
        $feeds = DB::table('market_subscriptions as s')->join('market_feeds as f', 's.market_id', '=', 'f.market_id')
            ->whereIn('s.market_subscription_id', $ids)->where('s.active', true)->get(['s.market_subscription_id', 's.market_id', 'f.selected_period']);
        $times = in_array(config('news.mode'), ['paper', 'live'], true) ? $this->times($feeds->pluck('market_id')->all(), $now) : [];
        $wanted = [];
        foreach ($feeds as $f) {
            $sub = $f->market_subscription_id;
            if (! $f->selected_period) {
                continue;
            }
            foreach ($requested[$sub] as $mode => $next) {
                if (! $this->allowed($accounts[$sub], $mode)) {
                    continue;
                }
                foreach ($times[$f->market_id] ?? [] as $at => $yes) {
                    if ($next <= $now || $at + 5000 >= $next) {
                        continue;
                    }
                    $wanted["$sub:$mode:$at"] = ['id' => (string) Str::uuid(), 'instance_id' => $instance, 'mode' => $mode, 'subscription_id' => $sub,
                        'exchange' => $accounts[$sub]['exchange'], 'symbol' => $accounts[$sub]['symbol'], 'selected_period' => $f->selected_period,
                        'execute_at_ms' => $at, 'expires_at_ms' => min($next, $at + 300000), 'revision' => 1, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        $acks = array_filter($request['acks'], fn ($v) => is_string($v) && Str::isUuid($v));

        return DB::transaction(function () use ($instance, $now, $wanted, $acks, $requested, $accounts) {
            $active = DB::table('news_deliveries')->where('instance_id', $instance)->whereIn('subscription_id', array_keys($accounts))
                ->where('expires_at_ms', '>', $now)->whereNull('fingerprint');
            if ($acks) {
                (clone $active)->whereIn('id', $acks)->update(['acked' => true, 'updated_at' => now()]);
            }
            foreach ((clone $active)->where('cancelled', false)->lockForUpdate()->get() as $row) {
                $key = "$row->subscription_id:$row->mode:$row->execute_at_ms";
                if (isset($wanted[$key]) && $wanted[$key]['selected_period'] === $row->selected_period) {
                    continue;
                }
                if (! isset($requested[$row->subscription_id][$row->mode]) && $this->allowed($accounts[$row->subscription_id], $row->mode)) {
                    continue;
                }
                DB::table('news_deliveries')->where('id', $row->id)->update(['cancelled' => true, 'acked' => false, 'revision' => $row->revision + 1, 'updated_at' => now()]);
            }
            if ($wanted) {
                DB::table('news_deliveries')->insertOrIgnore(array_values($wanted));
            }
            $instructions = [];
            foreach ($active->where('acked', false)->orderByDesc('cancelled')->orderBy('execute_at_ms')->limit(256)->get() as $row) {
                $instructions[] = ['action' => $row->cancelled ? 'cancel_signal_check' : 'schedule_signal_check'] + array_intersect_key((array) $row,
                    array_flip(['id', 'revision', 'mode', 'subscription_id', 'exchange', 'symbol', 'selected_period', 'execute_at_ms', 'expires_at_ms']));
            }

            return ['version' => 1, 'server_ms' => now()->getTimestampMs(), 'instructions' => $instructions];
        }, 3);
    }
}
