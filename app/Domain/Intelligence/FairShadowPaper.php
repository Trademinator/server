<?php

namespace App\Domain\Intelligence;

use App\Domain\Client\PaperExecutionModel;
use App\Helpers\Decimal;
use RuntimeException;

/** Identical, long-only hypothetical portfolios; no Client accounts or orders. */
final class FairShadowPaper
{
    public const EXECUTION = 'fair-shadow-tournament-balance-v2';

    public const LEGACY_EXECUTION = 'fair-shadow-tournament-balance-v1';

    private const SCALE = 18;

    public function __construct(private PaperExecutionModel $execution) {}

    public static function isBalanceExecution(?string $execution): bool
    {
        return in_array($execution, [self::EXECUTION, self::LEGACY_EXECUTION], true);
    }

    /** Freeze the tournament contract without importing any historical candles or balances. */
    public static function policy(array $balance, string $symbol, string $slippage): array
    {
        TournamentProfit::assertPolicy($balance);
        $rules = $balance['rules'] ?? [];
        if (! in_array($balance['version'] ?? null, [TournamentBalanceComparison::VERSION, TournamentBalanceComparison::PREVIOUS_VERSION, TournamentBalanceComparison::LEGACY_VERSION], true)
            || ($balance['status'] ?? null) !== 'ready'
            || ($balance['initial_quote'] ?? null) !== TournamentBalanceReplay::INITIAL
            || ($balance['base_asset'] ?? '').'/'.($balance['quote_asset'] ?? '') !== $symbol
            || ($balance['policy'] ?? null) !== 'two_order'
            || ($balance['minimum_profit'] ?? null) !== '0'
            || ($balance['volume_participation'] ?? null) !== '0.01'
            || ($balance['slippage_bps'] ?? null) !== '5'
            || ! isset($rules['risk_factor'], $rules['fee'], $rules['amount_step'], $rules['tick_size'], $rules['min_amount'], $rules['min_price'])
            || ! in_array($rules['fee_side'] ?? null, ['get', 'give', 'base', 'quote'], true)
            || (! isset($rules['min_cost']) && (! in_array($rules['minimum_policy'] ?? null,
                [TournamentBalanceComparison::NDAX_DERIVED_CAD, TournamentBalanceComparison::NDAX_BASE_AT_LIMIT], true)
                || $balance['quote_asset'] !== 'CAD' || ! is_numeric($rules['quote_step'] ?? null) || $rules['quote_step'] <= 0
                || ! is_numeric($rules['min_amount']) || $rules['min_amount'] <= 0))) {
            throw new RuntimeException('Missing or incompatible tournament balance rules. Run a fresh tournament before starting a shadow.');
        }
        if (! preg_match('/^0*5(?:[.]0+)?$/D', $slippage)) {
            throw new RuntimeException('The tournament uses 5 bps slippage. Omit --slippage-bps or use 5.');
        }

        return [
            ...array_intersect_key($balance, array_flip(['version', 'status', 'policy', 'initial_quote', 'base_asset', 'quote_asset',
                'minimum_profit', 'volume_participation', 'slippage_bps', 'rules', 'profit'])),
            'execution' => TournamentProfit::isShared($balance) ? self::EXECUTION : self::LEGACY_EXECUTION,
            'decision_policy' => SignalDecisionMatrix::VERSION,
            'fee_bps' => bcmul($rules['fee'], '10000', self::SCALE),
        ];
    }

    public function replay(array $observations, array $bars, array $policy): array
    {
        if (! self::isBalanceExecution($policy['execution'] ?? null)) {
            if (isset($policy['execution']) || array_key_exists('profit', $policy)) {
                throw new RuntimeException('Unknown shadow profit execution contract.');
            }

            return $this->legacyReplay($observations, $bars, $policy);
        }
        TournamentProfit::assertPolicy($policy);
        if (TournamentProfit::isShared($policy) !== ($policy['execution'] === self::EXECUTION)) {
            throw new RuntimeException('Shadow execution and profit algorithm differ.');
        }

        $frames = [];
        $actions = ['incumbent' => '', 'challenger' => ''];
        $gap = null;
        foreach ($observations as $decision => $point) {
            if (! isset($bars[$decision])) {
                $gap = $decision;
                break;
            }

            $frame = $bars[$decision];
            if ($frame['at'] !== $point['fill_open_ms'] || $frame['decision_at_ms'] !== $decision
                || $frame['fill_open_ms'] !== $point['fill_open_ms']) {
                throw new RuntimeException('Shadow execution frame differs from the prospective decision grid.');
            }
            $frames[] = $frame;
            foreach (['incumbent', 'challenger'] as $arm) {
                $actions[$arm] .= $point['status'] === 'paired'
                    ? match ($point['paper_actions'][$arm] ?? null) {
                        'buy' => 'B', 'sell' => 'S', 'hodl' => 'H',
                        default => throw new RuntimeException('Missing or invalid paired Action.'),
                    }
                : '-';
            }
        }

        $accounts = [];
        if ($frames !== []) {
            foreach ($actions as $arm => $codes) {
                $account = TournamentBalanceReplay::run(
                    [...$policy, 'windows' => ['shadow' => $frames]],
                    [['split_sha256' => 'shadow', 'status' => 'evaluated', 'balance_actions' => $codes]],
                    trackDrawdown: true,
                );
                if ($account['status'] !== 'evaluated') {
                    throw new RuntimeException('The frozen tournament balance could not be replayed.');
                }
                unset($account['windows']);
                $account['trades'] = $account['buys'] + $account['sells'];
                $account['net_return'] = (float) bcdiv($account['net_profit'], $account['initial_quote'], self::SCALE);
                $accounts[$arm] = $account;
            }
        }

        return [
            'basis' => $policy['execution'], 'status' => $accounts && $gap === null ? 'marked_prefix' : 'incomplete',
            'marked_candles' => count($frames), 'first_unmarked_decision_ms' => $gap,
            'assumptions' => $policy, 'accounts' => $accounts ?: null,
            'realized_profit_delta' => $accounts ? bcsub($accounts['challenger']['realized_profit'], $accounts['incumbent']['realized_profit'], 24) : null,
            'net_return_delta' => $accounts ? $accounts['challenger']['net_return'] - $accounts['incumbent']['net_return'] : null,
            'drawdown_delta' => $accounts ? $accounts['challenger']['drawdown'] - $accounts['incumbent']['drawdown'] : null,
        ];
    }

