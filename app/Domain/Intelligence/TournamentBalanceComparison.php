<?php

namespace App\Domain\Intelligence;

use App\Domain\Client\RiskFactorCalculator;
use App\Domain\MarketData\CandleProvenance;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\MarketCatalog;
use App\Helpers\Decimal;
use App\Models\Exchange;
use App\Repositories\TickerRepository;
use RuntimeException;
use Throwable;

final class TournamentBalanceComparison
{
    public const VERSION = 'action-client-balances-v3';

    public const PREVIOUS_VERSION = 'action-client-balances-v2';

    public const LEGACY_VERSION = 'action-client-balances-v1';

    public const NDAX_DERIVED_CAD = 'ndax_sol_cad_quantity_at_limit_rounded_up';

    public const NDAX_BASE_AT_LIMIT = 'ndax_cad_quantity_at_limit_rounded_up';

    public const CRYPTOCOM_USD = 'cryptocom_spot_usd_limit';

    public const SELECTION = 'qualified_validation_realized_profit_then_base_independent_holdout_v1';

    public const DISTRIBUTED = 'durable-steps-balance-v3';

    public function __construct(private MarketCatalog $catalog, private TickerRepository $tickers,
        private CandleTimeframe $clock, private RiskFactorCalculator $risk) {}

    public static function selection(array $cohort): string
    {
        return DailyTournamentWindows::applies($cohort) ? DailyTournamentWindows::SELECTION : self::SELECTION;
    }

    private static function replaySplits(array $cohort): array
    {
        $task = $cohort['targets']['action'];

        return DailyTournamentWindows::applies($cohort) ? [$task['holdout']] : [...$task['folds'], $task['holdout']];
    }

    /**
     * Only check inputs. Never train a candidate or inspect holdout scores here.
     *
     * @return array{reason: string}|array{balance: array}
     */
    public function preflight(array $cohort, bool $preview = false): array
    {
        $history = $this->historyProblem($cohort);
        if ($history !== null && ! $preview) {
            return ['reason' => $history];
        }

        $market = $this->marketRules($cohort);
        if ($history !== null || isset($market['reason'])) {
            return ['reason' => implode(', ', array_filter([$history, $market['reason'] ?? null]))];
        }

        $balance = $this->snapshot($cohort, $market);
        $task = $cohort['targets']['action'];
        foreach (self::replaySplits($cohort) as $index => $split) {
            $key = $split['split_sha256'];
            if (empty($balance['windows'][$key]) || isset($balance['missing'][$key])) {
                $name = $key === $task['holdout']['split_sha256'] ? 'holdout' : 'fold '.($index + 1);

                return ['reason' => "Action {$name} has missing or unverified execution candles"];
            }
        }

        return ['balance' => $balance];
    }

    private function historyProblem(array $cohort): ?string
    {
        $task = $cohort['targets']['action'];
        $required = ResearchAlgorithmParameters::relativeThresholds('action')['minimum_folds'];
        if (count($task['folds']) !== $required) {
            return 'Action needs '.$required.' validation folds, found '.count($task['folds']);
        }
        $splits = [...$task['folds'], $task['holdout']];
        foreach ($splits as $index => $split) {
            $problem = FairCandidateEvaluator::historyProblem(
                TournamentComparison::materialize($cohort['rows'], $split['train']),
                TournamentComparison::materialize($cohort['rows'], $split['test']),
                'action',
            );
            if ($problem !== null) {
                $name = $index === $required ? 'holdout' : 'fold '.($index + 1);

                return "Action {$name} has {$problem}";
            }
        }

        return null;
    }

    /** Resolve rules and prices once, outside the distributed start transaction. */
    public function freeze(array $cohort): array
    {
        return $this->snapshot($cohort, $this->marketRules($cohort));
    }

    /** @return array{rules: array}|array{reason: string} */
    private function marketRules(array $cohort): array
    {
        try {
            $exchange = Exchange::query()->where('class', $cohort['exchange'])->sole();
            $market = collect($this->catalog->forExchange($exchange)['symbols'])->firstWhere('value', $cohort['symbol']);
            if (! $market) {
                return ['reason' => 'market_rules_unavailable'];
            }

            return $this->rules($cohort, $market, explode('/', $cohort['symbol'])[1]);
        } catch (Throwable) {
            return ['reason' => 'market_rules_unavailable'];
        }
    }

