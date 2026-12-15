<?php

namespace App\Domain\Intelligence;

use App\Domain\Client\PaperExecutionModel;
use App\Helpers\Decimal;
use RuntimeException;

/** Identical, long-only hypothetical portfolios; no Client accounts or orders. */
final class FairShadowPaper
{
    private const SCALE = 18;

    public function __construct(private PaperExecutionModel $execution) {}

    public function replay(array $observations, array $bars, array $policy): array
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