    /** A paper result is separate from prediction quality and never authorizes promotion. */
    public static function comparison(array $accounts): array
    {
        $incumbent = $accounts['incumbent'];
        $challenger = $accounts['challenger'];
        $order = TournamentBalanceReplay::compare($challenger, $incumbent);

        return [
            'leader' => $order === 0 ? null : ($order > 0 ? 'challenger' : 'incumbent'),
            'basis' => $order === 0 ? 'tie' : (bccomp($challenger['realized_profit'], $incumbent['realized_profit'], 24) === 0
                ? 'base' : 'realized_profit'),
        ];
    }

    /** Published v1 sessions keep their recorded all-in policy, including sessions still collecting. */
    private function legacyReplay(array $observations, array $bars, array $policy): array
    {
        $accounts = [];
        foreach (['incumbent', 'challenger'] as $arm) {
            $accounts[$arm] = ['quote' => $policy['initial_quote'], 'base' => '0', 'equity' => $policy['initial_quote'],
                'peak' => $policy['initial_quote'], 'drawdown' => 0.0, 'fees_quote' => '0', 'slippage_quote' => '0', 'trades' => 0];
        }
        $marked = 0;
        $gap = null;
        foreach ($observations as $decision => $point) {
            if (! isset($bars[$decision])) {
                $gap = $decision;
                break; // Never silently bridge a missing mark/fill candle.
            }
            $bar = $bars[$decision];
            foreach ($accounts as $arm => &$account) {
                $side = $point['status'] === 'paired' ? ($point['paper_actions'][$arm] ?? 'hodl') : 'hodl';
                $price = Decimal::normalize($bar['open']);
                $feeRate = bcdiv($policy['fee_bps'], '10000', self::SCALE);
                $quote = $side === 'buy' ? bcdiv($account['quote'], bcadd('1', $feeRate, self::SCALE), self::SCALE) : '0';
                if (($side === 'buy' && bccomp($quote, '0.00000001', self::SCALE) > 0)
                    || ($side === 'sell' && bccomp($account['base'], '0.00000001', self::SCALE) > 0)) {
                    $fill = $this->execution->fill($side, $account['base'], $quote, $price, $price,
                        $policy['fee_bps'], $policy['slippage_bps'], 'quote');
                    if (! $fill['eligible']) {
                        throw new RuntimeException('Unexpected invalid hypothetical paper fill.');
                    }
                    $account['quote'] = bcadd(bcsub($account['quote'], $fill['quote_debit'], self::SCALE), $fill['quote_credit'], self::SCALE);
                    $account['base'] = bcadd(bcsub($account['base'], $fill['base_debit'], self::SCALE), $fill['base_credit'], self::SCALE);
                    if (bccomp($account['quote'], '0', self::SCALE) < 0 || bccomp($account['base'], '0', self::SCALE) < 0) {
                        throw new RuntimeException('Negative hypothetical paper balance.');
                    }
                    $account['fees_quote'] = bcadd($account['fees_quote'], $fill['fee_quote_equivalent'], self::SCALE);
                    $slippage = $side === 'buy' ? bcsub($fill['price'], $price, self::SCALE) : bcsub($price, $fill['price'], self::SCALE);
                    $account['slippage_quote'] = bcadd($account['slippage_quote'], bcmul($slippage, $fill['quantity'], self::SCALE), self::SCALE);
                    $account['trades']++;
                }
                $account['equity'] = bcadd($account['quote'], bcmul($account['base'], Decimal::normalize($bar['close']), self::SCALE), self::SCALE);
                if (bccomp($account['equity'], $account['peak'], self::SCALE) > 0) {
                    $account['peak'] = $account['equity'];
                }
                $account['drawdown'] = max($account['drawdown'], (float) bcdiv(bcsub($account['peak'], $account['equity'], self::SCALE), $account['peak'], self::SCALE));
            }
            unset($account);
            $marked++;
        }
        foreach ($accounts as &$account) {
            $account['net_return'] = (float) bcdiv(bcsub($account['equity'], $policy['initial_quote'], self::SCALE), $policy['initial_quote'], self::SCALE);
        }
        unset($account);

        return [
            'basis' => ($policy['decision_policy'] ?? null) === SignalDecisionMatrix::VERSION
                ? 'automatic_action_only_next_future_open_close_mark'
                : 'automatic_target_substitution_same_other_target_matrix_next_future_open_close_mark',
            'status' => $marked > 0 && $gap === null ? 'marked_prefix' : 'incomplete',
            'marked_candles' => $marked, 'first_unmarked_decision_ms' => $gap,
            'assumptions' => $policy, 'accounts' => $marked > 0 ? $accounts : null,
            'net_return_delta' => $marked > 0 ? $accounts['challenger']['net_return'] - $accounts['incumbent']['net_return'] : null,
            'drawdown_delta' => $marked > 0 ? $accounts['challenger']['drawdown'] - $accounts['incumbent']['drawdown'] : null,
        ];
    }
}
