<?php

namespace App\Domain\Commercial;

use App\Domain\MarketData\MarketFeedDispatcher;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class MarketSlots
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly CommercialSettings $settings,
        private readonly MarketReadiness $readiness,
        private readonly OnboardingAllowance $allowance,
    ) {}

    private function reservations(User $user): Builder
    {
        return DB::table('commercial_reservations')->where('user_id', $user->getKey());
    }

    /** @return list<string> */
    public function active(User $user): array
    {
        return $user->subscriptions()->where('active', true)->orderBy('created_at')->orderBy('market_subscription_id')->pluck('market_id')->all();
    }

    public function fallback(User $user, ?string $preferred): ?string
    {
        $active = $this->active($user);
        if ($preferred && in_array($preferred, $active, true) && $this->readiness->ready($preferred)) {
            return $preferred;
        }
        foreach ($active as $id) {
            if ($this->readiness->ready($id)) {
                return $id;
            }
        }

        return null;
    }

    private function lockMarkets(array $ids): void
    {
        $ids = array_unique(array_filter($ids));
        if (DB::table('markets')->whereIn('market_id', $ids)->orderBy('market_id')->lockForUpdate()->pluck('market_id')->count() !== count($ids)) {
            throw new InvalidArgumentException('Unknown market.');
        }
    }

    public function used(User $user): int
    {
        return $user->subscriptions()->where('active', true)->count()
            + $this->reservations($user)->whereNull('current_market_id')->count();
    }

    /** Use the same priority on reads and when reconciling expired grants.
     * @return list<string>
     */
    public function retainedMarkets(User $user, object $account, array $access, ?string $originalMarkets): array
    {
        $chosen = json_decode($account->retention ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if ($access['slug'] === 'free') {
            return array_values(array_filter([$this->fallback($user, $chosen[0] ?? $account->fallback_market_id)]));
        }
        $active = $this->active($user);
        $original = json_decode($originalMarkets ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $keep = array_values(array_unique([...array_intersect($chosen, $active), ...array_intersect($original, $active), ...$active]));

        return array_slice($keep, 0, $access['slots']);
    }

    private function ensureRoom(User $user, object $account, bool $adding): array
    {
        if ($user->suspended_at !== null) {
            throw new InvalidArgumentException('The account is suspended.');
        }
        $access = $this->accounts->access($user, $account);
        if ($access['slots'] !== null) {
            $used = $this->used($user);
            if ($used + (int) $adding > $access['slots']) {
                throw new InvalidArgumentException('You have reached the market limit for this account. Choose a market to replace under Subscription.');
            }
        }

        return $access;
    }

    private function checkSwap(User $user, string $current, string $target): void
    {
        if ($current === $target || ! $user->subscriptions()->where('market_id', $current)->where('active', true)->exists()
            || $this->reservations($user)->where('current_market_id', $current)->exists()) {
            throw new InvalidArgumentException('Choose an active market without another replacement.');
        }
    }

    private function requireAvailable(User $user, string $target): void
    {
        if ($user->subscriptions()->where('market_id', $target)->where('active', true)->exists()
            || $this->reservations($user)->where('target_market_id', $target)->exists()
            || $this->readiness->delisted($target)) {
            throw new InvalidArgumentException('The market is already in use or no longer listed.');
        }
    }

    /** Called inside the account lock after exchange validation. */
    public function assign(User $user, object $account, Market $market, ?string $current = null): MarketSubscription
    {
        $target = $market->getKey();
        $this->lockMarkets([$target, $current]);
        $existing = $user->subscriptions()->where('market_id', $target)->first();
        if (! $current && $existing?->active && ! $user->suspended_at) {
            return $existing;
        }
        $this->requireAvailable($user, $target);
        if ($current) {
            $this->checkSwap($user, $current, $target);
        }
        $access = $this->ensureRoom($user, $account, $current === null);
        if (($access['unrestricted'] && ! $current) || $this->readiness->ready($target)) {
            if ($current) {
                $this->deactivate($user, $current);
            }

            return $this->activate($user, $target);
        }
        $this->allowance->reserve($user, $account, $access, $target);

        return $this->reserve($user, $target, $current, 'requested');
    }

    private function reserve(User $user, string $target, ?string $current, string $kind): MarketSubscription
    {
        $id = (string) Str::uuid7();
        DB::table('commercial_reservations')->insert([
            'id' => $id, 'user_id' => $user->getKey(), 'target_market_id' => $target, 'current_market_id' => $current,
            'kind' => $kind, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = MarketSubscription::query()->firstOrCreate(['market_id' => $target, 'user_id' => $user->getKey()], ['active' => false]);
        if ($item->active) {
            $this->deactivate($user, $target);
            $item->refresh();
        }
        $this->wake($target);
        $this->accounts->event($user, 'replacement.reserved', compact('id', 'target', 'current', 'kind'), $user->getKey());

        return $item;
    }

    private function wake(string $marketId): void
    {
        $feed = MarketFeed::query()->firstOrCreate(['market_id' => $marketId], ['status' => 'pending', 'next_pull_at' => now()]);
        $woken = MarketFeed::query()->whereKey($marketId)->whereNull('lease_token')->where('status', '<>', 'delisted')
            ->where(fn ($q) => $q->whereNull('next_pull_at')->orWhereIn('status', ['idle', 'error', 'blocked']))
            ->update(['next_pull_at' => now(), 'status' => 'pending']);
        if (($feed->wasRecentlyCreated || $woken) && ! in_array(config('queue.default'), ['sync', 'null'], true)) {
            // The existing collector checks committed demand and takes a shared feed lease.
            // A queue failure leaves the feed due for the regular scheduler.
            DB::afterCommit(fn () => rescue(fn () => app(MarketFeedDispatcher::class)->dispatchOne($marketId)));
        }
    }

    private function activate(User $user, string $marketId): MarketSubscription
    {
        $subscription = MarketSubscription::query()->updateOrCreate(['market_id' => $marketId, 'user_id' => $user->getKey()], ['active' => true]);
        $this->wake($marketId);

        return $subscription;
    }

    private function idleIfUnused(string $marketId): void
    {
        if (! MarketSubscription::query()->where('market_id', $marketId)->where(MarketDemand::forPreparation(...))->exists()) {
            MarketFeed::query()->whereKey($marketId)->whereNull('lease_token')->where('status', '<>', 'delisted')
                ->update(['status' => 'idle', 'next_pull_at' => null]);
        }
    }

    private function deactivate(User $user, string $marketId): void
    {
        $user->subscriptions()->where('market_id', $marketId)->where('active', true)->update(['active' => false]);
        // Preserve the explicit fallback selection and its rolling cooldown.
        $this->idleIfUnused($marketId);
    }

    private function find(User $user, string $id): object
    {
        return $this->reservations($user)->where('id', $id)->first() ?? throw new InvalidArgumentException('This reservation is no longer available.');
    }

    public function temporary(User $user, string $unavailable, string $ready): void
    {
        $this->accounts->locked($user, function (object $account) use ($user, $unavailable, $ready): void {
            $this->lockMarkets([$unavailable, $ready]);
            $this->ensureRoom($user, $account, false);
            $this->checkSwap($user, $unavailable, $ready);
            $this->requireAvailable($user, $ready);
            if ($this->readiness->ready($unavailable) || $this->readiness->delisted($unavailable) || ! $this->readiness->ready($ready)) {
                throw new InvalidArgumentException('Temporary access requires one unavailable market and a ready alternative.');
            }
            $this->reserve($user, $unavailable, $ready, 'recovery');
            $this->activate($user, $ready);
        });
    }

    public function fill(User $user, string $id, string $ready): void
    {
        $this->accounts->locked($user, function (object $account) use ($user, $id, $ready): void {
            $slot = $this->find($user, $id);
            $this->lockMarkets([$slot->target_market_id, $ready]);
            $this->ensureRoom($user, $account, false);
            $this->requireAvailable($user, $ready);
            if ($slot->current_market_id || $slot->ready_at || ! $this->readiness->ready($ready)) {
                throw new InvalidArgumentException('Choose a pending request without a temporary market and select a ready market.');
            }
            $this->activate($user, $ready);
            $this->reservations($user)->where('id', $id)->update(['current_market_id' => $ready, 'updated_at' => now()]);
            $this->accounts->event($user, 'replacement.temporary', compact('id', 'ready'), $user->getKey());
        });
    }

    public function unsubscribe(User $user, string $marketId): void
    {
        $this->accounts->locked($user, function () use ($user, $marketId): void {
            $this->lockMarkets([$marketId]);
            if ($target = $this->reservations($user)->where('target_market_id', $marketId)->first()) {
                $this->close($user, $target, 'cancelled');
            }
            $this->reservations($user)->where('current_market_id', $marketId)->update(['current_market_id' => null, 'updated_at' => now()]);
            $this->deactivate($user, $marketId);
        });
    }

    public function dismiss(User $user, string $id): void
    {
        $this->accounts->locked($user, function () use ($user, $id): void {
            $slot = $this->find($user, $id);
            $this->lockMarkets([$slot->target_market_id]);
            $this->close($user, $slot, 'cancelled');
        });
    }

    private function close(User $user, object $slot, string $reason): void
    {
        $target = $slot->target_market_id;
        $this->reservations($user)->where('id', $slot->id)->delete();
        $this->allowance->release($target, $reason === 'failed');
        $this->idleIfUnused($target);
        $this->accounts->event($user, 'replacement.'.$reason, ['id' => $slot->id, 'market_id' => $target]);
    }

    /** Inside an account lock. Retain historical rows for reconciliation. */
    public function retain(User $user, array $marketIds): void
    {
        $drop = array_diff($this->active($user), $marketIds);
        $pending = $this->reservations($user)->get();
        $this->lockMarkets([...$drop, ...$pending->pluck('target_market_id')->all()]);
        foreach ($pending as $slot) {
            $this->close($user, $slot, 'cancelled');
        }
        foreach ($drop as $id) {
            $this->deactivate($user, $id);
        }
    }

    public function restore(User $user, array $marketIds): void
    {
        $this->retain($user, $marketIds);
        $previous = $user->subscriptions()->whereIn('market_id', $marketIds)->where('active', false)->orderBy('market_id')->pluck('market_id')->all();
        $this->lockMarkets($previous);
        foreach ($previous as $id) {
            if (! $this->readiness->delisted($id)) {
                $this->activate($user, $id);
            }
        }
    }

    public function confirm(User $user, string $id): void
    {
        $message = $this->accounts->locked($user, function (object $account) use ($user, $id): ?string {
            $slot = $this->find($user, $id);
            $this->ensureRoom($user, $account, false);
            $target = $slot->target_market_id;
            $this->lockMarkets([$target, $slot->current_market_id]);
            if (! $slot->deadline_at) {
                return 'Preparation is still in progress.';
            }
            if (! $this->readiness->ready($target)) {
                $this->resetTimer($user, $slot);

                return 'Intelligence is unavailable. You will get a new confirmation period when it recovers.';
            }
            if (now()->gte($slot->deadline_at)) {
                $this->close($user, $slot, 'expired');

                return 'The confirmation period has expired.';
            }
            if ($slot->current_market_id) {
                $this->deactivate($user, $slot->current_market_id);
            }
            $this->activate($user, $target);
            $this->allowance->completed($target);
            $this->reservations($user)->where('id', $id)->delete();
            $this->accounts->event($user, 'replacement.confirmed', ['id' => $id, 'from' => $slot->current_market_id, 'to' => $target], $user->getKey());

            return null;
        });
        if ($message) {
            throw new InvalidArgumentException($message);
        }
    }

    private function resetTimer(User $user, object $slot): void
    {
        $this->reservations($user)->where('id', $slot->id)->update([
            'ready_at' => null, 'deadline_at' => null, 'reminded_at' => null, 'updated_at' => now(),
        ]);
        $this->accounts->event($user, 'replacement.interrupted', ['id' => $slot->id]);
    }

    public function reconcile(User $user, bool $reviewMarkets = true, bool $checkDelistings = true): void
    {
        $this->accounts->locked($user, function (object $account) use ($user, $reviewMarkets, $checkDelistings): void {
            if ($checkDelistings) {
                $delisted = $user->subscriptions()->where('active', true)->whereHas('market.feed', fn ($q) => $q->where('status', 'delisted'))->pluck('market_id');
                foreach ($delisted as $marketId) {
                    $this->reservations($user)->where('current_market_id', $marketId)->update(['current_market_id' => null]);
                    $this->deactivate($user, $marketId);
                    $this->accounts->event($user, 'market.delisted', ['market_id' => $marketId]);
                    $user->notify(new CommercialNotice('Market delisted', $this->label($marketId).' is no longer listed. You can select another market.'));
                }
            }
            if (! $reviewMarkets) {
                return;
            }
            $credits = CommercialSettings::creditsStarted();
            if ($credits && $user->suspended_at !== null) {
                return;
            }
            $pending = $this->reservations($user)->orderBy('target_market_id')->get();
            foreach ($pending as $slot) {
                $this->lockMarkets([$slot->target_market_id]);
                $this->review($user, $slot, $credits, $checkDelistings);
            }
        });
    }

    private function label(string $id): string
    {
        $market = Market::query()->with('exchange')->findOrFail($id);

        return $market->exchange->class.' '.$market->symbol;
    }

    private function review(User $user, object $slot, bool $credits, bool $checkDelistings): void
    {
        $id = $slot->target_market_id;
        $now = CarbonImmutable::now('UTC');
        if (! $this->readiness->ready($id)) {
            $failed = ($checkDelistings && $this->readiness->delisted($id)) || ($slot->kind === 'requested' && ! $slot->ready_at
                && DB::table('market_feeds')->where('market_id', $id)->where('updated_at', '>=', $slot->created_at)
                    ->where('status', 'blocked')->exists());
            if ($failed) {
                $this->close($user, $slot, 'failed');
                $user->notify(new CommercialNotice('Market preparation failed', $this->label($id).' could not be prepared. Any applicable onboarding charge was reversed.'));
            } elseif ($slot->ready_at) {
                $this->resetTimer($user, $slot);
            }

            return;
        }
        if ($credits) {
            // A pre-cutover replacement must never remove an existing subscription.
            $this->activate($user, $id);
            $this->allowance->completed($id);
            $this->reservations($user)->where('id', $slot->id)->delete();
            $this->accounts->event($user, 'market.activated', ['market_id' => $id, 'reservation_id' => $slot->id]);
            $user->notify(new CommercialNotice('Market ready', $this->label($id).' is ready and your subscription is active.'));

            return;
        }
        if (! $slot->ready_at) {
            $until = $now->addDays((int) $this->settings->current()->confirmation_days);
            $this->reservations($user)->where('id', $slot->id)->update(['ready_at' => $now, 'deadline_at' => $until, 'updated_at' => $now]);
            $this->allowance->completed($id);
            $this->accounts->event($user, 'replacement.ready', ['id' => $slot->id, 'until' => $until->toDateTimeString()]);
            $user->notify(new CommercialNotice('Market ready', $this->label($id).' is ready. Confirm the switch by '.$until->toDateTimeString().' UTC.'));
        } elseif ($now->gte($slot->deadline_at)) {
            $this->close($user, $slot, 'expired');
        } elseif (! $slot->reminded_at && $now->addDay()->gte($slot->deadline_at)) {
            $this->reservations($user)->where('id', $slot->id)->update(['reminded_at' => $now, 'updated_at' => $now]);
            $user->notify(new CommercialNotice('Market confirmation due', 'Confirm '.$this->label($id).' by '.$slot->deadline_at.' UTC to complete the switch.'));
        }
    }
}
