<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Client\ClientMarketAccess;
use App\Domain\News\ScheduledEvents;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ScheduledEventController extends Controller
{
    public function __invoke(Request $request, string $subscription, ClientMarketAccess $access, ScheduledEvents $events): JsonResponse
    {
        $item = $access->active($request->user(), $subscription);
        $access->assertReplayAvailable($item, $item->market->exchange->class);

        return response()->json(['mode' => 'shadow', 'events' => $events->calendar($item->market_id)]);
    }
}
