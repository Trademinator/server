<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Exchange;
use Illuminate\Http\JsonResponse;

/** Public exchange metadata only. No stored exchange configuration or credentials. */
final class ClientExchangeController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $overrides = config('exchange_fees.taker_overrides', []);
        $conventions = config('exchange_fees.spot_fee_conventions', []);
        $paperConventions = config('exchange_fees.paper_spot_fee_conventions', []);
        $exchanges = Exchange::query()->select(['class', 'name'])->orderBy('class')->orderBy('name')->get()
            ->filter(fn (Exchange $exchange): bool => preg_match('/^[a-z][a-z0-9]{1,40}$/D', $exchange->class) === 1)
            ->unique('class')->values()->map(fn (Exchange $exchange): array => [
                'class' => $exchange->class,
                'name' => $exchange->name,
                'paper_spot_minimum' => $this->minimum($exchange->class),
                'fees' => $this->fees($overrides[$exchange->class] ?? null),
                'spot_fee_convention' => $this->convention($conventions[$exchange->class] ?? null),
                'paper_spot_fee_convention' => $this->convention($paperConventions[$exchange->class] ?? null, true),
            ])->all();

        return response()->json(['api_version' => 1, 'exchanges' => $exchanges]);
    }

    /** Public limits only. An approximate CAD range is not an order minimum. */
    private function minimum(string $exchange): ?array
    {
        $policy = match ($exchange) {
            'cryptocom' => [
                'model' => 'usd_notional_and_quantity_tick',
                'minimum_usd' => '1',
                'source' => 'https://help.crypto.com/en/articles/10511090-crypto-com-exchange-minimum-order-size-faq',
            ],
            'ndax' => [
                'model' => 'unverified_notional',
                'minimum_cost' => null,
                'verified_pairs' => $this->ndaxMinimums(),
                'source' => 'https://ndax.io/en/support/trading_and_investing/minimum-trade-sizes-for-crypto-assets',
            ],
            default => null,
        };

        return $policy === null ? null : $policy + [
            'scope' => 'spot_limit',
            'usage' => 'paper_only',
            'reviewed_at' => '2026-12-28',
        ];
    }

    private function ndaxMinimums(): array
    {
        $pairs = [];
        foreach ((array) config('exchange_fees.ndax_paper_minimums', []) as $symbol => $rule) {
            $cost = $rule['minimum_cost'] ?? null;
            $date = $rule['reviewed_at'] ?? null;
            $url = $rule['source'] ?? null;
            if (! is_string($symbol) || ! preg_match('~^[A-Z0-9]{1,16}/CAD$~D', $symbol)
                || ! is_string($cost) || ! preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,24})?$/D', $cost)
                || ! preg_match('/[1-9]/', $cost)
                || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                || $date > now('UTC')->format('Y-m-d')
                || ! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
                || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || ! in_array(parse_url($url, PHP_URL_HOST), ['ndax.io', 'apidoc.ndax.io'], true)) {
                continue;
            }
            $pairs[$symbol] = ['minimum_cost' => $cost, 'source' => $url, 'reviewed_at' => $date];
        }

        return $pairs;
    }

    private function fees(mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $taker = self::rate($entry['rate'] ?? null);
        $maker = self::rate($entry['spot_maker_ceiling'] ?? null);
        $date = $entry['reviewed_at'] ?? null;
        $source = $entry['source'] ?? null;
        if ($taker === null || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            || ! is_string($source) || ! filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https') {
            // Missing/invalid reviewed evidence is not a zero fee.
            return null;
        }

        $side = $entry['spot_fee_side'] ?? null;
        $quotes = $entry['spot_fee_side_quote_currencies'] ?? [];
        if (! in_array($side, ['base', 'quote', 'get', 'give'], true) || ! is_array($quotes)
            || ! array_is_list($quotes) || $quotes === []
            || array_filter($quotes, fn ($quote) => ! is_string($quote) || ! preg_match('/^[A-Z0-9]{1,32}$/D', $quote)) !== []) {
            $side = null;
            $quotes = [];
        }

        return [
            'scope' => 'spot',
            'percentage' => true,
            'published_taker_ceiling' => $taker,
            'published_maker_ceiling' => $maker,
            'fee_side' => $side,
            'fee_side_quote_currencies' => $quotes,
            'reviewed_at' => $date,
            'source' => $source,
        ];
    }

    private function convention(mixed $entry, bool $paper = false): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $symbols = $entry['symbols'] ?? null;
        $side = $entry['fee_side'] ?? null;
        $date = $entry['reviewed_at'] ?? null;
        $source = $entry['source'] ?? null;
        $additionalSource = $entry['additional_source'] ?? null;

        if (! is_array($symbols) || ! array_is_list($symbols) || $symbols === []
            || array_filter($symbols, fn ($symbol) => ! is_string($symbol) || ! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}\/[A-Z0-9][A-Z0-9._-]{0,31}$/D', $symbol)) !== []
            || count(array_unique($symbols)) !== count($symbols)
            || ! in_array($side, ['base', 'quote', 'get', 'give'], true)
            || ($entry['percentage'] ?? null) !== true
            || ($entry['evidence_status'] ?? null) !== ($paper ? 'simulation_assumption' : 'documented_examples')
            || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            || $date > now('UTC')->format('Y-m-d')
            || ! is_string($source) || ! filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https'
            || ! is_string($additionalSource) || ! filter_var($additionalSource, FILTER_VALIDATE_URL) || parse_url($additionalSource, PHP_URL_SCHEME) !== 'https') {
            return null;
        }

        return [
            'scope' => 'spot',
            'symbols' => $symbols,
            'percentage' => true,
            'fee_side' => $side,
            'evidence_status' => $paper ? 'simulation_assumption' : 'documented_examples',
            'usage' => $paper ? 'paper_only' : 'qualification',
            'reviewed_at' => $date,
            'source' => $source,
            'additional_source' => $additionalSource,
        ];
    }

    private static function rate(mixed $value): ?string
    {
        if (is_float($value) || is_int($value)) {
            $value = is_finite((float) $value) ? (string) $value : null;
        }
        if (! is_string($value) || ! preg_match('/^0(?:\.\d{1,24})?$/D', $value)) {
            return null;
        }

        return $value;
    }
}
