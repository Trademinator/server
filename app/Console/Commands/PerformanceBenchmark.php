<?php

namespace App\Console\Commands;

use App\Domain\Features\IndicatorBenchmark;
use App\Domain\Intelligence\FairCandidateEvaluator;
use App\Domain\Intelligence\LearnerBenchmark;
use App\Domain\Intelligence\ModelStore;
use App\Domain\MarketData\CandleTimeframe;
use App\Repositories\TickerRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PerformanceBenchmark extends Command
{
    protected $signature = 'trademinator:performance-benchmark
      {--rows=256 : Synthetic training rows and candles (120 to 2000)}
      {--plans : Include read-only database EXPLAIN plans}
      {--exchange=kraken} {--symbol=BTC/USD} {--period=1m}
      {--json : Emit machine-readable diagnostics}';

    protected $description = 'Profile registered learners and technical indicators using synthetic data without publishing models';

    public function handle(LearnerBenchmark $learners, IndicatorBenchmark $indicators, TickerRepository $repository): int
    {
        $count = filter_var($this->option('rows'), FILTER_VALIDATE_INT);
        if ($count < 120 || $count > 2000 || ! in_array($this->option('period'), CandleTimeframe::SUPPORTED, true)) {
            $this->error('Use 120 to 2000 rows and a supported period.');

            return self::INVALID;
        }
        $report = ['runtime' => FairCandidateEvaluator::runtime(), 'rows' => $count, 'seed' => 731,
            'targets' => $learners->run($count), 'indicators' => $indicators->run($count)];
        if ($this->option('plans')) {
            $exchange = $this->option('exchange');
            $symbol = $this->option('symbol');
            $period = $this->option('period');
            $key = ModelStore::marketKey($exchange, $symbol, $period);
            $report['driver'] = DB::connection()->getDriverName();
            $report['plans'] = [
                ...$repository->historyPlans($exchange, $symbol, $period),
                'model_head' => DB::table('intelligence_heads')->where('market_key', $key)->select('model_id')->explain(),
                'tournament' => DB::table('tournament_evaluation_steps')->where('status', 'pending')->where('available_at', '<=', time())->orderBy('available_at')->limit(25)->explain(),
                'subscriptions' => DB::table('market_subscriptions as s')->join('markets as m', 's.market_id', '=', 'm.market_id')->where('m.symbol', $symbol)->where('s.active', true)->select('s.market_id')->explain(),
                'dashboard' => DB::table('market_feeds as f')->join('markets as m', 'm.market_id', '=', 'f.market_id')->where('f.selected_period', $period)->select('m.symbol')->limit(50)->explain(),
                'archive' => DB::table('archive_catalog')->where(compact('exchange', 'symbol', 'period'))->where('logical_type', 'tickers')->where('verification_state', 'verified')->orderByDesc('range_end_ms')->limit(1)->explain(),
            ];
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return self::SUCCESS;
    }
}
