<?php

namespace App\Domain\Commercial;

use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SubscriptionLifecycle
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly CommercialSettings $settings,
        private readonly MarketSlots $slots,
        private readonly CommercialGrants $grants,
    ) {}

    /** @param list<string> $keepMarketIds */
    public function schedule(User $user, string $planSlug, string $interval, array $keepMarketIds): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        $this->accounts->locked($user, function (object $account) use ($user, $planSlug, $interval, $keepMarketIds): void {
            $this->requireCurrent($account);
            $this->requireInterval($interval);
            $current = $this->accounts->version($account->plan_version_id);
            $next = $this->accounts->plan($planSlug);
            if ($account->status !== 'active' || ! $next->purchasable || ! $next->is_public || $next->slug === 'free'
                || $next->market_slots > $current->market_slots || $this->grants->hasScheduled($user)) {
                throw new InvalidArgumentException('Choose an available renewal plan. Upgrades require a verified payment.');
            }
            $active = $this->slots->active($user);
            if (! array_is_list($keepMarketIds) || array_filter($keepMarketIds, fn (mixed $id): bool => ! is_string($id))
                || count(array_unique($keepMarketIds)) !== count($keepMarketIds) || array_diff($keepMarketIds, $active)
                || count($keepMarketIds) > $next->market_slots
                || (count($active) > $next->market_slots && count($keepMarketIds) !== (int) $next->market_slots)) {
                throw new InvalidArgumentException('Select the active markets to keep within the new capacity.');
            }
            $change = ['slug' => $planSlug, 'version_id' => $next->id, 'interval' => $interval, 'market_ids' => $keepMarketIds];
            $this->save($user, ['scheduled_change' => json_encode($change, JSON_THROW_ON_ERROR)]);
            $this->accounts->event($user, 'subscription.scheduled', $change, $user->user_id);
        });
    }

    public function cancel(User $user): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        $this->accounts->locked($user, function (object $account) use ($user): void {
            $this->requireCurrent($account);
            if ($account->status !== 'cancelling') {
                $this->save($user, ['status' => 'cancelling', 'scheduled_change' => null]);
                $this->accounts->event($user, 'subscription.cancelling', ['ends_at' => $account->ends_at], $user->user_id);
            }
        });
    }

    public function resume(User $user): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        $this->accounts->locked($user, function (object $account) use ($user): void {
            $this->requireCurrent($account);
            if ($this->grants->hasScheduled($user)) {
                throw new InvalidArgumentException('A complimentary period is scheduled.');
            }
            if ($account->status === 'cancelling' || $account->scheduled_change !== null) {
                $this->save($user, ['status' => 'active', 'scheduled_change' => null]);
                $this->accounts->event($user, 'subscription.resumed', ['ends_at' => $account->ends_at], $user->user_id);
            }
        });
    }

    /** Pending or failed attempts never replace paid access or reset the deadline. */
    public function recordAttempt(User $user, string $eventKey, string $state): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        if (! in_array($state, ['pending', 'failed'], true)) {
            throw new InvalidArgumentException('Unknown payment attempt state.');
        }
        $this->accounts->locked($user, function (object $account) use ($user, $eventKey, $state): void {
            if ($this->recordOnce($user, $eventKey, ['state' => $state])) {
                $this->accounts->event($user, 'payment.'.$state, ['ends_at' => $account->ends_at]);
                if ($state === 'failed') {
                    $user->notify(new CommercialNotice('Payment failed', 'Review your payment method. This attempt does not extend your current access.'));
                }
            }
        });
        $this->expire($user);
    }

    /**
     * Trusted adapter boundary only. The adapter verifies the recurring agreement,
     * payer, amount and price revision before passing a provider-scoped event key.
     * Deferred changes are delivered at renewal. No payment is initiated here.
     */
    public function recordPayment(
        User $user,
        string $eventKey,
        string $versionId,
        string $interval,
        CarbonImmutable $paidThrough,
        CarbonImmutable $occurredAt,
    ): void {
        $this->requireInterval($interval);
        $paidThrough = $paidThrough->utc()->startOfSecond();
        $occurredAt = $occurredAt->utc()->startOfSecond();
        $receipt = ['version_id' => $versionId, 'interval' => $interval, 'paid_through' => $paidThrough->toDateTimeString(),
            'occurred_at' => $occurredAt->toDateTimeString()];

        $this->accounts->locked($user, function (object $account) use ($user, $eventKey, $versionId, $interval, $paidThrough, $occurredAt, $receipt): void {
            if (! $this->recordOnce($user, $eventKey, $receipt)) {
                return;
            }
            if ($occurredAt->isFuture() || $paidThrough->lte(now()) || $this->grants->hasScheduled($user)
                || ($account->last_payment_at && $occurredAt->lte($account->last_payment_at))) {
                throw new InvalidArgumentException('The payment is stale, premature or conflicts with a scheduled grant.');
            }

            // A late callback can race the expiry sweep. The original deadline
            // determines the window regardless of when the worker runs.
            if ($account->type === 'paid' && $occurredAt->gt($this->accounts->deadline($account))) {
                $this->endPeriod($user, $account, 'expired');
                $account = DB::table('commercial_accounts')->where('user_id', $user->user_id)->firstOrFail();
            }
            $recovery = json_decode($account->recovery ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $paid = $account->type === 'paid';
            $withinWindow = $recovery && $occurredAt->lte($recovery['until']) && now()->lte($recovery['until']);
            $continuing = $paid || $withinWindow;
            $previous = $continuing ? $this->accounts->version($paid ? $account->plan_version_id : $recovery['version_id']) : null;
            $next = $this->accounts->version($versionId);
            $change = $paid ? json_decode($account->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR) : ($recovery['change'] ?? null);
            $samePlan = $previous?->plan_id === $next->plan_id;
            $this->requireTerms($next, $samePlan ? $previous : null);

            $upgrade = $paid && $next->market_slots > $previous->market_slots && $paidThrough->eq($account->ends_at);
            if ($paid && ($account->status === 'cancelling' || ($upgrade && $interval !== $account->interval)
                || (! $upgrade && $paidThrough->lte($account->ends_at)))) {
                throw new InvalidArgumentException('This payment cannot replace the current paid term.');
            }
            if ($continuing && ! $upgrade) {
                if ($change) {
                    if ($change['version_id'] !== $versionId || $change['interval'] !== $interval || ($paid && now()->lt($account->ends_at))) {
                        throw new InvalidArgumentException('The payment does not match the scheduled renewal.');
                    }
                } elseif (! $samePlan || $interval !== ($paid ? $account->interval : $recovery['interval'])) {
                    throw new InvalidArgumentException('Schedule the plan or interval change before renewal.');
                }
            }

            $values = [
                'type' => 'paid', 'status' => 'active', 'plan_version_id' => $versionId, 'interval' => $interval,
                'starts_at' => $paid ? $account->starts_at : $receipt['occurred_at'],
                'ends_at' => $receipt['paid_through'], 'allowance_anchor' => $continuing ? $account->allowance_anchor : $receipt['occurred_at'],
                'scheduled_change' => null, 'recovery' => null, 'last_payment_at' => $receipt['occurred_at'], 'last_payment_reference' => $eventKey,
            ];
            $this->save($user, $values);
            $effective = $this->accounts->access($user, (object) [...(array) $account, ...$values]);
            if (! $effective['unrestricted']) {
                $this->applyCapacity($user, $effective['slots'], $upgrade ? [] : ($change['market_ids'] ?? []), $withinWindow ? $recovery : null);
            }
            $action = match (true) {
                $withinWindow => 'recovered',
                $upgrade => 'upgraded',
                $paid => 'renewed',
                default => 'activated',
            };
            $this->accounts->event($user, 'subscription.'.$action, $receipt);
            if ($withinWindow) {
                $user->notify(new CommercialNotice('Subscription restored', 'Your paid capacity has been restored. Reauthorize live trading in the Client before resuming.'));
            }
        });
    }

    /** @param list<string> $selected */
    private function applyCapacity(User $user, ?int $slots, array $selected, ?array $recovery): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        $active = $this->slots->active($user);
        if ($recovery) {
            $original = $recovery['markets'];
            if ($active && ! array_intersect($active, $original)) {
                $original = array_diff($original, [$recovery['fallback']]);
            }
            // A paid downgrade selection takes precedence if expiry and the
            // renewal callback arrive in separate scheduler ticks.
            $markets = array_values(array_unique([...array_intersect($selected, $original), ...$active, ...$original]));
            $keep = array_slice($markets, 0, $slots);
            if (array_diff($active, $keep)) {
                $this->slots->retain($user, $keep);
            }
            $this->slots->restore($user, $keep);
        } elseif ($slots !== null && (count($active) > $slots || $this->hasExcessReservations($user, $slots - count($active)))) {
            $priority = array_intersect($selected, $active);
            $this->slots->retain($user, array_slice(array_values(array_unique([...$priority, ...$active])), 0, $slots));
        }
    }

    private function hasExcessReservations(User $user, int $remaining): bool
    {
        return DB::table('commercial_reservations')->where('user_id', $user->user_id)
            ->whereNull('current_market_id')->count() > $remaining;
    }

    public function expire(User $user): void
    {
        if (CommercialSettings::creditsStarted()) {
            return;
        }
        $this->accounts->locked($user, function (object $account) use ($user): void {
            if ($account->type === 'paid' && $this->accounts->deadline($account)->lte(now())) {
                $this->endPeriod($user, $account, 'expired');
            }
        });
    }

    /** Verified full refund or revocation of the current payment only. */
    public function reverse(User $user, string $eventKey, string $paymentKey, string $reason): void
    {
        if (CommercialSettings::creditsStarted()) {
            throw new InvalidArgumentException('Legacy plans are retired. Use credit packages or credit grants.');
        }
        if (! in_array($reason, ['refunded', 'revoked'], true)) {
            throw new InvalidArgumentException('Unknown payment reversal.');
        }
        $this->accounts->locked($user, function (object $account) use ($user, $eventKey, $paymentKey, $reason): void {
            if (! $this->recordOnce($user, $eventKey, ['payment' => $paymentKey, 'reason' => $reason])) {
                return;
            }
            if ($account->type !== 'paid' || $account->last_payment_reference !== $paymentKey) {
                throw new InvalidArgumentException('The reversal does not match the current payment.');
            }
            $this->endPeriod($user, $account, $reason);
        });
    }

    private function endPeriod(User $user, object $account, string $reason): void
    {
        $expired = $reason === 'expired';
        $end = $expired ? $this->accounts->deadline($account) : CarbonImmutable::now('UTC');
        $free = $this->accounts->plan('free');
        $values = ['type' => 'free', 'status' => 'active', 'plan_version_id' => $free->id,
            'starts_at' => $end->toDateTimeString(), 'ends_at' => null, 'interval' => null, 'scheduled_change' => null, 'recovery' => null];
        if (! $expired) {
            $values['last_payment_at'] = $end->toDateTimeString();
        }
        $access = $this->accounts->access($user, (object) [...(array) $account, ...$values]);
        $active = $this->slots->active($user);
        $fallback = $this->slots->fallback($user, $account->fallback_market_id);
        if (! $access['unrestricted']) {
            $keep = $access['grant_id'] ? array_slice($active, 0, $access['slots']) : array_filter([$fallback]);
            $this->slots->retain($user, $keep);
            $values['fallback_market_id'] = in_array($fallback, $keep, true) ? $fallback : null;
        }

        $snapshot = ['version_id' => $account->plan_version_id, 'interval' => $account->interval,
            'markets' => $active, 'fallback' => $fallback, 'change' => json_decode($account->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR)];
        $days = (int) $this->settings->current()->recovery_days;
        if ($expired && $account->status !== 'cancelling' && $days > 0) {
            $values['recovery'] = json_encode([...$snapshot, 'until' => $end->addDays($days)->toDateTimeString()], JSON_THROW_ON_ERROR);
        }
        $this->save($user, $values);
        $this->accounts->event($user, 'subscription.'.$reason, [...$snapshot, 'ended_at' => $end->toDateTimeString()]);
        $user->notify(new CommercialNotice('Paid subscription ended', 'Your paid subscription has ended. Review your available markets and current access on the Server.'));
    }

    private function requireTerms(object $next, ?object $current): void
    {
        if ($next->slug === 'free' || $next->status === 'archived') {
            throw new InvalidArgumentException('This version does not accept paid subscriptions.');
        }
        if ($current && $current->id === $next->id) {
            $superseded = DB::table('commercial_plan_versions')->where('plan_id', $current->plan_id)
                ->where('version', '>', $current->version)->where('grandfather_existing', false)->exists();
            if (! $superseded) {
                return;
            }
        }
        if (! $next->purchasable || $next->status !== 'active' || (int) $next->current_version !== (int) $next->version) {
            throw new InvalidArgumentException('The selected plan version is unavailable for purchase.');
        }
    }

    private function requireCurrent(object $account): void
    {
        if ($account->type !== 'paid' || now()->gte($account->ends_at)) {
            throw new InvalidArgumentException('A current paid subscription is required.');
        }
    }

    private function requireInterval(string $interval): void
    {
        if (! in_array($interval, ['monthly', 'annual'], true)) {
            throw new InvalidArgumentException('Only monthly and annual recurring subscriptions are supported.');
        }
    }

    /** @param array<string,mixed> $details */
    private function recordOnce(User $user, string $reference, array $details): bool
    {
        if (! preg_match('/^[A-Za-z0-9_.:\/-]{1,180}$/D', $reference)) {
            throw new InvalidArgumentException('A provider payment reference is required.');
        }
        $previous = DB::table('commercial_payments')->where('reference', $reference)->first();
        if ($previous) {
            if ($previous->user_id !== $user->user_id || $previous->reference !== $reference || json_decode($previous->details, true, flags: JSON_THROW_ON_ERROR) !== $details) {
                throw new InvalidArgumentException('The payment reference has already been used for a different event.');
            }

            return false;
        }
        DB::table('commercial_payments')->insert(['reference' => $reference, 'user_id' => $user->user_id,
            'created_at' => now(), 'details' => json_encode($details, JSON_THROW_ON_ERROR)]);

        return true;
    }

    /** @param array<string,mixed> $values */
    private function save(User $user, array $values): void
    {
        DB::table('commercial_accounts')->where('user_id', $user->user_id)->update([...$values, 'updated_at' => now()]);
    }
}
