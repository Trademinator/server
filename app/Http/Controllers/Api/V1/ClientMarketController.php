<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Client\ClientMarketAccess;
use App\Domain\Client\ClientSignalPayload;
use App\Domain\Client\HypotheticalInference;
use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\Commercial\Emergency;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\MarketChart;
use App\Http\Controllers\Controller;
use App\Models\ClientMarketSetting;
use App\Models\MarketSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ClientMarketController extends Controller
{
    public function index(Request $request, ClientMarketAccess $access, MarketChart $chart): JsonResponse
    {
        $ids = app(CommercialEntitlements::class)->marketIds($request->user());
        $subscriptions = $access->subscriptions($request->user())
            ->orderByDesc('active')->orderBy('created_at')->get();
        $rules = Emergency::rules($request->user()->getKey());
        $subscriptions = $subscriptions->reject(fn ($item) => Emergency::blocked($rules, $item->market->exchange->class, $item->market->symbol, $request->header('X-Trademinator-Instance')) !== null)->values();
        if ($request->hasAny(['exchange', 'symbol'])) {
            $filters = $request->validate(['exchange' => 'sometimes|string|max:64', 'symbol' => 'sometimes|string|max:128']);
            if (isset($filters['exchange'])) {
                $subscriptions = $subscriptions->filter(fn ($s) => $s->market->exchange->class === $filters['exchange'])->values();
                if ($subscriptions->isEmpty()) {
                    return response()->json(['code' => 'EXCHANGE_NOT_FOUND'], 404);
                }
            }
            if (isset($filters['symbol'])) {
                $subscriptions = $subscriptions->filter(fn ($s) => $s->market->symbol === $filters['symbol'])->values();
                if ($subscriptions->isEmpty()) {
                    return response()->json(['code' => isset($filters['exchange']) ? 'MARKET_NOT_FOUND' : 'PAIR_NOT_FOUND'], 404);
                }
            }
        }
        $markets = $subscriptions->filter(fn ($item): bool => $item->active && $this->visible($item, $ids))->pluck('market');
        $periods = $chart->clientPeriods($markets);

        $items = $subscriptions->map(fn ($subscription): array => [
            'market_id' => $subscription->market_id,
            'preparing_intelligence' => (bool) $subscription->pending_target,
            'subscription_id' => $subscription->getKey(),
            'active' => $subscription->active && ($request->hasHeader('X-Trademinator-Instance') ? ! $subscription->pending_target : $this->visible($subscription, $ids)),
            'exchange' => ['class' => $subscription->market->exchange->class, 'name' => $subscription->market->exchange->name],
            'symbol' => $subscription->market->symbol,
            'period' => $subscription->market->feed?->selected_period,
            'has_winner' => $periods[$subscription->market_id]['has_winner'] ?? false,
            'chart_period' => $periods[$subscription->market_id]['period'] ?? null,
            'latest_signal_id' => $this->visible($subscription, $ids) ? $subscription->market->latestSignal?->getKey() : null,
        ]);

        return response()->json(['api_version' => 1, 'markets' => $items]);
    }

    public function chart(Request $request, string $subscription, ClientMarketAccess $access, CommercialEntitlements $entitlements, MarketChart $chart): JsonResponse
    {
        $user = $request->user();
        $item = $access->active($user, $subscription);
        abort_unless($this->visible($item, $entitlements->marketIds($user)), 403, 'Chart unavailable for this subscription.');
        $data = $request->validate([
            'period' => ['required', 'string', Rule::in(CandleTimeframe::SUPPORTED)],
            'before' => ['sometimes', 'integer', 'min:0', 'max:9999999999999'],
            'count' => ['sometimes', 'integer', 'min:1', 'max:300'],
        ]);
        $selection = $chart->clientPeriods([$item->market])[$item->market_id];
        if ($selection['period'] !== $data['period']) {
            return response()->json([
                'api_version' => 1, 'period' => $selection['period'],
                'code' => $selection['period'] === null ? 'waiting_for_winner' : 'chart_period_changed',
            ], 409);
        }

        return response()->json($chart->clientPage($item->market, $selection, $user->isOwner(),
            (int) ($data['before'] ?? 0), (int) ($data['count'] ?? 90)));
    }

    public function show(Request $request, string $subscription, ClientMarketAccess $access, ClientSignalPayload $signals): JsonResponse
    {
        $item = $access->owned($request->user(), $subscription);

        $visible = $this->visible($item, app(CommercialEntitlements::class)->marketIds($request->user()));
        if ($item->pending_target) {
            return response()->json(['code' => 'MARKET_PENDING', 'reason' => 'preparing_intelligence'], 202, ['Retry-After' => 60]);
        }
        if (! $item->active) {
            return response()->json(['code' => 'MARKET_INACTIVE'], 409);
        }
        if (! $visible) {
            return response()->json(['code' => 'MARKET_ACCESS_DENIED'], 403);
        }
        $signal = $signals->for($item);
        if ($signal !== null) {
            $signal = app(HypotheticalInference::class)->attach($item, $signal);
        }

        return response()->json($this->payload($item, $signal, $request->hasHeader('X-Trademinator-Instance') ? ! $item->pending_target : $visible));
    }

    public function payload(MarketSubscription $item, ?array $signal, bool $visible): array
    {
        return ['api_version' => 1, 'market' => [
            'subscription_id' => $item->getKey(), 'active' => $item->active && $visible,
            'exchange' => ['class' => $item->market->exchange->class, 'name' => $item->market->exchange->name],
            'symbol' => $item->market->symbol, 'tick_size' => $item->market->tick_size,
            'period' => $item->market->feed?->selected_period,
            'settings' => $this->settingsPayload($item->clientSetting),
            'signal' => $signal,
        ]];
    }

    /** @param list<string>|null $ids */
    private function visible(MarketSubscription $item, ?array $ids): bool
    {
        return $item->active && ! $item->pending_target && ($ids === null || in_array($item->market_id, $ids, true));
    }

    public function updateSettings(Request $request, string $subscription, ClientMarketAccess $access): JsonResponse
    {
        $item = $access->owned($request->user(), $subscription);
        $data = $request->validate([
            'max_order_quote' => ['required', 'numeric', 'gt:0'],
            'max_position_quote' => ['nullable', 'numeric', 'gt:0'],
            'reserve_quote' => ['required', 'numeric', 'min:0'],
            'max_spread_bps' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'max_taker_fee_bps' => ['required', 'numeric', 'min:0', 'max:10000'],
            'max_signal_drift_bps' => ['sometimes', 'numeric', 'gt:0', 'max:10000'],
            'min_signal_confidence' => ['required', 'numeric', 'between:0,1'],
            'block_conflicting_exposure' => ['required', 'boolean'],
            'paper_initial_quote' => ['required', 'numeric', 'gt:0'],
            'paper_slippage_bps' => ['sometimes', 'numeric', 'min:0', 'lt:10000'],
            'alert_on_signal_change' => ['required', 'boolean'],
            'alert_on_execution_failure' => ['required', 'boolean'],
            'digest_frequency' => ['required', Rule::in(['off', 'daily', 'weekly'])],
        ]);
        $data['max_signal_drift_bps'] ??= $item->clientSetting?->max_signal_drift_bps
            ?? config('client.default_max_signal_drift_bps');
        $data['paper_slippage_bps'] ??= $item->clientSetting?->paper_slippage_bps
            ?? config('client.default_paper_slippage_bps');

        $setting = ClientMarketSetting::query()->updateOrCreate([
            'user_id' => $request->user()->user_id, 'market_subscription_id' => $item->getKey(),
        ], $data);

        return response()->json(['api_version' => 1, 'settings' => $this->settingsPayload($setting)]);
    }

    private function settingsPayload(?ClientMarketSetting $setting): array
    {
        return [
            'max_order_quote' => $setting?->max_order_quote,
            'max_position_quote' => $setting?->max_position_quote,
            'reserve_quote' => $setting?->reserve_quote ?? '0',
            'max_spread_bps' => $setting?->max_spread_bps ?? '100',
            'max_taker_fee_bps' => $setting?->max_taker_fee_bps ?? '100',
            'max_signal_drift_bps' => $setting?->max_signal_drift_bps ?? (string) config('client.default_max_signal_drift_bps'),
            'min_signal_confidence' => $setting?->min_signal_confidence ?? '0.6',
            'block_conflicting_exposure' => (bool) ($setting?->block_conflicting_exposure ?? true),
            'paper_initial_quote' => $setting?->paper_initial_quote ?? (string) config('client.default_paper_quote'),
            'paper_slippage_bps' => $setting?->paper_slippage_bps ?? (string) config('client.default_paper_slippage_bps'),
            'alerts' => [
                'signal_change' => (bool) ($setting?->alert_on_signal_change ?? false),
                'execution_failure' => (bool) ($setting?->alert_on_execution_failure ?? false),
                'digest_frequency' => $setting?->digest_frequency ?? 'off',
            ],
        ];
    }
}
