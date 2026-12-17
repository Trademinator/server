<section class="guide-panel commerce-renewals">
    <h2>{{ __('Recurring credit purchases') }}</h2>
    <p>{{ __('Pausing or cancelling recurring billing leaves your credits and purchased market hours available. Credits never expire. Replenishing credits does not authorize live trading.') }}</p>
    @if ($pendingCreditPurchase)
        <p>{{ __('Purchase awaiting payment confirmation') }}: {{ number_format($pendingCreditPurchase->credits) }} {{ __('credits') }} · {{ $pendingCreditPurchase->currency }} {{ \App\Domain\Commercial\CreditPackages::money($pendingCreditPurchase->amount_minor) }}.</p>
        <p>{{ __('Price valid through') }} <x-display-time :value="$pendingCreditPurchase->expires_at" /></p>
    @endif
    @if ($recurringSubscription)
        <p>{{ ucfirst($recurringPrice->package_slug) }} · {{ ucfirst($recurringSubscription->status) }} · {{ $recurringSubscription->currency }} {{ \App\Domain\Commercial\CreditPackages::money($recurringSubscription->amount_minor) }} {{ __('per monthly purchase') }}</p>
        @if ($paymentAgreement)
            <p>{{ __('Payment provider') }}: {{ ucfirst($paymentAgreement->provider) }} · {{ $paymentAgreement->environment === 'sandbox' ? __('Test payments') : __('Real payments') }}</p>
            @if ($recurringSubscription->status === 'active' && ! $paymentAuthorizationCurrent)
                <p>{{ __('Recurring payments require a new authorization for the current payment provider mode. Your existing credits remain available.') }}</p>
            @endif
        @endif
        @if ($recurringSubscription->next_renewal_at)
            <p>{{ __('Next renewal') }}: <x-display-time :value="$recurringSubscription->next_renewal_at" /></p>
        @endif
        @if ($recurringChange)
            <p>{{ __('A package or currency change is scheduled for the next purchase.') }}</p>
        @endif
        @if ($recurringSubscription->status === 'active')
            <x-form method="post" :action="route('subscription.schedule')">
                <label>{{ __('Package at next renewal') }}
                    <select name="plan" required>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan['slug'] }}">{{ $plan['name'] }} · {{ number_format($plan['credits']) }} {{ __('credits') }} · {{ $plan['pricing']['currency'] }} {{ $plan['pricing']['recurring'] }}</option>
                        @endforeach
                    </select>
                </label>
                <p>{{ __('Upgrades and downgrades take effect at renewal, without proration. Changing packages gives up your previous price.') }}</p>
                <button class="guide-button">{{ __('Schedule package change') }}</button>
            </x-form>
            @foreach ($currencyChoices as $choice)
                <x-form method="post" :action="route('subscription.currency')">
                    <input type="hidden" name="currency" value="{{ $choice['currency'] }}">
                    <input type="hidden" name="price_id" value="{{ $choice['price_id'] }}">
                    <input type="hidden" name="amount_minor" value="{{ $choice['amount_minor'] }}">
                    <label class="guide-check"><input type="checkbox" name="confirm" value="1" required>{{ __('I confirm the new monthly price') }}: {{ $choice['currency'] }} {{ \App\Domain\Commercial\CreditPackages::money($choice['amount_minor']) }}. {{ __('My old price is lost; my anniversary and credits stay unchanged.') }}</label>
                    <button class="guide-button">{{ __('Change billing currency at renewal') }}</button>
                </x-form>
            @endforeach
            <x-form method="post" :action="route('subscription.pause')">
                <label class="guide-check"><input type="checkbox" name="confirm" value="1" required>{{ __('Pause recurring billing now. Active markets continue consuming existing credits.') }}</label>
                <button class="guide-button">{{ __('Pause recurring billing') }}</button>
            </x-form>
        @elseif ($recurringSubscription->status === 'paused')
            @if ($recurringSubscription->price_retained_until)
                <p>{{ __('Previous price retained through') }} <x-display-time :value="$recurringSubscription->price_retained_until" /></p>
            @endif
            <p>{{ __('Resuming requires an immediate new purchase and starts a new monthly anniversary. No missed paused months are charged.') }}</p>
            <x-form method="post" :action="route('subscription.resume')">
                <label class="guide-check"><input type="checkbox" name="confirm" value="1" required>{{ __('Prepare a new recurring purchase for review.') }}</label>
                <button class="guide-button">{{ __('Prepare resumption') }}</button>
            </x-form>
        @endif
        @if (in_array($recurringSubscription->status, ['active', 'paused', 'pending'], true))
            <x-form method="post" :action="route('subscription.cancel')">
                <label class="guide-check"><input type="checkbox" name="confirm" value="1" required>{{ __('Cancel future recurring purchases and give up my previous price. Keep my existing credits.') }}</label>
                <button class="guide-delete">{{ __('Cancel recurring billing') }}</button>
            </x-form>
        @endif
    @else
        <p>{{ __('You have no recurring credit subscription.') }}</p>
    @endif
    @if ($packagePreviews)
        <h3>{{ __('Credit packages') }}</h3>
        <ul>@foreach ($packagePreviews as $preview)
            <li><a href="{{ route('commercial.subscribe', $preview['slug']) }}">{{ $preview['name'] }} · {{ number_format($preview['credits']) }} {{ __('credits') }}</a></li>
        @endforeach</ul>
    @endif
    @if ($pendingCreditPurchase && $latestPaymentCheckout?->purchase_id === $pendingCreditPurchase->id)
        <a href="{{ route('payments.show', $latestPaymentCheckout->id) }}">{{ __('View pending payment') }}</a>
    @elseif ($pendingCreditPurchase)
        @foreach ($paymentChoices as $paymentProvider)
            @if ($paymentProvider['recurring'])
                @include('commercial.payment-form', ['paymentPackage' => $recurringPrice->package_slug,
                    'paymentPriceId' => $pendingCreditPurchase->price_id, 'paymentAmount' => (int) $pendingCreditPurchase->amount_minor,
                    'paymentCurrency' => $pendingCreditPurchase->currency, 'paymentKind' => $pendingCreditPurchase->kind])
            @endif
        @endforeach
    @elseif ($recurringSubscription?->status === 'active' && ! $recurringChange)
        <h3>{{ __('Change payment provider') }}</h3>
        @foreach ($paymentChoices as $paymentProvider)
            @if ($paymentProvider['recurring'])
                @include('commercial.payment-form', ['paymentPackage' => $recurringPrice->package_slug,
                    'paymentPriceId' => $recurringSubscription->price_id, 'paymentAmount' => (int) $recurringSubscription->amount_minor,
                    'paymentCurrency' => $recurringSubscription->currency, 'paymentKind' => 'switch'])
            @endif
        @endforeach
    @endif
</section>
