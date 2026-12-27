<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditWarnings;
use App\Domain\Commercial\MarketHours;
use App\Domain\News\NewsChecks;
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

        if ($request->has('revision')) {
            $revision = $request->validate(['revision' => 'integer|min:1'])['revision'];
            if ((int) $revision !== $request->attributes->get('control_revision')) {
                return response()->json(['code' => 'REFRESH_ENTITLEMENTS'], 303, ['Location' => '/api/v1/client/entitlements']);
            }
        }

        $snapshot = $hours->snapshot($request->user(), $data['instance_id']);
        $snapshot['coverage'] = app(CreditWarnings::class)->snapshot($request->user(), $data['instance_id'], $snapshot);

        return response()->json(['owner' => $request->user()->isOwner()] + $snapshot);
    }

    public function claim(Request $request, string $subscription, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['instance_id' => ['required', 'uuid']]);

        $snapshot = $hours->claim($request->user(), $subscription, $data['instance_id']);
        $snapshot['coverage'] = app(CreditWarnings::class)->snapshot($request->user(), $data['instance_id'], $snapshot);

        return response()->json(['owner' => $request->user()->isOwner()] + $snapshot);
    }

    public function heartbeat(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate(['instance_id' => ['required', 'uuid']]);

        $snapshot = $hours->heartbeat($request->user(), $data['instance_id']);
        $snapshot['coverage'] = app(CreditWarnings::class)->snapshot($request->user(), $data['instance_id'], $snapshot);

        if (is_array($request->input('news'))) {
            try {
                $news = app(NewsChecks::class)->appendix($snapshot, $data['instance_id'], $request->input('news'));
                if ($news !== null) {
                    $snapshot['meta']['news'] = $news;
                }
            } catch (\Throwable $error) {
                // A news outage must never suppress a commercial or emergency response.
                report($error);
            }
        }

        return response()->json(['owner' => $request->user()->isOwner()] + $snapshot);
    }

    public function stop(Request $request, string $market, MarketHours $hours): JsonResponse
    {
        $data = $request->validate([
            'instance_id' => ['required', 'uuid'],
            'state' => ['required', Rule::in(['stopping', 'stopped', 'monitoring'])],
            'outstanding_orders' => ['required', 'boolean'],
        ]);

        $snapshot = $hours->stop($request->user(), $market, $data['instance_id'], $data['state'], (bool) $data['outstanding_orders']);
        $snapshot['coverage'] = app(CreditWarnings::class)->snapshot($request->user(), $data['instance_id'], $snapshot);

        return response()->json(['owner' => $request->user()->isOwner()] + $snapshot);
    }

    public function shutdown(Request $request, MarketHours $hours): JsonResponse
    {
        $data = $request->validate([
            'instance_id' => ['required', 'uuid'], 'outstanding_market_ids' => ['present', 'array', 'list', 'max:10000'],
            'outstanding_market_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        $snapshot = $hours->shutdown($request->user(), $data['instance_id'], $data['outstanding_market_ids']);
        $snapshot['coverage'] = app(CreditWarnings::class)->snapshot($request->user(), $data['instance_id'], $snapshot);

        return response()->json(['owner' => $request->user()->isOwner()] + $snapshot);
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
