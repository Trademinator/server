<?php

namespace App\Domain\Commercial;

use App\Domain\MarketData\MarketSubscriptionEntitlement;
use App\Models\Exchange;
use App\Models\MarketSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class CommercialEntitlements implements MarketSubscriptionEntitlement
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly MarketSlots $slots,
        private readonly OnboardingAllowance $allowance,
        private readonly MarketReadiness $readiness,
    ) {}

    /** Reads must not initialize accounts, reconcile terms or consume allowances.
     *
     * @return array{object,array<string,mixed>}
     */
    private function effective(User $user): array
    {
        $account = DB::table('commercial_accounts')->where('user_id', $user->getKey())->first()
            ?? (object) [
                'type' => 'free', 'status' => 'active', 'plan_version_id' => $this->accounts->plan('free')->id,
                'allowance_anchor' => $user->created_at ?? now('UTC'), 'fallback_market_id' => null,
            ];

        if ($account->type === 'paid' && CarbonImmutable::parse($account->starts_at, 'UTC')->isFuture()) {
            throw new InvalidArgumentException('The commercial period has not started.');
        }

        return [$account, $this->accounts->access($user, $account)];
    }

    /** @return array<string,mixed> */
    public function snapshot(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            [$account, $access] = $this->effective($user);
            $used = $this->slots->used($user);
            $usage = $this->allowance->summary($user, $account, $access);
            $end = $access['deadline'];
            $status = $access['expired'] ? 'expired' : $account->status;
            if ($access['grant_id'] && ! $access['unrestricted']) {
                $end = $access['grant_end'] ? CarbonImmutable::parse($access['grant_end'], 'UTC') : null;
                $status = 'active';
            }

            return [
                'checked_at' => now('UTC')->toIso8601ZuluString(),
                'mode' => $access['mode'], 'unrestricted' => $access['unrestricted'],
                'plan' => $access['slug'], 'status' => $status, 'expires_at' => $end?->toIso8601ZuluString(),
                'market_slots' => [
                    'maximum' => $access['slots'], 'used' => $used,
                    'available' => $access['slots'] === null ? null : max(0, $access['slots'] - $used),
                ],
                'onboarding' => [
                    'maximum' => $access['onboarding'], 'used' => $usage['used'], 'remaining' => $usage['remaining'],
                    'adjustment' => $usage['adjustment'],
                    'resets_at' => CarbonImmutable::parse($usage['reset_at'], 'UTC')->toIso8601ZuluString(),
                ],
                'permissions' => $this->permissions($user, $access),
            ];
        });
    }

    /** @return array{paper_trading:bool,live_trading:bool,human_training:bool} */
    public function permissions(User $user, array $access): array
    {
        $enabled = $user->suspended_at === null && $user->hasVerifiedEmail();

        return [
            'paper_trading' => $enabled && $access['paper'],
            'live_trading' => $enabled && $access['live'] && DocumentAcceptance::current($user, DocumentAcceptance::LIVE),
            'human_training' => $user->can('train-intelligence'),
        ];
    }

    /** Preflight for additions only. MarketSlots rechecks capacity and readiness under the account lock. */
    public function canSubscribe(User $user, Exchange $exchange, string $symbol): bool
    {
        if ($user->suspended_at !== null || ! $user->hasVerifiedEmail()) {
            return false;
        }
        [, $access] = $this->effective($user);
        if ($access['unrestricted']) {
            return true;
        }
        $market = DB::table('markets')->where('exchange_id', $exchange->getKey())->where('symbol', $symbol)->value('market_id');
        if ($market && $user->subscriptions()->where('market_id', $market)->where('active', true)->exists()) {
            return true;
        }
        if ($access['slots'] !== null && $this->slots->used($user) >= $access['slots']) {
            return false;
        }

        return $access['slug'] !== 'free' || $access['grant_id'] || ($market && $this->readiness->ready($market));
    }

    /**
     * A null result leaves active subscriptions unrestricted. Apply reductions
     * immediately, even when the minute reconciliation job has not run yet.
     *
     * @return list<string>|null
     */
    public function marketIds(User $user, bool $paper = false): ?array
    {
        if ($user->suspended_at !== null || ! $user->hasVerifiedEmail()) {
            return [];
        }
        $rules = Emergency::rules($user->getKey());
        if (Emergency::blocked($rules, null, null, request()->header('X-Trademinator-Instance'))) {
            return [];
        }
        try {
            $instance = request()->header('X-Trademinator-Instance');
            if ($instance !== null) {
                abort_unless(Str::isUuid($instance), 422, 'A valid Client instance UUID is required.');
                $snapshot = app(MarketHours::class)->snapshot($user, $instance);
                $subscriptions = array_column(array_filter($snapshot['markets'], fn (array $market): bool => $market['permissions'][$paper ? 'paper_trading' : 'intelligence']), 'subscription_id');

                return $user->subscriptions()->whereIn('market_subscription_id', $subscriptions)->pluck('market_id')->all();
            }
            [$account, $access] = $this->effective($user);
            // Only an instance-bound snapshot can authorize intelligence after cutover.
            if ($access['slug'] === 'credits') {
                return [];
            }
            if ($paper && ! $access['paper']) {
                return [];
            }
            if ($access['unrestricted']) {
                return null;
            }
            $active = $this->slots->active($user);
            if ($access['slots'] === null || (count($active) <= $access['slots'] && ! $access['expired'])) {
                return $active;
            }
            $original = DB::table('commercial_grants')->where('user_id', $user->getKey())
                ->whereNull('finished_at')->whereNull('revoked_at')->where('ends_at', '<=', now())
                ->orderByDesc('ends_at')->value('original_markets');

            return $this->slots->retainedMarkets($user, $account, $access, $original);
        } catch (PDOException|RecordNotFoundException|InvalidArgumentException|JsonException $error) {
            throw new ServiceUnavailableHttpException(30, 'Commercial access is temporarily unavailable.', $error);
        }
    }

    public function assertPaper(User $user, MarketSubscription $subscription, ?string $modelExchange = null): void
    {
        $ids = $this->marketIds($user, paper: true);
        if ($ids === null) {
            return;
        }
        abort_unless($subscription->active && in_array($subscription->market_id, $ids, true), 403,
            'Paper trading is unavailable for this subscription.');
        if ($modelExchange !== null) {
            abort_unless(DB::table('markets as m')->join('exchanges as e', 'm.exchange_id', '=', 'e.exchange_id')
                ->whereIn('m.market_id', $ids)->where('m.symbol', $subscription->market->symbol)
                ->where('e.class', $modelExchange)->exists(), 403, 'This model market requires an active subscription.');
        }
    }
}
