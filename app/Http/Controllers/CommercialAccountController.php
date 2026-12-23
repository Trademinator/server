<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditCoverage;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Commercial\OnboardingAllowance;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Domain\Commercial\PublicCatalog;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Domain\MarketData\MarketCatalog;
use App\Domain\MarketData\MarketCatalogException;
use App\Domain\MarketData\MarketSubscriptions;
use App\Models\Exchange;
use App\Models\Market;
use App\Notifications\CommercialNotice;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

final class CommercialAccountController extends Controller
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly MarketSlots $slots,
    ) {}

    public function index(Request $request, CommercialEntitlements $entitlements, CommercialSettings $settings, PublicCatalog $catalog, OnboardingAllowance $allowance, MarketReadiness $readiness, RecurringSubscriptions $recurring, BillingCurrencies $currencies, CreditPackages $packages): View
    {
        $user = $request->user();
        $configuration = $settings->current();
        $account = $this->accounts->current($user);
        $base = $this->accounts->version($account->plan_version_id);
        $access = $this->accounts->access($user, $account);
        $recurringSubscription = $recurring->current($user);
        $recurringPrice = $recurringSubscription ? $packages->version($recurringSubscription->price_id) : null;
        $recurringChange = json_decode($recurringSubscription?->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $plans = $catalog->plans($configuration, $recurringChange['currency'] ?? $recurringSubscription?->currency ?? 'USD', app()->getLocale());
        $currencyChoices = [];
        if ($recurringSubscription) {
            $package = $recurringChange ? $packages->version($recurringChange['price_id'])->package_slug : $recurringPrice->package_slug;
            foreach ($currencies->eligible($user) as $currency) {
                if ($currency === $recurringSubscription->currency) {
                    continue;
                }
                try {
                    $price = $packages->current($package);
                    $currencyChoices[] = ['currency' => $currency, 'price_id' => $price->id,
                        'amount_minor' => $packages->amount($price, $currency, 'recurring')];
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
        }

        $active = $user->subscriptions()->where('market_subscriptions.active', true)
            ->join('markets as m', 'm.market_id', '=', 'market_subscriptions.market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->orderBy('e.class')->orderBy('m.symbol')->orderBy('m.market_id')
            ->get(['m.market_id', 'e.class', 'm.symbol'])
            ->mapWithKeys(fn ($item): array => [$item->market_id => $item->class.' · '.$item->symbol])->all();
        $pending = $access['slug'] === 'credits' ? collect() : DB::table('commercial_reservations as r')->where('r.user_id', $user->user_id)
            ->join('markets as m', 'm.market_id', '=', 'r.target_market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->orderBy('r.created_at')->orderBy('r.id')
            ->get(['r.id', 'r.kind', 'r.current_market_id', 'r.target_market_id', 'r.deadline_at', 'r.ready_at', 'm.symbol', 'e.class']);
        // These labels are suggestions only. Every change checks current readiness inside the slot service.
        $ready = ! $active && $pending->isEmpty() ? [] : Cache::remember(
            'commercial:market-choices:v1', 30, fn (): array => $readiness->choices()
        );
        $available = array_diff_key($active, $pending->keyBy('current_market_id')->all());

        $upcoming = DB::table('commercial_grants')->where('user_id', $user->user_id)
            ->whereNull('revoked_at')->whereNull('finished_at')->where('starts_at', '>', now())
            ->orderBy('starts_at')->get(['type', 'starts_at', 'ends_at']);

        $pendingCreditPurchase = DB::table('commercial_credit_purchases')->where('user_id', $user->getKey())
            ->whereNotNull('subscription_id')->where('status', 'pending')->where('expires_at', '>=', now('UTC'))->orderByDesc('id')->first();

        $paymentAgreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())
            ->first(['provider', 'environment', 'status', 'subscription_id']);

        return view('commercial.account', [
            'coverage' => app(CreditCoverage::class)->forecast($user),
            'paymentAgreement' => $paymentAgreement,
            'paymentAuthorizationCurrent' => $paymentAgreement && $paymentAgreement->subscription_id === $recurringSubscription?->id
                && app(ProviderSettings::class)->mayCharge($paymentAgreement->provider, $paymentAgreement->environment, $recurringSubscription->currency),
            'pendingCreditPurchase' => $pendingCreditPurchase,
            'latestPaymentCheckout' => DB::table('commercial_payment_checkouts')->where('user_id', $user->getKey())
                ->where('subscription_id', $recurringSubscription?->id)->whereNotNull('purchase_id')->orderByDesc('id')->first(),
            'paymentChoices' => app(ProviderSettings::class)->choices($pendingCreditPurchase?->currency ?? $recurringSubscription?->currency ?? 'USD'),
            'packagePreviews' => $catalog->plans($configuration, 'USD', app()->getLocale()),
            'recurringSubscription' => $recurringSubscription, 'recurringPrice' => $recurringPrice,
            'recurringChange' => $recurringChange, 'currencyChoices' => $currencyChoices,
            'creditBalance' => app(CreditLedger::class)->balance($user),
            'commercialMarkets' => app(MarketHours::class)->renewalOrder($user),
            'upcoming' => $upcoming,
            'scheduledGrant' => $upcoming->contains('type', 'scheduled'),
            'recoverUntil' => json_decode($account->recovery ?? 'null', true, flags: JSON_THROW_ON_ERROR)['until'] ?? null,
            'account' => $account,
            'paidCurrent' => $account->type === 'paid' && $account->ends_at && now()->lt($account->ends_at),
            'base' => $base,
            'planName' => $plans[$access['slug']]['name'] ?? ucfirst($access['slug']),
            'plans' => array_filter($plans, fn (array $plan): bool => $plan['purchasable']),
            'access' => $access,
            'permissions' => $entitlements->permissions($user, $access),
            'allowance' => $allowance->summary($user, $account, $access),
            'mode' => $configuration->mode,
            'change' => json_decode($account->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR),
            'retention' => json_decode($account->retention ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'active' => $active,
            'occupied' => count($active) + $pending->whereNull('current_market_id')->count(),
            'pending' => $pending,
            'eligible' => array_intersect_key($active, $ready),
            'available' => $available,
            'unavailable' => array_diff_key($available, $ready),
            'alternatives' => array_diff_key($ready, $active, $pending->keyBy('target_market_id')->all()),
            'exchanges' => Exchange::query()->orderBy('class')->distinct()->pluck('class'),
            'notices' => $user->notifications()->where('type', CommercialNotice::class)->orderByDesc('id')->simplePaginate(10),
        ]);
    }

    public function fallback(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'market_id' => ['required', 'uuid'],
            'order' => ['sometimes', 'array', 'list', 'max:10000'],
            'order.*' => ['uuid', 'distinct'],
        ]);

        $response = $this->submit(fn () => $this->accounts->setFallback($request->user(), $data['market_id'], $data['order'] ?? null),
            __('Fallback saved at priority 1.'));

        return isset($data['order']) && ! session()->has('errors') ? $response->withFragment('renewals') : $response;
    }

    public function priority(Request $request, MarketHours $hours): RedirectResponse
    {
        if ($request->has('order')) {
            $data = $request->validate(['order' => ['required', 'array', 'list', 'max:10000'], 'order.*' => ['uuid', 'distinct']]);
            $hours->prioritize($request->user(), $data['order']);

            return to_route('subscription.index')->with('status', __('Credit priority saved.'))->withFragment('renewals');
        }

        $data = $request->validate(['ranks' => ['present', 'array', 'max:10000'], 'ranks.*' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $ranks = array_filter($data['ranks'], fn ($rank): bool => $rank !== null);
        if (count(array_unique($ranks)) !== count($ranks)) {
            return to_route('subscription.index')->withErrors(['ranks' => __('Use a different priority number for each market.')]);
        }
        asort($ranks, SORT_NUMERIC);
        $hours->prioritize($request->user(), array_keys($ranks));

        return to_route('subscription.index')->with('status', __('Credit priority saved.'));
    }

    public function retain(Request $request): RedirectResponse
    {
        $data = $request->validate(['keep' => ['required', 'array', 'list'], 'keep.*' => ['uuid', 'distinct']]);

        return $this->submit(fn () => $this->accounts->setRetention($request->user(), $data['keep']), __('Market selection saved.'));
    }

    public function replace(Request $request, MarketSubscriptions $subscriptions, MarketCatalog $catalog, MarketReadiness $readiness): RedirectResponse
    {
        abort_if(CommercialSettings::creditsStarted(), 404);
        $data = $request->validate([
            'current_market_id' => ['required', 'uuid'],
            'target_market_id' => ['nullable', 'uuid', 'prohibits:exchange,symbol'],
            'exchange' => ['required_without:target_market_id', 'string', 'max:32'],
            'symbol' => ['required_without:target_market_id', 'string', 'max:32'],
        ]);
        $user = $request->user();
        $user->subscriptions()->where('market_id', $data['current_market_id'])->where('active', true)->firstOrFail();

        if (isset($data['target_market_id'])) {
            if (! $readiness->ready($data['target_market_id'])) {
                return to_route('subscription.index')->withErrors(['target_market_id' => __('Choose a market that is ready now.')]);
            }
            $target = Market::query()->with('exchange')->findOrFail($data['target_market_id']);
            $exchange = $target->exchange;
            $symbol = $target->symbol;
        } else {
            $matches = Exchange::query()->where('class', $data['exchange'])->limit(2)->get();
            if ($matches->count() !== 1) {
                return to_route('subscription.index')->withErrors(['exchange' => __('Choose one configured exchange.')]);
            }
            $exchange = $matches->first();
            $symbol = strtoupper($data['symbol']);
        }

        try {
            $tickSize = $catalog->tickSizeFor($exchange, $symbol);
            if ($tickSize === null) {
                throw new InvalidArgumentException(__('Choose a listed spot pair with a fixed price tick size.'));
            }
            $item = $subscriptions->subscribe($user, $exchange, $symbol, $tickSize, true, $data['current_market_id']);
        } catch (InvalidArgumentException $exception) {
            return to_route('subscription.index')->withErrors(['replacement' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            $failure = MarketCatalogException::reportFailure($exception, $exchange->class);

            return to_route('subscription.index')->withErrors(['replacement' => $failure['message'].' Reference: '.$failure['reference']]);
        }

        return to_route('subscription.index')->with('status', $item->active
            ? __('Market replaced.') : __('Replacement requested. Your current market remains active until you confirm the switch.'));
    }

    public function temporary(Request $request): RedirectResponse
    {
        abort_if(CommercialSettings::creditsStarted(), 404);
        $data = $request->validate([
            'ready_market_id' => ['required', 'uuid'],
            'reservation_id' => ['required_without:unavailable_market_id', 'uuid', 'prohibits:unavailable_market_id'],
            'unavailable_market_id' => ['required_without:reservation_id', 'uuid'],
        ]);

        return $this->submit(fn () => isset($data['reservation_id'])
            ? $this->slots->fill($request->user(), $this->reservationId($request), $data['ready_market_id'])
            : $this->slots->temporary($request->user(), $data['unavailable_market_id'], $data['ready_market_id']),
            __('Temporary market activated.'));
    }

    public function confirm(Request $request): RedirectResponse
    {
        abort_if(CommercialSettings::creditsStarted(), 404);
        $id = $this->reservationId($request);

        return $this->submit(fn () => $this->slots->confirm($request->user(), $id), __('Market replacement confirmed.'));
    }

    public function dismiss(Request $request): RedirectResponse
    {
        $id = $this->reservationId($request);

        return $this->submit(fn () => $this->slots->dismiss($request->user(), $id), __('Reservation cancelled.'));
    }

    public function schedule(Request $request, RecurringSubscriptions $lifecycle): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string', 'max:32'],
            'interval' => ['sometimes', 'in:monthly'], 'keep' => ['prohibited']]);

        return $this->submit(fn () => $lifecycle->schedule($request->user(), $data['plan']),
            __('Package change scheduled for the next monthly renewal.'));
    }

    public function cancel(Request $request, RecurringSubscriptions $lifecycle): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']]);

        return $this->submit(fn () => $lifecycle->cancel($request->user()), __('Recurring billing cancelled. Your existing credits and paid market hours remain available.'));
    }

    public function pause(Request $request, RecurringSubscriptions $lifecycle): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']]);

        return $this->submit(fn () => $lifecycle->pause($request->user()), __('Recurring billing paused. Your existing credits remain available.'));
    }

    public function resume(Request $request, RecurringSubscriptions $lifecycle): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']]);

        return $this->submit(fn () => $lifecycle->resume($request->user()), __('Resume purchase prepared. Payment confirmation is required before renewal resumes.'));
    }

    public function currency(Request $request, RecurringSubscriptions $lifecycle): RedirectResponse
    {
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'],
            'price_id' => ['required', 'uuid'], 'amount_minor' => ['required', 'integer', 'min:1'], 'confirm' => ['accepted']]);

        return $this->submit(fn () => $lifecycle->changeCurrency($request->user(), $data['currency'], $data['price_id'], (int) $data['amount_minor']),
            __('Currency change scheduled for the next renewal. Your anniversary and credits are unchanged.'));
    }

    public function read(Request $request): RedirectResponse
    {
        $data = $request->validate(['notification_id' => ['required', 'uuid']]);
        $request->user()->notifications()->where('type', CommercialNotice::class)
            ->findOrFail($data['notification_id'])->markAsRead();

        return to_route('subscription.index');
    }

    private function reservationId(Request $request): string
    {
        $data = $request->validate(['reservation_id' => ['required', 'uuid']]);
        abort_unless(DB::table('commercial_reservations')->where('user_id', $request->user()->user_id)
            ->where('id', $data['reservation_id'])->exists(), 404);

        return $data['reservation_id'];
    }

    private function submit(Closure $operation, string $message): RedirectResponse
    {
        try {
            $operation();
        } catch (InvalidArgumentException $exception) {
            return to_route('subscription.index')->withErrors(['subscription' => $exception->getMessage()]);
        }

        return to_route('subscription.index')->with('status', $message);
    }
}
