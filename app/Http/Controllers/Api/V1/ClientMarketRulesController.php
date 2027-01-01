<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\MarketData\ExchangeMarketRules;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class ClientMarketRulesController extends Controller
{
    public function __invoke(Request $request, ExchangeMarketRules $resolver): JsonResponse
    {
        $input = $request->validate([
            'exchange' => ['required', 'string', 'max:48'],
            'symbol' => ['required', 'string', 'max:100'],
        ]);
        try {
            return response()->json($resolver->resolve($input['exchange'], $input['symbol']));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => ['code' => 'invalid_market', 'message' => $e->getMessage()]], 422);
        } catch (RuntimeException $e) {
            report($e);

            return response()->json(['error' => ['code' => 'ccxt_unavailable', 'message' => 'Market rules cannot be verified right now.']], 503);
        }
    }
}
