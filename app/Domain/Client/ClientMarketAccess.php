<?php

namespace App\Domain\Client;

use App\Domain\Commercial\Emergency;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ClientMarketAccess
{
    /** Read pending state in the same snapshot as subscription ownership and activation. */
    public function subscriptions(User $user): Builder
    {
        $pending = DB::table('commercial_reservations')->selectRaw('1')
            ->whereColumn('user_id', 'market_subscriptions.user_id')
            ->whereColumn('target_market_id', 'market_subscriptions.market_id');

        return MarketSubscription::query()->where('user_id', $user->user_id)
            ->select('market_subscriptions.*')->selectSub($pending, 'pending_target')
            ->with('market.exchange', 'market.feed', 'market.latestSignal', 'clientSetting');
    }

    public function owned(User $user, string $subscriptionId): MarketSubscription
    {
        $subscription = $this->subscriptions($user)->find($subscriptionId);

        if ($subscription === null) {
            throw new NotFoundHttpException('Unknown market subscription.');
        }

        return $subscription;
    }

    /** A replay can name a pending market as either input, even via another subscription. */
    public function assertReplayAvailable(MarketSubscription $item, string ...$exchanges): void
    {
        $rules = Emergency::rules($item->user_id);
        foreach ($exchanges as $venue) {
            abort_if(Emergency::blocked($rules, $venue, $item->market->symbol, request()->header('X-Trademinator-Instance')) !== null, 403);
        }
        $pending = $item->pending_target || DB::table('commercial_reservations as r')
            ->join('markets as m', 'm.market_id', '=', 'r.target_market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('r.user_id', $item->user_id)->where('m.symbol', $item->market->symbol)
            ->whereIn('e.class', $exchanges)->exists();
        abort_if($pending, 409, 'Replay is unavailable for a pending market.');
    }

    public function active(User $user, string $subscriptionId): MarketSubscription
    {
        $subscription = $this->owned($user, $subscriptionId);
        abort_unless($subscription->active, 409, 'This market subscription is inactive. New trade decisions fail closed.');

        return $subscription;
    }
}
