<?php

namespace App\Domain\News;

use App\Domain\MarketData\CandleTimeframe;
use ccxt\BaseError;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class HistoricalStudy
{
    public function __construct(private EventArchive $archive, private NewsHistory $reader, private CandleTimeframe $clock, private EventStudy $study) {}

    private function markets(): Builder
    {
        return DB::table('market_subscriptions as s')->join('markets as m', 's.market_id', '=', 'm.market_id')->join('exchanges as e', 'm.exchange_id', '=', 'e.exchange_id')->join('market_feeds as f', 'f.market_id', '=', 'm.market_id')->where('s.active', true)->whereNotNull('f.selected_period')->distinct()->select(['m.market_id', 'm.exchange_id', 'm.symbol', 'e.class as venue', 'f.selected_period as period']);
    }

    public function plan(): void
    {
        $now = now()->timestamp;
        foreach ($this->markets()->get() as $m) {
            if (! in_array($m->period, CandleTimeframe::SUPPORTED, true) || preg_match('/[My]$/', $m->period)) {
                continue;
            }
            $q = DB::table('sei_work')->where('market_id', $m->market_id);
            (clone $q)->where('period', '!=', $m->period)->delete();
            $ids = DB::table('sei_events')->whereNotIn('id', (clone $q)->select('event_id'))->orderByDesc('at')->limit(1000)->pluck('id');
            foreach ($ids->chunk(100) as $batch) {
                DB::table('sei_work')->insertOrIgnore($batch->map(fn ($id) => ['event_id' => $id, 'market_id' => $m->market_id, 'period' => $m->period, 'due' => $now])->values()->all());
            }
            $h = DB::table('market_history_backfills')->where(['market_id' => $m->market_id, 'period' => $m->period])->first();
            if (! $h || ! $h->history_revision) {
                continue;
            }
            $changes = DB::table('market_history_changes')->where('history_id', $h->history_id)->where('revision', '>', (int) (clone $q)->min('revision'))->selectRaw('min(from_ms) as lo,max(to_ms) as hi,count(*) as total,count(from_ms) as bounded')->first();
            $affected = DB::table('sei_events')->select('id');
            if ($changes->total && $changes->total === $changes->bounded) {
                $affected->whereBetween('at', [intdiv($changes->lo, 1000) - 90 * 86400, intdiv($changes->hi, 1000) + 120 * 86400]);
            }
            (clone $q)->whereIn('event_id', $affected)->where('revision', '<', $h->history_revision)->where('due', '>', $now)->where('state', '!=', 'running')->update(['due' => $now, 'attempts' => 0]);
            (clone $q)->where('revision', '<', $h->history_revision)->where('state', '!=', 'running')->update(['revision' => $h->history_revision]);
        }
    }

    public function run(bool $download = true): bool
    {
        $now = now()->timestamp;
        $w = DB::table('sei_work')->where('due', '<=', $now)->orderBy('due')->orderBy('id')->first();
        if (! $w) {
            return false;
        }
        $q = DB::table('sei_work')->where('id', $w->id);
        $lease = $now + 180;
        if (! (clone $q)->where('due', $w->due)->update(['due' => $lease, 'state' => 'running'])) {
            return true;
        }
        $q->where('due', $lease);
        $m = $this->markets()->where('m.market_id', $w->market_id)->first();
        $e = DB::table('sei_events')->find($w->event_id);
        if (! $e || ! $m || $m->period !== $w->period) {
            $q->delete();

            return true;
        }
        try {
            [$samples,$missing] = $this->measure($e, $m, $w, $download);
            DB::transaction(function () use ($samples, $missing, $q, $w, $now, $e) {
                if (! (clone $q)->lockForUpdate()->first()) {
                    return;
                }
                DB::table('sei_samples')->where('work_id', $w->id)->delete();
                if ($samples) {
                    DB::table('sei_samples')->insert($samples);
                }
                $retry = ($missing && $w->attempts < 3) || $e->at + 90 * 86400 > $now;
                $q->update(['state' => $missing ? 'partial' : ($samples ? 'measured' : 'waiting'), 'due' => $now + ($retry ? 86400 : 2592000), 'attempts' => $w->attempts + 1, 'missing' => $missing]);
            });
        } catch (\Throwable $error) {
            $q->update(['state' => 'failed', 'due' => $now + 86400, 'attempts' => $w->attempts + 1]);
            throw $error;
        }

        return true;
    }

    private function measure(object $e, object $m, object $w, bool $download): array
    {
        $n = json_decode($e->evidence, true, flags: JSON_THROW_ON_ERROR);
        $step = $e->at * 1000 - $this->clock->previous($e->at * 1000, $m->period);
        $grid = DB::table('news_intake_state')->where('key', "grid:$m->venue:$m->period")->value('value') ?? DB::table('tickers')->where(['exchange' => $m->venue, 'symbol' => $m->symbol, 'period' => $m->period])->max('microtimestamp');
        if ($grid === null && $step > 86400000) {
            return [[], 1];
        }
        $offset = (int) $grid % $step;
        $boundary = DB::table('market_history_backfills')->where(['market_id' => $m->market_id, 'period' => $m->period])->whereIn('reason', ['no_older_data', 'exchange_history_boundary', 'unix_epoch'])->value('oldest_candle_ms');
        $cache = [];
        $missing = [];
        $read = function (int $time) use (&$cache, &$missing, $step, $offset, $m, $boundary, &$download, $w) {
            $open = intdiv($time * 1000 - $offset, $step) * $step + $offset - $step;
            if (array_key_exists($open, $cache)) {
                return $cache[$open];
            }
            $window = (object) ['c0_ms' => $open, 'step_ms' => $step, 'phase_ms' => $offset, 'mask' => 1];
            [$bars] = $this->reader->load($m, $m->period, $window, false);
            if (! isset($bars[$open]) && $download && $open >= (int) $boundary && Cache::add("sei:gap:$m->market_id:$m->period:$open", true, $w->attempts >= 3 ? 2592000 : 86400)) {
                $download = false;
                try {
                    [$bars] = $this->reader->load($m, $m->period, $window, true);
                } catch (BaseError|\RuntimeException $ex) {
                    if ($ex instanceof QueryException) {
                        throw $ex;
                    }
                    // Keep usable local samples even if a venue declines this historical page.
                    $missing[$open] = true;
                }
            }
            if (! NewsMeasures::valid($bars[$open] ?? [])) {
                $missing[$open] = true;

                return $cache[$open] = null;
            }
            $first = $open;
            while ($first > $open - 5 * $step && NewsMeasures::valid($bars[$first - $step] ?? [])) {
                $first -= $step;
            }

            return $cache[$open] = [$bars[$open], $bars[$first]['open']];
        };
        $rows = [];
        $contexts = [];
        foreach ($this->archive->windows($n) as $phase => [$at,$finish,$v]) {
            if (($finish - $at) * 1000 < $step || ! ($base = $read($at)) || ! ($end = $read($finish))) {
                continue;
            }
            [$bar,$open] = $base;
            $contexts[$at] ??= $this->study->context($m->market_id, $at, $e->family);
            $x = $contexts[$at] + ['close' => $bar['close'], 'trend' => log((float) $bar['close'] / $open), 'range' => ($bar['high'] - $bar['low']) / $bar['close'], 'volume' => log1p((float) $bar['volume']), 'direct' => count(array_intersect($v['assets'] ?? [], explode('/', $m->symbol))) > 0, 'exchange_match' => ($v['exchange'] ?? null) === $m->venue, 'support' => $v['support'] ?? null, 'precision' => $v['precision'], 'event_family' => $e->family];
            $rows[] = ['work_id' => $w->id, 'category' => $e->category, 'phase' => $phase, 'anchor' => $at, 'available' => $finish, 'symbol' => $m->symbol, 'venue' => $m->venue, 'features' => json_encode($x, JSON_THROW_ON_ERROR), 'change' => (float) bcsub(bcdiv((string) $end[0]['close'], (string) $bar['close'], 24), '1', 24)];
        }

        return [$rows, count($missing)];
    }
}
