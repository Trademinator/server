<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\MarketHours;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ClientCommercialController extends Controller
{
    public function index(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['instance_id' => ['required', 'uuid']]);

        return response()->json(['owner' => $request->user()->isOwner()] + $hours->snapshot($request->user(), $data['instance_id']));
    }

    public function claim(Request $request, string $subscription, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['instance_id' => ['required', 'uuid']]);

        return response()->json(['owner' => $request->user()->isOwner()] + $hours->claim($request->user(), $subscription, $data['instance_id']));
    }

    public function heartbeat(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['instance_id' => ['required', 'uuid']]);

        return response()->json(['owner' => $request->user()->isOwner()] + $hours->heartbeat($request->user(), $data['instance_id']));
    }

    public function stop(Request $request, string $market, MarketHours $hours): JsonResponse
    {
        $data = $request->validate([
            'instance_id' => ['required', 'uuid'],
            'state' => ['required', Rule::in(['stopping', 'stopped', 'monitoring'])],
            'outstanding_orders' => ['required', 'boolean'],
        ]);

        return response()->json(['owner' => $request->user()->isOwner()] + $hours->stop($request->user(), $market, $data['instance_id'], $data['state'], (bool) $data['outstanding_orders']));
    }

    public function shutdown(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate([
            'instance_id' => ['required', 'uuid'], 'outstanding_market_ids' => ['present', 'array', 'list', 'max:10000'],
            'outstanding_market_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        return response()->json(['owner' => $request->user()->isOwner()] + $hours->shutdown($request->user(), $data['instance_id'], $data['outstanding_market_ids']));
    }

    public function fallback(Request $request): JsonResponse
    {
        $data = $request->validate(['market_id' => ['required', 'uuid']]);
        try {
            app(CommercialAccounts::class)->setFallback($request->user(), $data['market_id']);
        } catch (\InvalidArgumentException $error) {
            throw ValidationException::withMessages(['market_id' => $error->getMessage()]);
        }

        return response()->json(['saved' => true]);
    }

    public function priority(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['market_ids' => ['present', 'array', 'list', 'max:10000'], 'market_ids.*' => ['required', 'uuid', 'distinct']]);
        $hours->prioritize($request->user(), $data['market_ids']);

        return response()->json(['saved' => true]);
    }
}
