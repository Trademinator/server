<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\BackfillIntelligence;
use App\Domain\MarketData\CandleGapRepairs;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\MarketHistoryBackfill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BackfillOHLCV extends Command
{
    protected $signature = 'trademinator:backfill-ohlcv {--exchange=} {--symbol=} {--period=} {--audit} {--scheduled} {--status} {--resume} {--recover-boundaries}';

    protected $description = 'Queue resumable older OHLCV history for subscribed markets, or inspect and resume paused backfills';

    public function handle(MarketHistoryBackfill $history, CandleGapRepairs $gaps, BackfillIntelligence $intelligence): int
    {
        $exchange = $this->option('exchange');
        $symbol = $this->option('symbol');
        $period = $this->option('period');
        $recover = (bool) $this->option('recover-boundaries');
        if ($recover && (! $exchange || $this->option('status') || $this->option('resume'))) {
            $this->error('--recover-boundaries requires --exchange, without --status or --resume.');

            return self::FAILURE;
        }
        if (($period !== null && ! in_array($period, CandleTimeframe::SUPPORTED, true))
            || ($this->option('resume') && ($this->option('status') || ! $exchange || ! $symbol || ! $period))) {
            $this->error('Use a supported period. --resume requires --exchange, --symbol and --period, without --status.');

            return self::FAILURE;
        }
        if ($this->option('status')) {
            $rows = DB::table('market_history_backfills as history')
                ->join('markets', 'markets.market_id', '=', 'history.market_id')
                ->join('exchanges', 'exchanges.exchange_id', '=', 'markets.exchange_id')
                ->when($exchange !== null, fn ($query) => $query->where('exchanges.class', $exchange))
                ->when($symbol !== null, fn ($query) => $query->where('markets.symbol', $symbol))
                ->when($period !== null, fn ($query) => $query->where('history.period', $period))
                ->orderBy('exchanges.class')->orderBy('markets.symbol')->orderBy('history.period')
                ->select('exchanges.class as exchange', 'markets.symbol', 'history.*')->get();
            $this->line($rows->toJson(JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if (! config('history_backfill.enabled')) {
            $this->info('Historical backfill is disabled (HISTORY_BACKFILL_ENABLED=false).');

            return self::SUCCESS;
        }
        if (in_array(config('queue.default'), ['sync', 'null'], true)) {
            $this->error('Historical backfill requires a persistent queue connection (database or redis).');

            return self::FAILURE;
        }
        if ($recover) {
            $rewound = $history->recoverBoundaries($exchange, $symbol, $period);
            $this->info("Rewound {$rewound} paused boundary backfills to their oldest recorded candle.");
        }
        if ($this->option('audit')) {
            foreach ($gaps->feeds()->lazyById(100, 'market_id') as $feed) {
                try {
                    $gaps->scanFeed($feed);
                } catch (\Throwable $error) {
                    report($error);
                }
            }

            return self::SUCCESS;
        }
        $forceGapScan = $exchange !== null || $symbol !== null || $period !== null;
        $scheduled = $this->option('scheduled');
        $scanned = $scheduled ? $gaps->scanRecent() : $gaps->scan($exchange, $symbol, $period, $forceGapScan);
        $repairs = $gaps->dispatchDue($exchange, $symbol, $period);
        $this->info("Scanned {$scanned} market feeds and queued {$repairs} missing-candle repairs on the ".config('history_backfill.queue').' queue.');

        $count = $history->dispatchDue($exchange, $symbol, $period, (bool) $this->option('resume'));
        $this->info("Queued {$count} shared-market history backfills on the ".config('history_backfill.queue').' queue.');
        $builds = ! $scheduled || now()->minute % 15 === 0 ? $intelligence->dispatchDue($exchange, $symbol, $period) : 0;
        $this->info("Queued {$builds} backfill intelligence rebuild steps on the ".config('intelligence.queue').' queue.');

        return self::SUCCESS;
    }
}
