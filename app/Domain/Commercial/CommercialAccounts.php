<?php

namespace App\Domain\Commercial;

use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CommercialAccounts
{
    public function __construct(private readonly CommercialSettings $settings, private readonly CommercialGrants $grants) {}

    private function versions(): Builder
    {
        return DB::table('commercial_plan_versions as v')->join('commercial_plans as p', 'p.id', '=', 'v.plan_id')
            ->select('v.*', 'p.slug', 'p.purchasable', 'p.is_public', 'p.status', 'p.current_version');
    }

    public function version(string $id): object
    {
        return $this->versions()->where('v.id', $id)->first()
            ?? throw new InvalidArgumentException('Unknown plan version.');
    }

    public function plan(string $slug): object
    {
        return $this->versions()->where('p.slug', $slug)->where('p.status', 'active')->whereColumn('v.version', 'p.current_version')->first()
            ?? throw new InvalidArgumentException('Choose an active plan.');
    }

    public function current(User $user): object
    {
        return DB::table('commercial_accounts')->where('user_id', $user->getKey())->first()
            ?? $this->locked($user, static fn (object $account): object => $account);
    }

    /** Serialize all writers for an account, including its first use. */
    public function locked(User $user, Closure $fn): mixed
    {
        return DB::transaction(function () use ($user, $fn): mixed {
            $id = $user->getKey();
            $person = DB::table('users')->where('user_id', $id)->lockForUpdate()->firstOrFail(['user_id', 'suspended_at']);
            $user->suspended_at = $person->suspended_at;
            $query = DB::table('commercial_accounts')->where('user_id', $id);
            $account = $query->lockForUpdate()->first();
            if (! $account) {
                $now = now('UTC');
                DB::table('commercial_accounts')->insert(['user_id' => $id, 'plan_version_id' => $this->plan('free')->id,
                    'type' => 'free', 'status' => 'active', 'starts_at' => $now, 'allowance_anchor' => $now, 'created_at' => $now, 'updated_at' => $now]);
                $account = $query->firstOrFail();
            }

            return $fn($account);
        }, 3);
    }

    public function deadline(object $account, ?int $graceDays = null): CarbonImmutable
    {
        $days = $account->status === 'cancelling' ? 0 : ($graceDays ?? (int) $this->settings->current()->grace_days);

        return CarbonImmutable::parse($account->ends_at, 'UTC')->addDays($days);
    }

    /** @return array<string,mixed> */
    public function access(User $user, object $account): array
    {
        $settings = $this->settings->current();
        if ($settings->credits_started_at ?? null) {
            return [
                'slots' => null, 'onboarding' => null, 'paper' => true, 'live' => false,
                'slug' => 'credits', 'unrestricted' => false, 'mode' => $settings->mode,
                'expired' => false, 'deadline' => null, 'grant_id' => null,
                'grant_start' => null, 'grant_end' => null, 'grant_type' => null,
            ];
        }
        $unrestricted = $user->isOwner() || $settings->mode === 'development';
        $paid = $account->type === 'paid';
        if (! isset(CommercialSettings::MODES[$settings->mode])
            || ! in_array($account->type, ['free', 'paid'], true)
            || ! in_array($account->status, $paid ? ['active', 'cancelling'] : ['active'], true)
            || ($paid && (! $account->ends_at || ! in_array($account->interval, ['monthly', 'annual'], true)))) {
            throw new InvalidArgumentException('Commercial account terms are invalid.');
        }
        $deadline = $paid ? $this->deadline($account, (int) $settings->grace_days) : null;
        $expired = $deadline && $deadline->lte(now());
        $version = $expired ? $this->plan('free') : $this->version($account->plan_version_id);
        if (($version->slug === 'free') !== (! $paid || $expired) || ($version->slug === 'free' && $version->live_trading)) {
            throw new InvalidArgumentException('Commercial account plan is inconsistent.');
        }

        return $this->grants->apply($user, $account, [
            'slots' => $unrestricted ? null : (int) $version->market_slots,
            'onboarding' => $unrestricted ? null : (int) $version->monthly_onboardings,
            'paper' => $unrestricted || (bool) $version->paper_trading,
            'live' => $unrestricted || (bool) $version->live_trading,
            'slug' => $version->slug, 'unrestricted' => $unrestricted,
            'mode' => $settings->mode, 'expired' => $expired, 'deadline' => $deadline,
        ]);
    }

    /** @param array<string,mixed> $details */
    public function event(User $user, string $action, array $details, ?string $actorId = null): void
    {
        DB::table('commercial_events')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'actor_id' => $actorId,
            'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now('UTC'),
        ]);
        $message = match ($action) {
            'recurring.paused' => 'Recurring billing has been paused.',
            'recurring.change_scheduled' => 'A subscription change has been scheduled. Review your next price and renewal date.',
            'recurring.cancelled' => 'Recurring billing has been cancelled.',
            'refund.requested' => 'Your refund request is being processed.',
            'invoice.corrected' => 'A corrected billing document is available.',
            default => null,
        };
        if ($message && ! ($details['silent'] ?? false)) {
            CommercialNotice::sendSafely($user, 'Subscription and billing update', $message);
        }
    }

    public function setFallback(User $user, ?string $marketId, ?array $order = null): void
    {
        $this->locked($user, function (object $account) use ($user, $marketId, $order): void {
            if ($marketId === null) {
                throw new InvalidArgumentException('Choose a replacement fallback; it cannot be cleared.');
            }
            if ($account->fallback_market_id === $marketId) {
                return;
            }
            $delisted = $account->fallback_market_id !== null && DB::table('market_feeds')
                ->where('market_id', $account->fallback_market_id)->where('status', 'delisted')->exists();
            if (! $delisted && $account->fallback_changed_at !== null
                && app(CreditLedger::class)->balance($user) === 0
                && CarbonImmutable::parse($account->fallback_changed_at, 'UTC')
                    ->addSeconds((int) config('commercial.fallback_switch_seconds'))->isFuture()) {
                throw new InvalidArgumentException('Free fallback can be changed once every 24 hours.');
            }
            if (! in_array($marketId, app(MarketSlots::class)->active($user), true)
                || ! app(MarketReadiness::class)->ready($marketId)) {
                throw new InvalidArgumentException('Choose an active, production-ready fallback market.');
            }
            // Capture the previous effective order before changing the pin.
            $hours = app(MarketHours::class);
            $order ??= $hours->renewalOrder($user)->pluck('id')->all();
            DB::table('commercial_accounts')->where('user_id', $account->user_id)->update(['fallback_market_id' => $marketId, 'fallback_changed_at' => now('UTC'), 'updated_at' => now()]);
            if ($order !== []) {
                $hours->prioritize($user, $order);
            }
            $this->event($user, 'fallback.selected', ['market_id' => $marketId], $user->getKey());
        });
    }

    /** @param list<string> $marketIds */
    public function setRetention(User $user, array $marketIds): void
    {
        $this->locked($user, function (object $account) use ($user, $marketIds): void {
            $access = $this->access($user, $account);
            $active = app(MarketSlots::class)->active($user);
            $limit = $this->version($account->plan_version_id)->market_slots;
            if (! $access['grant_id'] || ! $access['grant_end'] || ! array_is_list($marketIds)
                || count($marketIds) !== min(count($active), (int) $limit)
                || count(array_unique($marketIds)) !== count($marketIds) || array_diff($marketIds, $active)) {
                throw new InvalidArgumentException('Select active markets to keep within your regular capacity.');
            }
            DB::table('commercial_accounts')->where('user_id', $account->user_id)->update(['retention' => json_encode($marketIds, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->event($user, 'grant.retention', ['markets' => $marketIds], $user->getKey());
        });
    }
}
