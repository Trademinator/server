<?php

namespace App\Domain\Intelligence;

use RuntimeException;
use Trademinator\Profit\Calculator;

/**
 * One independent spot account per Action learner. Mirrors Client M5
 * Strategy, Planner and Accounting::profitableSellCapacity. No exchange I/O.
 */
final class TournamentBalanceReplay
{
    public const INITIAL = '1000';

    private const SCALE = 24;

    private string $cash = self::INITIAL;

    private string $base = '0';

    private string $realized = '0';

    private string $fees = '0';

    private array $lots = [];

    private array $profitStops = [];

    private ?string $side = null;

    private string $campaignCost = '0';

    private string $campaignAmount = '0';

    private int $buys = 0;

    private int $sells = 0;

    private int $backups = 0;

    private readonly Calculator $profit;

    private function __construct(private readonly array $rules, private readonly string $baseCurrency,
        private readonly string $quoteCurrency)
    {
        $this->profit = TournamentProfit::calculator();
    }

    private function inventory(): array
    {
        return ['lots' => $this->lots, 'scope_id' => 'replay',
            'base_currency' => $this->baseCurrency, 'quote_currency' => $this->quoteCurrency];
    }

    /** Compare at accounting precision. The returned sign is positive when left wins. */
    public static function compare(array $left, array $right): int
    {
        TournamentProfit::assertComparable($left, $right);

        return bccomp($left['realized_profit'], $right['realized_profit'], self::SCALE)
            ?: bccomp($left['base'], $right['base'], self::SCALE);
    }

    /** Each split supplies an ordered list of candles and one action code per decision. */
    public static function run(array $policy, array $results, bool $trackDrawdown = false): array
    {
        TournamentProfit::assertPolicy($policy);
        foreach ($results as $result) {
            if (($result['balance']['status'] ?? null) === 'evaluated') {
                TournamentProfit::assertResultPolicy($result['balance'], $policy);
            }
        }
        if (! TournamentProfit::isShared($policy)) {
            return LegacyTournamentBalanceReplay::run($policy, $results, $trackDrawdown);
        }
        if (($policy['status'] ?? null) !== 'ready') {
            return ['status' => 'unavailable', 'reason' => $policy['reason'] ?? 'market_rules_unavailable'];
        }
        $account = new self($policy['rules'], $policy['base_asset'], $policy['quote_asset']);
        $inputFrames = [];
        $inputActions = '';
        $last = null;
        $count = 0;
        $windows = [];
        $peak = self::INITIAL;
        $drawdown = 0.0;
        foreach ($results as $result) {
            $key = $result['split_sha256'] ?? '';
            $frames = $policy['windows'][$key] ?? [];
            $actions = $result['balance_actions'] ?? '';
            if (($result['status'] ?? null) !== 'evaluated' || ! $frames || ! is_string($actions)
                || strlen($actions) !== count($frames) || strspn($actions, 'BSH-') !== count($frames)) {
                return ['status' => 'unavailable', 'reason' => $policy['missing'][$key] ?? 'incomplete_balance_path'];
            }
            $inputActions .= $actions;
            foreach ($frames as $index => $bar) {
                $inputFrames[] = $bar;
                if ($last !== null && $bar['at'] <= $last['at']) {
                    throw new RuntimeException('Overlapping balance windows.');
                }
                $last = $bar;
                $count++;
                if (in_array($actions[$index], ['B', 'S'], true) && bccomp($bar['volume'], '0', self::SCALE) > 0) {
                    $account->trade($actions[$index] === 'B' ? 'buy' : 'sell', $bar);
                }
                if ($trackDrawdown) {
                    $mark = $account->equity($bar['close']);
                    if (bccomp($mark, $peak, self::SCALE) > 0) {
                        $peak = $mark;
                    }
                    $drawdown = max($drawdown, (float) bcdiv(bcsub($peak, $mark, self::SCALE), $peak, self::SCALE));
                }
            }
            $windows[] = ['through_ms' => $last['at'], 'quote' => $account->cash, 'base' => $account->base];
        }
        if ($last === null) {
            return ['status' => 'unavailable', 'reason' => 'empty_balance_path'];
        }

        $value = $account->equity($last['close']);

        return ['status' => 'evaluated', 'profit' => $policy['profit'],
            'profit_contract_sha256' => ComparisonDigest::hash(TournamentProfit::contract($policy)),
            'profit_window_sha256' => ComparisonDigest::hash($inputFrames),
            'profit_inputs' => ['policy' => TournamentProfit::contract($policy), 'frames' => $inputFrames, 'actions' => $inputActions],
            'profit_stops' => $account->profitStops, 'remaining_lots' => $account->lots,
            'initial_quote' => self::INITIAL, 'quote' => $account->cash, 'base' => $account->base,
            'cash_change' => bcsub($account->cash, self::INITIAL, self::SCALE), 'realized_profit' => $account->realized,
            'equity' => $value, 'net_profit' => bcsub($value, self::INITIAL, self::SCALE), 'fees_quote' => $account->fees,
            'buys' => $account->buys, 'sells' => $account->sells, 'backup_fills' => $account->backups,
            'decisions' => $count, 'windows' => $windows,
            ...($trackDrawdown ? ['peak' => $peak, 'drawdown' => $drawdown] : [])];
    }