    /** Freeze the installed accounting revision alongside the execution inputs. */
    private function snapshot(array $cohort, array $market): array
    {
        [$base,$quote] = explode('/', $cohort['symbol']);
        $meta = ['version' => self::VERSION, 'profit' => TournamentProfit::identity(),
            'initial_quote' => TournamentBalanceReplay::INITIAL, 'base_asset' => $base,
            'quote_asset' => $quote, 'policy' => 'two_order', 'slippage_bps' => '5', 'minimum_profit' => '0', 'volume_participation' => '0.01'];
        if (! isset($market['rules'])) {
            return $meta + ['status' => 'unavailable', 'reason' => 'market_rules_unavailable'];
        }
        $task = $cohort['targets']['action'];
        $windows = $missing = [];
        foreach (self::replaySplits($cohort) as $split) {
            $key = $split['split_sha256'];
            $cutoff = $key === $task['holdout']['split_sha256'] ? $cohort['history_as_of_ms'] : $task['holdout']['test_from_ms'];
            try {
                $windows[$key] = $this->window($cohort, $split, $cutoff);
            } catch (Throwable) {
                $missing[$key] = 'missing_or_unverified_candles';
            }
        }

        return $meta + ['status' => 'ready', 'rules' => $market['rules'], 'windows' => $windows, 'missing' => $missing];
    }

    /** @return array{rules: array}|array{reason: string} */
    private function rules(array $cohort, array $market, string $quote): array
    {
        $exchange = $cohort['exchange'];
        $symbol = $cohort['symbol'];
        $cryptoUsd = $exchange === 'cryptocom' && $quote === 'USD';
        $assumptions = [];
        if (isset($market['invalid_minimums'][0])) {
            return ['reason' => 'missing or invalid '.$market['invalid_minimums'][0]];
        }
        $fallback = config("exchange_fees.spot_fee_conventions.$exchange");
        $override = config("exchange_fees.taker_overrides.$exchange");
        $side = $market['fee_side'] ?? null;
        $feeBasis = 'ccxt';
        if ($side === null && in_array($symbol, $fallback['symbols'] ?? [], true)) {
            $side = $fallback['fee_side'] ?? null;
            $feeBasis = 'reviewed_symbol_convention';
        }
        if ($side === null && in_array($quote, $override['spot_fee_side_quote_currencies'] ?? [], true)) {
            $side = $override['spot_fee_side'] ?? null;
            $feeBasis = 'reviewed_quote_convention';
        }
        // Keep tournament assumptions local. The Client exchange API has its own approved scope.
        if ($side === null && $exchange === 'bitso') {
            // BTC/MXN BUY and SELL examples: https://docs.bitso.com/bitso-api/docs/user-trades
            // and https://docs.bitso.com/bitso-api/docs/list-user-trades
            $side = 'get';
            $feeBasis = $symbol === 'BTC/MXN' ? 'bitso_documented_trade_examples' : 'bitso_received_asset_assumption';
            if ($symbol !== 'BTC/MXN') {
                $assumptions[] = 'The Bitso market data omits the fee currency. This replay charges the asset received on each trade.';
            }
        }
        if ($side === null && $cryptoUsd) {
            // Crypto.com Exchange v1, private/create-order, fee_instrument_name.
            $side = 'get';
            $feeBasis = 'cryptocom_spot_default';
        }
        if (! in_array($side, ['get', 'give', 'base', 'quote'], true)) {
            return ['reason' => 'unknown fee currency (fee_side)'];
        }
        if (($market['percentage'] ?? null) === false || ! is_numeric($market['taker_fee'] ?? null) || ! is_numeric($market['maker_fee'] ?? null)) {
            return ['reason' => 'missing or invalid percentage fee rates'];
        }
        $fee = max($market['maker_fee'], $market['taker_fee'], $cohort['action_label_analysis']['taker_fee'] ?? 0);
        if ($fee < 0 || $fee >= 1) {
            return ['reason' => 'invalid trading fee'];
        }
        $rules = ['fee_side' => $side, 'fee_side_basis' => $feeBasis, 'fee' => Decimal::normalize($fee),
            'risk_factor' => $this->risk->calculate(null)['risk_factor']];
        if ($cryptoUsd) {
            $rules['minimum_policy'] = self::CRYPTOCOM_USD;
            $rules['minimum_source'] = 'https://help.crypto.com/en/articles/10511090-crypto-com-exchange-minimum-order-size-faq';
            $assumptions[] = 'Historical best asks are unavailable. The Crypto.com BUY minimum uses the lower of the limit price and the opening trade price. SELL uses the limit price.';
        }
        foreach (['tick_size', 'amount_step', 'min_amount', 'min_cost', 'min_price', 'max_amount', 'max_cost', 'max_price'] as $field) {
            $value = $market[$field] ?? null;
            if ($cryptoUsd && in_array($field, ['min_amount', 'min_cost'], true)) {
                $floor = $field === 'min_amount' ? $rules['amount_step'] : '1';
                if ($value === null || (is_numeric($value) && $value >= 0 && bccomp(Decimal::normalize($value), $floor, 24) < 0)) {
                    $value = $floor;
                }
            }
            if ($field === 'min_cost' && $value === null && $exchange === 'ndax'
                && in_array($symbol, ['SOL/CAD', 'BTC/CAD', 'ETH/CAD', 'XRP/CAD'], true)
                && bccomp($rules['min_amount'], '0', 24) > 0) {
                if (! is_numeric($market['quote_step'] ?? null) || $market['quote_step'] <= 0) {
                    return ['reason' => 'missing CAD currency increment (quote_step)'];
                }
                $rules['minimum_policy'] = $symbol === 'SOL/CAD' ? self::NDAX_DERIVED_CAD : self::NDAX_BASE_AT_LIMIT;
                $rules['quote_step'] = Decimal::normalize($market['quote_step']);
                $rules['min_cost'] = null;
                $base = explode('/', $symbol)[0];
                $assumptions[] = 'The NDAX feed has no separate CAD minimum. This replay converts '.$rules['min_amount'].' '.$base.' at each limit price and rounds up to the '.$rules['quote_step'].' CAD currency increment.';

                continue;
            }
            if ($value === null && str_starts_with($field, 'max_')) {
                continue;
            }
            if ($field === 'min_price') {
                $value ??= '0';
            }
            if (! is_numeric($value) || $value < 0 || ($value == 0 && ! str_starts_with($field, 'min_'))) {
                return ['reason' => 'missing or invalid '.$field];
            }
            $rules[$field] = Decimal::normalize($value);
        }
        $rules['assumptions'] = $assumptions;

        return ['rules' => $rules];
    }

