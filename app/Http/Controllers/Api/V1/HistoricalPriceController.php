<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\Emergency;
use App\Repositories\TickerRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public market observations only. No inference, credit reservation or trade authority. */
final class HistoricalPriceController
{
    private const WIDTHS = ['1m' => 60000, '5m' => 300000, '15m' => 900000, '1h' => 3600000, '4h' => 14400000, '1d' => 86400000];

    public function __invoke(Request $request, TickerRepository $tickers): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'array', 'list', 'min:1', 'max:32'],
            'points.*' => ['required', 'array:exchange,symbol,at_ms'],
            'points.*.exchange' => ['required', 'string', 'regex:/^[a-z][a-z0-9]{1,40}$/D'],
            'points.*.symbol' => ['required', 'string', 'regex:~^[A-Z0-9]{2,12}/[A-Z0-9]{2,12}$~D'],
            'points.*.at_ms' => ['required', 'integer', 'min:60000', 'max:'.now()->getTimestampMs()],
        ]);
        $rules = Emergency::rules($request->user()->getKey());
        foreach ($data['points'] as $p) {
            $deny = Emergency::blocked($rules, $p['exchange'], $p['symbol'], $request->header('X-Trademinator-Instance'));
            if ($deny) {
                return response()->json(['code' => $deny['action']], Emergency::ACTIONS[$deny['action']]);
            }
        }
        $pending = \Illuminate\Support\Facades\DB::table('commercial_reservations as r')
            ->join('markets as m', 'm.market_id', '=', 'r.target_market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('r.user_id', $request->user()->getKey())
            ->whereIn('m.symbol', array_column($data['points'], 'symbol'))->get(['e.class', 'm.symbol']);
        foreach ($data['points'] as $p) {
            if ($pending->contains(fn ($row) => $row->class === $p['exchange'] && $row->symbol === $p['symbol'])) {
                return response()->json(['code' => 'MARKET_PENDING'], 409);
            }
        }
        $memo = $results = [];
        foreach ($data['points'] as $p) {
            $at = (int) $p['at_ms'];
            $best = null;
            foreach (self::WIDTHS as $period => $width) {
                // Only a completed bar can establish the close. A gap is not a price.
                $end = intdiv($at, $width) * $width;
                if ($end < $width || ($best && $best['end_ms'] >= $end)) {
                    continue;
                }
                $start = $end - $width;
                $key = implode('|', [$p['exchange'], $p['symbol'], $period, $start]);
                if (! array_key_exists($key, $memo)) {
                    $memo[$key] = null;
                    foreach ($tickers->streamHistory($p['exchange'], $p['symbol'], $period, $start, $end) as $ts => $row) {
                        if ((int) $ts !== $start) {
                            continue;
                        }
                        $value = $row['close'] ?? null;
                        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                            break;
                        }
                        $price = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value;
                        if (preg_match('/^\d{1,40}(?:\.\d{1,40})?(?:[Ee][+-]?\d{1,2})?$/D', $price) && (float) $price > 0) {
                            $memo[$key] = ['period' => $period, 'start_ms' => $start, 'end_ms' => $end, 'price' => $price];
                        }
                        break;
                    }
                }
                if ($memo[$key] !== null) {
                    $best = $memo[$key];
                }
            }
            $results[] = ['exchange' => $p['exchange'], 'symbol' => $p['symbol'], 'at_ms' => $at, 'observation' => $best];
        }

        return response()->json(['api_version' => 1, 'points' => $results]);
    }
}