    private function equity(string $close): string
    {
        return bcadd($this->cash, bcmul($this->base, $close, self::SCALE), self::SCALE);
    }

    private static function down(string $value, string $step): string
    {
        return bcmul(bcdiv($value, $step, 0), $step, self::SCALE);
    }

    private function price(string $raw, bool $buy): string
    {
        $tick = $this->rules['tick_size'];
        $price = self::down($raw, $tick);

        return ! $buy && bccomp($price, $raw, 48) < 0 ? bcadd($price, $tick, self::SCALE) : $price;
    }

    private static function min(string $x, string $y): string
    {
        return bccomp($x, $y, self::SCALE) <= 0 ? $x : $y;
    }

    /** An inferred CAD equivalent is specific to this limit, never a fixed market minimum. */
    private function meetsMinimumCost(bool $buy, string $price, string $quantity, string $open): bool
    {
        $rules = $this->rules;
        $policy = $rules['minimum_policy'] ?? null;
        $minimum = $rules['min_cost'] ?? null;
        if (in_array($policy, [TournamentBalanceComparison::NDAX_DERIVED_CAD, TournamentBalanceComparison::NDAX_BASE_AT_LIMIT], true) && $minimum === null) {
            $step = $rules['quote_step'] ?? null;
            if ($step === null || bccomp($step, '0', self::SCALE) <= 0 || bccomp($rules['min_amount'], '0', self::SCALE) <= 0) {
                return false;
            }
            $value = bcmul($rules['min_amount'], $price, 48);
            $minimum = bcmul(bcdiv($value, $step, 0), $step, 48);
            if (bccomp($minimum, $value, 48) < 0) {
                $minimum = bcadd($minimum, $step, 48);
            }
        }
        if ($minimum === null) {
            return false;
        }
        $effectivePrice = $buy && $policy === TournamentBalanceComparison::CRYPTOCOM_USD ? self::min($price, $open) : $price;

        return bccomp(bcmul($effectivePrice, $quantity, 48), $minimum, 48) >= 0;
    }

    private function trade(string $side, array $bar): void
    {
        $buy = $side === 'buy';
        $raw = bcmul($bar['open'], $buy ? '1.0005' : '0.9995', 48);
        $main = $this->price($raw, $buy);
        if ($this->side === $side) {
            $cmp = bccomp(bcmul($main, $this->campaignAmount, 48), $this->campaignCost, 48);
            if ($buy ? $cmp >= 0 : $cmp <= 0) {
                return;
            }
        }
        $available = $bar['volume'];
        $filled = $this->fill($buy, $main, $bar, $available);
        if ($filled === null) {
            return;
        }

        // A second limit must improve on Main, share the same volume and
        // consume only the free balance remaining after the Main reservation.
        $projected = bcadd($raw, $bar['delta'], 48);
        if (bccomp($projected, '0', 48) <= 0) {
            return;
        }
        $backup = $this->price($projected, $buy);
        $cmp = bccomp($backup, $main, self::SCALE);
        if (($buy ? $cmp < 0 : $cmp > 0)
            && $this->fill($buy, $backup, $bar, bcsub($available, $filled, self::SCALE)) !== null) {
            $this->backups++;
        }
    }