    /** Use only samples in the fold. Never use the fill candle to predict price or size. */
    public function window(array $cohort, array $split, int $cutoff): array
    {
        if (! $split['test']) {
            throw new RuntimeException('No validation observations.');
        }
        $period = $cohort['period'];
        $rows = $cohort['rows'];
        if ($rows[$split['test'][0]]['decision_at_ms'] !== $split['test_from_ms']
            || $rows[$split['test'][array_key_last($split['test'])]]['decision_at_ms'] !== $split['test_until_ms']) {
            throw new RuntimeException('Unverified execution boundaries.');
        }
        $index = $split['balance_first'] ?? $split['test'][0];
        $last = $split['balance_last'] ?? $split['test'][array_key_last($split['test'])];
        if (isset($split['balance_first']) && (! DailyTournamentWindows::applies($cohort)
            || $rows[$index]['decision_at_ms'] < $cohort['history_from_ms'] || $last >= $cohort['sampled_rows'])) {
            throw new RuntimeException('Unverified daily scoring boundaries.');
        }
        $start = $this->clock->previous($this->clock->previous($rows[$index]['decision_at_ms'], $period), $period);
        $end = $this->clock->next($rows[$last]['decision_at_ms'], $period);
        if ($this->clock->next($end, $period) > $cutoff) {
            throw new RuntimeException('Execution window crosses the evaluation cutoff.');
        }
        $frames = [];
        $prior = [];
        $expected = $start;
        foreach ($this->tickers->streamHistory($cohort['exchange'], $cohort['symbol'], $period, $start, $end) as $time => $candle) {
            if ($time !== $expected || CandleProvenance::method($candle) !== null) {
                throw new RuntimeException('Unverified execution history.');
            }
            $expected = $this->clock->next($time, $period);
            $bar = self::executionCandle($candle);
            if ($index <= $last && $time === $this->clock->next($rows[$index]['decision_at_ms'], $period)) {
                $frames[] = self::executionFrame($bar, $prior, $time, $rows[$index]['decision_at_ms']);
                $index++;
            }
            $prior[] = $bar;
            if (count($prior) > 3) {
                array_shift($prior);
            }
        }
        if ($index !== $last + 1) {
            throw new RuntimeException('Incomplete execution window.');
        }

        return $frames;
    }

    /** Normalize the same complete, original OHLCV for retrospective and prospective fills. */
    public static function executionCandle(array $candle): array
    {
        $bar = [];
        foreach (['open', 'high', 'low', 'close', 'volume'] as $field) {
            $value = $candle[$field] ?? null;
            if (! is_numeric($value) || ! is_finite((float) $value) || $value < 0 || ($field !== 'volume' && $value == 0)) {
                throw new RuntimeException('Invalid execution candle.');
            }
            $bar[$field] = Decimal::normalize($value);
        }
        if (bccomp($bar['high'], $bar['open'], 24) < 0 || bccomp($bar['high'], $bar['close'], 24) < 0
            || bccomp($bar['low'], $bar['open'], 24) > 0 || bccomp($bar['low'], $bar['close'], 24) > 0) {
            throw new RuntimeException('Invalid price range.');
        }

        return $bar;
    }

    /** @param  list<array<string, string>>  $prior  Three candles closed before the fill. */
    public static function executionFrame(array $bar, array $prior, int $time, int $decision): array
    {
        if (count($prior) !== 3) {
            throw new RuntimeException('Insufficient closed history.');
        }
        $volume = bcadd(bcadd($prior[0]['volume'], $prior[1]['volume'], 24), $prior[2]['volume'], 24);

        return $bar + ['at' => $time, 'decision_at_ms' => $decision,
            'delta' => bcsub($prior[2]['close'], $prior[1]['close'], 24), 'buy_limit' => bcmul($volume, '0.01', 24)];
    }
}
