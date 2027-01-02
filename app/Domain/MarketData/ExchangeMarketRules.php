<?php

declare(strict_types=1);

namespace App\Domain\MarketData;

use App\Domain\Operations\ProviderBudget;
use App\Helpers\Decimal;
use App\Models\Exchange;
use App\Models\User;
use App\Notifications\MissingExchangeRuleNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ExchangeMarketRules
{
    public const RULES = ['amount_min', 'cost_min', 'amount_precision', 'price_precision'];

    public static function validQuantitySource(string $exchange, ?string $url): bool
    {
        if (! $url || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || $exchange === 'cryptocom') {
            return false;
        }

        return $exchange !== 'ndax' || in_array(strtolower(parse_url($url, PHP_URL_HOST)), ['ndax.io', 'apidoc.ndax.io', 'api.ndax.io', 'www.ndax.io'], true);
    }

    public function resolve(string $exchange, string $symbol): array
    {
        if (! preg_match('/^[a-z][a-z0-9]{1,40}$/D', $exchange)
            || ! preg_match('~^[A-Z0-9][A-Z0-9._:-]{0,39}/[A-Z0-9][A-Z0-9._:-]{0,39}$~D', $symbol)) {
            throw new InvalidArgumentException('Invalid exchange or spot market symbol.');
        }
        if (! Exchange::query()->where('class', $exchange)->exists()) {
            throw new InvalidArgumentException('Exchange is not configured.');
        }
        if (! in_array($exchange, \ccxt\Exchange::$exchanges, true)) {
            throw new InvalidArgumentException('Exchange is not supported by CCXT.');
        }

        $markets = $this->ccxtMarkets($exchange);

        $market = $markets[$symbol] ?? null;
        if (! is_array($market) || ($market['spot'] ?? true) === false || ($market['active'] ?? true) === false) {
            throw new InvalidArgumentException('Spot market is not available on this exchange.');
        }

        $ccxt = [
            'amount_min' => data_get($market, 'limits.amount.min'),
            'cost_min' => data_get($market, 'limits.cost.min'),
            'amount_precision' => data_get($market, 'precision.amount'),
            'price_precision' => data_get($market, 'precision.price'),
        ];
        $resolved = [];
        foreach ($ccxt as $rule => $candidate) {
            $value = self::decimal($candidate, str_ends_with($rule, '_precision'));
            if ($value !== null) {
                $resolved[$rule] = ['value' => $value, 'source' => 'ccxt'];

                continue;
            }

            $inserted = DB::table('exchange_market_rule_fallbacks')->insertOrIgnore([
                'exchange' => $exchange, 'symbol' => $symbol, 'rule' => $rule,
                'value' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 1) {
                $this->notifyOwners($exchange, $symbol, $rule);
            }
            $fallback = DB::table('exchange_market_rule_fallbacks')
                ->where('exchange', $exchange)->where('symbol', $symbol)->where('rule', $rule)->first();
            $value = $fallback?->value === null ? null : self::decimal((string) $fallback->value);
            if ($rule === 'cost_min' && ($fallback->quantity_only ?? false)) {
                if ($candidate === null && $fallback->value === null && $fallback->reviewed_at
                    && $fallback->reviewed_at <= now()->toDateTimeString()
                    && self::validQuantitySource($exchange, $fallback->source_url)) {
                    $resolved[$rule] = ['value' => null, 'source' => 'server_fallback',
                        'source_url' => $fallback->source_url, 'reviewed_at' => substr($fallback->reviewed_at, 0, 10)];

                    continue;
                }
                $value = null;
            }
            $resolved[$rule] = [
                'value' => $value,
                'source' => $value === null ? 'pending_admin' : 'server_fallback',
            ];
        }

        $condition = $resolved['cost_min']['value'] !== null ? 'fixed'
            : (isset($resolved['cost_min']['reviewed_at']) ? 'quantity_only' : 'unknown');

        return ['exchange' => $exchange, 'symbol' => $symbol, 'rules' => $resolved,
            'minimum_cost_condition' => $condition,
            'complete' => $condition !== 'unknown' && $resolved['amount_min']['value'] !== null];
    }

    /**
     * Notify only for a newly inserted NULL record. The unique database key
     * suppresses duplicates across API calls and hosts. Mail failures must
     * never stop market-rule resolution or alter trading permissions.
     */
    protected function notifyOwners(string $exchange, string $symbol, string $rule): void
    {
        try {
            $owners = User::query()->whereIn('user_id', User::ownerIds())
                ->whereNotNull('email_verified_at')->get();
            if ($owners->isNotEmpty()) {
                Notification::send($owners, new MissingExchangeRuleNotice($exchange, $symbol, $rule));
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    protected function ccxtMarkets(string $exchange): array
    {
        $class = '\\ccxt\\'.$exchange;
        try {
            $client = app(ProviderBudget::class)->attach(new $class(['enableRateLimit' => true]));

            return $client->load_markets();
        } catch (Throwable $e) {
            // Transport/rate-limit failures are not missing metadata.
            throw new RuntimeException('CCXT market rules temporarily unavailable.', 0, $e);
        }
    }

    private static function decimal(mixed $value, bool $allowZero = false): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }
        try {
            $string = Decimal::normalize(is_int($value) || is_float($value) ? $value : trim((string) $value));
        } catch (Throwable) {
            return null;
        }
        if (str_contains($string, '.')) {
            $string = rtrim(rtrim($string, '0'), '.');
        }
        // Do not turn missing or zero market limits into a valid minimum.
        if (! preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D', $string)
            || (! $allowZero && ! preg_match('/[1-9]/', $string))) {
            return null;
        }

        return $string;
    }
}