    /** Full limit fills only. The candle range and volume are execution evidence, never sizing inputs. */
    private function fill(bool $buy, string $price, array $bar, string $available): ?string
    {
        $r = $this->rules;
        $side = $buy ? 'buy' : 'sell';
        if (bccomp($price, '0', self::SCALE) <= 0 || bccomp($price, $r['min_price'], self::SCALE) < 0
            || (isset($r['max_price']) && bccomp($price, $r['max_price'], self::SCALE) > 0)
            || ($buy ? bccomp($price, $bar['low'], self::SCALE) < 0 : bccomp($price, $bar['high'], self::SCALE) > 0)) {
            return null;
        }
        $mode = $this->profit->feeMode(['side' => $side, 'fee_mode' => $r['fee_side']])['fee_mode'];
        $inBase = $mode === 'base';
        $fee = $r['fee'];
        if ($buy) {
            $unitPrice = $inBase ? $price : bcmul($price, bcadd('1', $fee, self::SCALE), 48);
            $budget = bcmul($this->cash, $r['risk_factor'], self::SCALE);
            $quantity = self::min(bcdiv($budget, $unitPrice, self::SCALE), $bar['buy_limit']);
        } else {
            $capacity = $this->profit->capacity($this->inventory() + [
                'price' => $price, 'fee_rate' => $fee, 'fee_mode' => $mode, 'minimum_profit' => '0',
                'reserved_base' => '0', 'competing_spend' => false,
            ]);
            $quantity = $capacity['sell_quantity'];
            if ($capacity['blocking_lot_id'] !== null) {
                $this->profitStops[] = ['at' => $bar['at'], 'price' => $price,
                    'reason' => $capacity['stop_reason'], 'lot_id' => $capacity['blocking_lot_id']];
            }
        }
        if (isset($r['max_amount'])) {
            $quantity = self::min($quantity, $r['max_amount']);
        }
        if (isset($r['max_cost'])) {
            $quantity = self::min($quantity, bcdiv($r['max_cost'], $price, self::SCALE));
        }
        $quantity = self::down($quantity, $r['amount_step']);
        $cost = bcmul($price, $quantity, self::SCALE);
        if (bccomp($quantity, '0', self::SCALE) <= 0 || bccomp($quantity, $r['min_amount'], self::SCALE) < 0
            || ! $this->meetsMinimumCost($buy, $price, $quantity, $bar['open']) || bccomp($quantity, $available, self::SCALE) > 0) {
            return null;
        }

        if ($buy) {
            $baseFee = $inBase ? bcmul($quantity, $fee, self::SCALE) : '0';
            $quoteFee = $inBase ? '0' : bcmul($cost, $fee, self::SCALE);
            $acquisition = $this->profit->acquisition([
                'gross_base' => $quantity, 'gross_quote_cost' => $cost, 'base_fee' => $baseFee,
                'quote_fee' => $quoteFee, 'other_fee_quote_cost' => '0',
            ]);
            if (! $acquisition['creates_lot']) {
                return null;
            }
            $debit = $acquisition['acquisition_cost'];
            $credit = $acquisition['acquisition_quantity'];
            $id = sprintf('%020d', $this->buys + 1);
            $this->cash = bcsub($this->cash, $debit, self::SCALE);
            $this->base = bcadd($this->base, $credit, self::SCALE);
            $this->lots[] = ['lot_id' => $id, 'scope_id' => 'replay',
                'base_currency' => $this->baseCurrency, 'quote_currency' => $this->quoteCurrency,
                'acquired_at' => gmdate('Y-m-d\\TH:i:s', intdiv($bar['at'], 1000)).sprintf('.%06dZ', ($bar['at'] % 1000) * 1000),
                'lifo_key' => $id, 'basis_id' => $id, 'acquisition_quantity' => $credit, 'acquisition_cost' => $debit,
                'remaining_quantity' => $credit, 'remaining_cost' => $debit];
            $this->buys++;
        } else {
            $fill = $this->profit->syntheticSale($this->inventory() + [
                'sold_base' => $quantity, 'price' => $price, 'fee_rate' => $fee,
                'fee_mode' => $mode, 'minimum_profit' => '0',
            ]);
            if (! $fill['filled']) {
                $this->profitStops[] = ['at' => $bar['at'], 'price' => $price,
                    'reason' => $fill['stop_reason'], 'quantity' => $quantity];

                return null;
            }
            $sale = $fill['sale'];
            $this->lots = $fill['remaining_lots'];
            $this->cash = bcadd($this->cash, $sale['net_quote_proceeds'], self::SCALE);
            $this->base = bcsub($this->base, $sale['base_debit'], self::SCALE);
            $this->realized = bcadd($this->realized, $sale['realized_profit'], self::SCALE);
            $baseFee = $sale['base_fee'];
            $quoteFee = $sale['quote_fee'];
            $this->sells++;
        }
        if (bccomp($this->cash, '0', self::SCALE) < 0 || bccomp($this->base, '0', self::SCALE) < 0) {
            throw new RuntimeException('Negative simulated balance.');
        }
        if ($this->side !== $side) {
            $this->side = $side;
            $this->campaignCost = $this->campaignAmount = '0';
        }
        $this->campaignAmount = bcadd($this->campaignAmount, $quantity, self::SCALE);
        $this->campaignCost = bcadd($this->campaignCost, bcmul($quantity, $price, 48), 48);
        $this->fees = bcadd($this->fees, $inBase ? bcmul($baseFee, $price, self::SCALE) : $quoteFee, self::SCALE);

        return $quantity;
    }
}
