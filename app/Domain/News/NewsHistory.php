<?php

namespace App\Domain\News;

use App\Domain\MarketData\CandleTimeframe;
use App\Models\Exchange;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class NewsHistory
{
    public function __construct(private TickerRepository $tickers) {}

    public function load(object $market, string $period, object $window, bool $download): array
    {
        $now = now()->getTimestampMs();
        $step = $window->step_ms;
        $start = $window->c0_ms - 20 * $step;
        $last = $window->c0_ms + $step * (($window->mask & 2) ? 1 : 0);
        $wanted = [];
        for ($t = $start; $t <= $last && $t + $step <= $now; $t += $step) {
            $wanted[$t] = true;
        }
        if (! $wanted || $start < 0) {
            return [[], false];
        }
        $where = ['market_id' => $market->market_id, 'period' => $period];
        $sparse = DB::table('news_candles')->where($where)->whereBetween('open_ms', [$start, array_key_last($wanted)]);
        $bars = [];
        foreach ((clone $sparse)->get() as $row) {
            $bars[$row->open_ms] = json_decode($row->bar, true, flags: JSON_THROW_ON_ERROR);
        }
        $ordinary = in_array($period, CandleTimeframe::SUPPORTED, true);
        if ($ordinary) {
            $retire = [];
            foreach ($this->tickers->streamHistory($market->venue, $market->symbol, $period, $start, array_key_last($wanted)) as $t => $bar) {
                if (! isset($wanted[$t]) || ! NewsMeasures::valid($bar)) {
                    continue;
                }
                if (isset($bars[$t])) {
                    $retire[] = $t;
                }
                $bars[$t] = $bar;
            }
            if ($retire) {
                $sparse->whereIn('open_ms', $retire)->delete();
            }
        }
        $missing = array_diff_key($wanted, $bars);
        if (! $download || ! $missing) {
            return [$bars, (bool) $missing];
        }
        // A single contiguous hole per pass. Other windows reuse this series.
        $from = array_key_first($missing);
        for ($to = $from; isset($missing[$to]); $to += $step) {
        }
        $cache = "news:gap:$market->market_id:$period:$from";
        if (Cache::has($cache)) {
            return [$bars, true];
        }
        $rows = NewsBudget::run(function () use ($market, $period, $ordinary, $from, $to, $step) {
            $client = app(ExchangeRepository::class);
            $client->setExchange(Exchange::findOrFail($market->exchange_id), ['timeout' => 10000], symbol: $market->symbol);
            $client->prepareCandleMarket($market->symbol);
            $n = intdiv($to - $from, $step);

            return $ordinary ? $client->fetchHistoryPage($market->symbol, $period, $from, $to, $n)
                : $client->fetchNewsPage($market->symbol, $period, $from, $n);
        });
        if (NewsWindows::confirmGrid($market->venue, $period, $window, $rows)) {
            return [$bars, true];
        }
        $added = [];
        foreach ($rows as $bar) {
            $t = (int) ($bar['microtimestamp'] ?? 0);
            if (! isset($missing[$t]) || $t >= $to || ! NewsMeasures::valid($bar)) {
                continue;
            }
            $data = array_intersect_key($bar, array_flip(['open', 'high', 'low', 'close', 'volume']));
            $added[$t] = $where + ['open_ms' => $t, 'bar' => json_encode($data, JSON_THROW_ON_ERROR)];
            $bars[$t] = $data;
        }
        if ($added) {
            DB::table('news_candles')->insertOrIgnore(array_values($added));
        } else {
            Cache::put($cache, true, 300);
        }

        return [$bars, (bool) array_diff_key($wanted, $bars)];
    }
}
