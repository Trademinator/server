<?php

namespace App\Domain\Commercial;

use App\Models\MarketFeed;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Server authority for paid time. Neither a paid term nor a claim authorizes an exchange order. */
final class MarketHours
{
    public function __construct(private readonly CreditLedger $ledger, private readonly ClientPresence $presence) {}

    /** @return array<string, mixed> */
    public function claim(User $user, string $subscriptionId, string $instanceId): array
    {
        $this->presence->validate($instanceId);

        return $this->locked($user, function () use ($user, $subscriptionId, $instanceId): array {
            $subscription = $this->subscriptions($user)->where('s.market_subscription_id', $subscriptionId)->first();
            abort_if($subscription === null, 404);
            abort_if(Emergency::blocked(Emergency::rules($user->getKey()), $subscription->exchange_class, $subscription->symbol, $instanceId) !== null, 403);
            if (! $subscription->active || $subscription->pending_target) {
                throw ValidationException::withMessages(['subscription_id' => 'Activate this subscription before claiming intelligence.']);
            }
            $now = CarbonImmutable::now('UTC');
            $identity = $this->identity($user, $subscription->exchange_class, $subscription->symbol);
            $row = DB::table('commercial_market_access')->where('identity_hash', $identity)->lockForUpdate()->first();
            if ($row !== null && $row->instance_id !== null && $row->instance_id !== $instanceId) {
                throw new MarketOwnershipConflict;
            }
            $instance = DB::table('commercial_client_instances')->where('user_id', $user->getKey())->where('instance_id', $instanceId)->first();
            $activation = $row === null || $row->state !== 'active' || ! $this->presence->online($instance, $now);
            $this->presence->start($user, $instanceId);
            self::invalidateCount($user);
            if ($row === null) {
                $id = (string) Str::uuid7();
                DB::table('commercial_market_access')->insert([
                    'id' => $id, 'user_id' => $user->getKey(), 'identity_hash' => $identity,
                    'exchange_class' => $subscription->exchange_class, 'symbol' => $subscription->symbol,
                    'instance_id' => $instanceId, 'state' => 'active', 'activated_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $id = $row->id;
                DB::table('commercial_market_access')->where('id', $id)->update([
                    'instance_id' => $instanceId, 'state' => 'active', 'updated_at' => $now,
                ]);
            }
            $this->renewLocked($user, $now, $activation ? $id : null);

            return $this->snapshot($user, $instanceId);
        });
    }

    /** @return array<string, mixed> */
    public function heartbeat(User $user, string $instanceId): array
    {
        $this->presence->validate($instanceId);

        return $this->locked($user, function () use ($user, $instanceId): array {
            abort_unless(DB::table('commercial_client_instances')->where('user_id', $user->getKey())
                ->where('instance_id', $instanceId)->exists(), 404, 'Claim a market before sending heartbeats.');
            $this->presence->touch($user, $instanceId);
            $this->renewLocked($user, CarbonImmutable::now('UTC'));

            return $this->snapshot($user, $instanceId);
        });
    }

    /** @return array<string, mixed> */
    public function stop(User $user, string $accessId, string $instanceId, string $state, bool $outstandingOrders): array
    {
        $this->presence->validate($instanceId);
        if (! in_array($state, ['stopping', 'stopped', 'monitoring'], true) || ($state === 'stopped' && $outstandingOrders)) {
            throw ValidationException::withMessages(['state' => 'Retain stopping or monitoring ownership while orders are outstanding.']);
        }

        return $this->locked($user, function () use ($user, $accessId, $instanceId, $state): array {
            $row = DB::table('commercial_market_access')->where('user_id', $user->getKey())->where('id', $accessId)->lockForUpdate()->first();
            abort_if($row === null, 404);
            if ($row->instance_id !== null && $row->instance_id !== $instanceId) {
                throw new MarketOwnershipConflict;
            }
            if ($row->instance_id === null && $state !== 'stopped') {
                throw ValidationException::withMessages(['state' => 'Claim this market before changing its state.']);
            }
            DB::table('commercial_market_access')->where('id', $accessId)->update([
                'state' => $state, 'instance_id' => $state === 'stopped' ? null : $instanceId, 'updated_at' => now('UTC'),
            ]);

            return $this->snapshot($user, $instanceId);
        });
    }

    /** @param list<string> $outstandingMarketIds
     * @return array<string, mixed>
     */
    public function shutdown(User $user, string $instanceId, array $outstandingMarketIds): array
    {
        $this->presence->validate($instanceId);

        return $this->locked($user, function () use ($user, $instanceId, $outstandingMarketIds): array {
            $query = DB::table('commercial_market_access')->where('user_id', $user->getKey())->where('instance_id', $instanceId);
            $rows = $query->lockForUpdate()->get();
            if (array_diff($outstandingMarketIds, $rows->pluck('id')->all())) {
                throw ValidationException::withMessages(['outstanding_market_ids' => 'Only markets controlled by this instance may be retained.']);
            }
            foreach ($rows as $row) {
                $retain = in_array($row->id, $outstandingMarketIds, true);
                DB::table('commercial_market_access')->where('id', $row->id)->update([
                    'state' => $retain ? 'stopping' : 'stopped', 'instance_id' => $retain ? $instanceId : null, 'updated_at' => now('UTC'),
                ]);
            }
            DB::table('commercial_client_instances')->where('user_id', $user->getKey())->where('instance_id', $instanceId)
                ->update(['stopped_at' => now('UTC')]);

            return $this->snapshot($user, $instanceId);
        });
    }

    /** @param list<string> $accessIds */
    public function prioritize(User $user, array $accessIds): void
    {
        $this->locked($user, function () use ($user, $accessIds): void {
            $query = DB::table('commercial_market_access')->where('user_id', $user->getKey());
            $owned = $query->lockForUpdate()->pluck('id', 'identity_hash')->all();
            if (! array_is_list($accessIds) || count(array_unique($accessIds)) !== count($accessIds) || array_diff($accessIds, $owned)) {
                throw ValidationException::withMessages(['market_ids' => 'Choose each of your claimed markets at most once.']);
            }
            $pinned = $owned[$this->fallbackIdentity($user) ?? ''] ?? null;
            if ($pinned !== null) {
                $accessIds = [$pinned, ...array_values(array_diff($accessIds, [$pinned]))];
            }
            $query->update(['priority' => null, 'updated_at' => now('UTC')]);
            foreach ($accessIds as $priority => $id) {
                DB::table('commercial_market_access')->where('id', $id)->update(['priority' => $priority]);
            }
        });
    }

    private static function invalidateCount(User $user): void
    {
        DB::afterCommit(function () use ($user) {
            try {
                Emergency::store()->forget('f2:count:'.Emergency::version().':'.$user->getKey());
            } catch (\Throwable) { /* A quota count expires in 30 seconds. */
            }
        });
    }

    /** Only ordinary authenticated reads can request early verification. A busy
     * renewer permits a bounded provisional response, never a new paid term. */
    public function boundary(User $user, string $instance): void
    {
        if (! Str::isUuid($instance)) {
            return;
        }
        $now = CarbonImmutable::now('UTC');
        if ($now->minute !== 0 && ! ($now->minute === 1 && $now->second === 0)) {
            return;
        }
        if (! DB::table('commercial_market_access')->where('user_id', $user->getKey())->where('instance_id', $instance)
            ->where('state', 'active')->whereBetween('paid_until', [$now->subSeconds(60), $now])->exists()) {
            return;
        }
        $lock = null;
        try {
            $lock = Emergency::store()->lock('commercial:renew:'.$user->getKey(), 65);
            $busy = ! $lock->get();
        } catch (\Throwable) {
            $busy = false;
            $lock = null;
        }
        if (! $busy) {
            try {
                $this->renew($user);
            } finally {
                if ($lock) {
                    try {
                        $lock->release();
                    } catch (\Throwable) {
                    }
                }
            }

            return;
        }
        if ($now->timestamp % 3600 >= 3) {
            return;
        }
        $fallback = $this->fallbackIdentity($user);
        if (! $fallback && CommercialSettings::creditsStarted()) {
            return;
        }
        $balance = $this->ledger->balance($user);
        if ($balance <= 0) {
            return;
        }
        $due = $this->renewable($user, $fallback, $now, false)->filter(fn ($r) => ! $r->paid_until || CarbonImmutable::parse($r->paid_until, 'UTC')->lte($now))->take($balance);
        $funded = $this->fundedAt($user, $due, $now);
        $proof = $this->continuityProof($user, $due, $now);
        foreach ($due->values() as $index => $row) {
            if ($row->instance_id === $instance && $this->continuous($row, $now, $funded, $proof, $index)) {
                request()->attributes->set('renewal_pending', true);
                request()->attributes->set('provisional:'.$row->id, $now->startOfHour()->addSeconds(3));
            }
        }
    }

    private function continuityProof(User $user, Collection $due, CarbonImmutable $now): array
    {
        $end = $now->startOfHour();
        if ($now->gt($end->addSeconds(60)) || $due->isEmpty()) {
            return [[], [], 0];
        }
        $prior = DB::table('commercial_market_terms')->whereIn('access_id', $due->pluck('id'))->where('ends_at', $end)->pluck('access_id')->flip()->all();
        $blocks = DB::table('emergency_controls')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $user->getKey()))
            ->where('created_at', '<=', $now)->where(fn ($q) => $q->whereNull('released_at')->orWhere('released_at', '>', $end))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $end))->get()->map(fn ($r) => (array) $r)->all();
        $opening = DB::table('commercial_credit_entries')->where('user_id', $user->getKey())->where('created_at', '<=', $end->format('Y-m-d H:i:s.u'))->orderByDesc('sequence')->value('balance_after');

        return [$prior, $blocks, (int) $opening];
    }

    private function continuous(object $row, CarbonImmutable $now, ?CarbonImmutable $fundedAt, array $proof, int $index): bool
    {
        if (! $row->paid_until) {
            return false;
        }
        $end = CarbonImmutable::parse($row->paid_until, 'UTC');
        if (! $end->equalTo($now->startOfHour()) || $now->gt($end->addSeconds(60)) || $fundedAt?->gt($end)
           || CarbonImmutable::parse($row->updated_at, 'UTC')->gt($end)) {
            return false;
        }

        return isset($proof[0][$row->id]) && $proof[2] > $index
            && ! Emergency::blocked($proof[1], $row->exchange_class, $row->symbol, $row->instance_id, true);
    }

    public function scheduledRenew(User $user): int
    {
        try {
            $lock = Emergency::store()->lock('commercial:renew:'.$user->getKey(), 65);
            if (! $lock->get()) {
                return 0;
            }
        } catch (\Throwable) {
            return $this->renew($user);
        }
        try {
            return $this->renew($user);
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    public function renew(User $user): int
    {
        return $this->locked($user, fn (): int => $this->renewLocked($user, CarbonImmutable::now('UTC')));
    }

    /** @return list<string> */
    public function dashboardMarkets(User $user): array
    {
        if ($user->suspended_at !== null || ! $user->hasVerifiedEmail()) {
            return [];
        }
        $fallback = $this->ledger->balance($user) === 0 ? $this->fallbackIdentity($user) : null;
        $rules = Emergency::rules($user->getKey());
        $allowed = $this->ordered($user, $fallback)->filter(fn (object $row) => ! Emergency::blocked($rules, $row->exchange_class, $row->symbol, $row->instance_id) && $row->state === 'active'
            && ($row->identity_hash === $fallback || ($row->paid_until && CarbonImmutable::parse($row->paid_until, 'UTC')->isFuture())))
            ->pluck('identity_hash')->all();

        return $this->subscriptions($user)->where('s.active', true)->whereNull('r.id')->get()
            ->filter(fn (object $s) => in_array($this->identity($user, $s->exchange_class, $s->symbol), $allowed, true))
            ->pluck('market_id')->values()->all();
    }

    /** @return array<string, mixed> */
    public function snapshot(User $user, string $instanceId): array
    {
        $this->presence->validate($instanceId);
        $now = CarbonImmutable::now('UTC');
        $subscriptions = $this->subscriptions($user)->where('s.active', true)->whereNull('r.id')->get();
        $fallback = $this->fallbackIdentity($user);
        $balance = $this->ledger->balance($user);
        $instances = DB::table('commercial_client_instances')->where('user_id', $user->getKey())->get()->keyBy('instance_id');
        $rules = Emergency::rules($user->getKey());
        $rows = $this->ordered($user, $fallback);
        $accepted = DocumentAcceptance::current($user, DocumentAcceptance::LIVE);
        $enabled = $user->suspended_at === null && $user->hasVerifiedEmail();

        return [
            'fallback_required' => $fallback === null && CommercialSettings::creditsStarted(),
            'fallback_market_id' => DB::table('commercial_accounts')->where('user_id', $user->getKey())->value('fallback_market_id'),
            'live_disclosures_current' => $accepted,
            'ever_funded' => DB::table('commercial_credit_entries')->where('user_id', $user->getKey())->where('delta', '>', 0)->exists(),
            'recent_activity' => DB::table('commercial_credit_entries')->where('user_id', $user->getKey())->orderByDesc('sequence')->limit(20)->get(['kind', 'delta', 'balance_after', DB::raw("CASE WHEN actor_id IS NULL THEN reason ELSE 'Credit adjustment' END AS reason"), 'created_at'])->all(),
            'protocol_version' => 1, 'checked_at' => $now->toIso8601ZuluString(),
            'heartbeat_seconds' => (int) config('commercial.heartbeat_seconds'),
            'offline_grace_seconds' => (int) config('commercial.offline_grace_seconds'),
            'markets' => $rows->map(function (object $row, int $index) use ($user, $instanceId, $now, $subscriptions, $fallback, $balance, $instances, $enabled, $accepted, $rules): array {
                $sub = $subscriptions->first(fn (object $s): bool => $this->identity($user, $s->exchange_class, $s->symbol) === $row->identity_hash);
                $paid = $row->paid_until !== null && CarbonImmutable::parse($row->paid_until, 'UTC')->gt($now);
                $owned = $row->instance_id === $instanceId;
                $unavailable = in_array($sub?->feed_status, MarketFeed::UNAVAILABLE, true);
                $preparing = $sub !== null && ! $unavailable && $row->paid_until === null
                    && ! app(MarketReadiness::class)->ready($sub->market_id);
                $available = $sub !== null && ! $unavailable && ! $preparing;
                $active = ! Emergency::blocked($rules, $row->exchange_class, $row->symbol, $instanceId) && $enabled && $available && $row->state === 'active' && $owned;
                $until = $row->paid_until === null ? null : CarbonImmutable::parse($row->paid_until, 'UTC');
                $pending = request()->attributes->get('provisional:'.$row->id);
                $provisional = ! $paid && $active && $pending && $pending->gt($now) && $balance > 0 && ! Emergency::blocked($rules, $row->exchange_class, $row->symbol, $instanceId, true);
                if ($provisional) {
                    $until = $pending;
                    $paid = true;
                    request()->attributes->set('provisional_deadline', $pending);
                }
                $free = $available && ! $paid && $balance === 0 && $row->identity_hash === $fallback;
                $online = $this->presence->online($instances->get($row->instance_id), $now);

                return [
                    'id' => $row->id, 'subscription_id' => $sub?->market_subscription_id,
                    'exchange' => $row->exchange_class, 'symbol' => $row->symbol, 'state' => $row->state,
                    'owned_by_this_instance' => $owned, 'priority' => $fallback !== null ? $index : ($row->priority === null ? null : (int) $row->priority),
                    'paid_until' => $until?->toIso8601ZuluString(), 'provisional' => (bool) $provisional,
                    'preparing_intelligence' => $preparing,
                    'paid' => $paid, 'free_fallback' => $free, 'online' => $online,
                    'renewal_enabled' => ! Emergency::blocked($rules, $row->exchange_class, $row->symbol, $row->instance_id, true) && $enabled && $available && $row->state === 'active' && $online,
                    'permissions' => [
                        'intelligence' => $active && ($paid || $free),
                        'paper_trading' => $active && ($paid || $free),
                        'live_trading' => $active && $paid && $accepted,
                    ],
                ];
            })->values()->all(),
        ];
    }

    private function renewable(User $user, ?string $fallback, CarbonImmutable $now, bool $lock): Collection
    {
        $subscriptions = $this->subscriptions($user)->where('s.active', true)->whereNull('r.id')->get();
        $identities = $subscriptions->reject(fn ($s) => in_array($s->feed_status, MarketFeed::UNAVAILABLE, true))
            ->mapWithKeys(fn ($s) => [$this->identity($user, $s->exchange_class, $s->symbol) => $s])->all();
        $instances = DB::table('commercial_client_instances')->where('user_id', $user->getKey())->get()->keyBy('instance_id');
        $rules = Emergency::rules($user->getKey());

        return $this->ordered($user, $fallback, $lock)->filter(fn (object $row): bool => ! Emergency::blocked($rules, $row->exchange_class, $row->symbol, $row->instance_id, true) && $row->state === 'active'
            && isset($identities[$row->identity_hash])
            && $this->presence->online($instances->get($row->instance_id), $now)
            // Check before allocating the balance, so a cold market cannot starve a ready one.
            && ($row->paid_until !== null || app(MarketReadiness::class)->ready($identities[$row->identity_hash]->market_id))
        )->each(function ($row) use ($identities) {
            $row->subscription_id = $identities[$row->identity_hash]->market_subscription_id;
        });

    }

    private function fundedAt(User $user, Collection $due, CarbonImmutable $now): ?CarbonImmutable
    {
        $partialHour = ! $now->equalTo($now->startOfHour());
        $fundedAt = null;
        $earliestExpiry = $due->min('paid_until');
        if ($partialHour && $earliestExpiry !== null) {
            // One indexed lookup for the whole batch. A positive entry equal to the
            // resulting balance is a transition from zero, not a regular top-up.
            $transition = DB::table('commercial_credit_entries')
                ->where('user_id', $user->getKey())
                ->where('created_at', '>', $earliestExpiry)
                ->where('delta', '>', 0)
                ->whereColumn('balance_after', 'delta')
                ->orderByDesc('created_at')->value('created_at');
            $fundedAt = $transition === null ? null : CarbonImmutable::parse($transition, 'UTC');
        }

        return $fundedAt;
    }

    private function term(object $row, CarbonImmutable $now, ?CarbonImmutable $fundedAt, ?string $activationId): array
    {
        $partialHour = ! $now->equalTo($now->startOfHour());
        // A first paid term can follow a free claim. Later terms require
        // funding after paid time actually expired, even if renewal ran late.
        $fromFree = $row->paid_until === null
            || ($fundedAt !== null && $fundedAt->gt(CarbonImmutable::parse($row->paid_until, 'UTC')));
        $bonus = $partialHour && ($row->id === $activationId || $fromFree)
            && ($row->last_bonus_at === null || CarbonImmutable::parse($row->last_bonus_at, 'UTC')
                ->addSeconds((int) config('commercial.activation_bonus_window_seconds'))->lte($now));
        $end = $now->startOfHour()->addHours($bonus ? 2 : 1);

        return [$bonus, $end];
    }

    public function forecastMarkets(User $user, CarbonImmutable $now): array
    {
        $fallback = $this->fallbackIdentity($user);
        if ($fallback === null && CommercialSettings::creditsStarted()) {
            return [];
        }
        $rows = $this->renewable($user, $fallback, $now, false);
        $due = $rows->filter(fn ($r) => ! $r->paid_until || CarbonImmutable::parse($r->paid_until, 'UTC')->lte($now));
        $fundedAt = $due->isEmpty() ? null : $this->fundedAt($user, $due, $now);
        $markets = [];
        foreach ($rows as $row) {
            $at = $row->paid_until ? CarbonImmutable::parse($row->paid_until, 'UTC')->max($now) : $now;
            [, $next] = $this->term($row, $at, $fundedAt, null);
            $markets[] = ['due' => $at->timestamp, 'next' => $next->timestamp, 'instance' => $row->instance_id, 'name' => $row->exchange_class.' · '.$row->symbol];
        }

        return $markets;
    }

    /** Caller holds the same user lock as CreditLedger. Never backfill elapsed hours. */
    private function renewLocked(User $user, CarbonImmutable $now, ?string $activationId = null): int
    {
        $balance = $this->ledger->balance($user);
        $fallback = $this->fallbackIdentity($user);
        if ($balance === 0 || ($fallback === null && CommercialSettings::creditsStarted())) {
            return 0;
        }
        $due = $this->renewable($user, $fallback, $now, true)
            ->filter(fn ($row) => $row->paid_until === null || CarbonImmutable::parse($row->paid_until, 'UTC')->lte($now))->take($balance);
        $fundedAt = $this->fundedAt($user, $due, $now);
        $charged = 0;
        if ($due->isEmpty()) {
            return 0;
        }
        $revision = Emergency::version();
        $proof = $this->continuityProof($user, $due, $now);
        $seen = DB::table('commercial_client_instances')->where('user_id', $user->getKey())->pluck('last_seen_at', 'instance_id');
        foreach ($due as $row) {
            [$bonus,$end] = $this->term($row, $now, $fundedAt, $activationId);
            $continuous = ! $bonus && $activationId !== $row->id && $this->continuous($row, $now, $fundedAt, $proof, $charged);
            $start = $continuous ? $now->startOfHour() : $now;
            $termId = (string) Str::uuid7();
            $entry = $this->ledger->debit($user, 'market-hour:'.$row->id.':'.$end->getTimestamp(), 1,
                'Intelligence '.$row->exchange_class.' '.$row->symbol.' through '.$end->toIso8601ZuluString());
            DB::table('commercial_market_terms')->insert([
                'id' => $termId, 'access_id' => $row->id, 'entry_id' => $entry->id,
                'starts_at' => $start, 'paid_hour_starts_at' => $bonus ? $end->subHour() : $start,
                'ends_at' => $end, 'activation_bonus' => $bonus, 'created_at' => $now,
            ]);
            DB::table('commercial_market_access')->where('id', $row->id)->update([
                'paid_until' => $end, 'last_bonus_at' => $bonus ? $now : $row->last_bonus_at, 'updated_at' => $now,
            ]);
            DB::table('commercial_renewal_evidence')->insert(['term_id' => $termId, 'access_state' => $row->state, 'subscription_id' => $row->subscription_id, 'instance_id' => $row->instance_id, 'executed_at' => $now->format('Y-m-d H:i:s.u'),
                'last_seen_at' => $seen[$row->instance_id], 'previous_end' => $row->paid_until, 'continuous' => $continuous, 'position' => $charged + 1, 'opening' => $balance,
                'fallback' => $fallback === $row->identity_hash, 'policy_revision' => $revision, 'bonus_window' => config('commercial.activation_bonus_window_seconds'), 'offline_grace' => config('commercial.offline_grace_seconds')]);
            $charged++;
        }

        if ($charged) {
            self::invalidateCount($user);
        }

        return $charged;
    }

    /** @return Collection<int, object> */
    public function renewalOrder(User $user): Collection
    {
        return $this->ordered($user, $this->fallbackIdentity($user));
    }

    /** @return Collection<int, object> */
    private function ordered(User $user, ?string $fallback, bool $lock = false): Collection
    {
        return DB::table('commercial_market_access')->where('user_id', $user->getKey())
            ->orderByRaw('CASE WHEN identity_hash = ? THEN 0 ELSE 1 END', [$fallback ?? ''])
            ->orderByRaw('CASE WHEN priority IS NULL THEN 1 ELSE 0 END')->orderBy('priority')
            ->orderBy('activated_at')->orderBy('id')->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->get();
    }

    private function fallbackIdentity(User $user): ?string
    {
        $market = DB::table('commercial_accounts as a')->join('markets as m', 'm.market_id', '=', 'a.fallback_market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')->where('a.user_id', $user->getKey())
            ->first(['e.class', 'm.symbol']);

        return $market === null ? null : $this->identity($user, $market->class, $market->symbol);
    }

    private function subscriptions(User $user): Builder
    {
        return DB::table('market_subscriptions as s')->join('markets as m', 'm.market_id', '=', 's.market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')->where('s.user_id', $user->getKey())
            ->leftJoin('market_feeds as f', 'f.market_id', '=', 's.market_id')
            ->leftJoin('commercial_reservations as r', function (JoinClause $join): void {
                $join->on('r.user_id', '=', 's.user_id')->on('r.target_market_id', '=', 's.market_id');
            })
            ->select('s.market_subscription_id', 's.market_id', 's.active', 'f.status as feed_status', 'r.id as pending_target', 'e.class as exchange_class', 'm.symbol');
    }

    private function identity(User $user, string $exchange, string $symbol): string
    {
        return hash('sha256', json_encode([$user->getKey(), strtolower(trim($exchange)), strtoupper(trim($symbol))], JSON_THROW_ON_ERROR));
    }

    private function locked(User $user, Closure $callback): mixed
    {
        return DB::transaction(function () use ($user, $callback): mixed {
            $person = DB::table('users')->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail(['suspended_at', 'email_verified_at']);
            abort_if($person->suspended_at !== null || $person->email_verified_at === null, 403, 'Commercial access is unavailable.');

            return $callback();
        }, 5);
    }
}
