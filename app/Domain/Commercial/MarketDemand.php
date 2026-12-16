<?php

namespace App\Domain\Commercial;

use App\Models\Market;
use App\Models\MarketSubscription;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/** Background preparation only. User access and signals always require active subscriptions. */
final class MarketDemand
{
    /** Apply inside a grouped where() on market_subscriptions. */
    public static function forPreparation(Builder|EloquentBuilder $query): void
    {
        $query->where('market_subscriptions.active', true)
            ->orWhereExists(fn (Builder $reserved): Builder => $reserved->selectRaw('1')
                ->from('commercial_reservations as reservations')
                ->join('users as reservation_owner', 'reservation_owner.user_id', '=', 'reservations.user_id')
                ->whereNull('reservation_owner.suspended_at')
                ->whereColumn('reservations.user_id', 'market_subscriptions.user_id')
                ->whereColumn('reservations.target_market_id', 'market_subscriptions.market_id'));
    }

    /** Prefer a reservation so the first actual worker can record the start in the same lookup. */
    public static function source(Market $market): ?MarketSubscription
    {
        return $market->subscriptions()->where(self::forPreparation(...))
            ->whereHas('user', fn ($query) => $query->whereNull('suspended_at'))
            ->orderBy('active')->first(['market_id', 'active']);
    }

    public static function started(MarketSubscription $source): void
    {
        if (! $source->active) {
            app(OnboardingAllowance::class)->started($source->market_id);
        }
    }
}
