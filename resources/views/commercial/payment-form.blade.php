<x-form method="post" :action="route('payments.store')">
    <input type="hidden" name="tax_quote_hash" value="{{ $taxQuote['hash'] }}">
    <input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid7() }}">
    <input type="hidden" name="package" value="{{ $paymentPackage }}">
    <input type="hidden" name="price_id" value="{{ $paymentPriceId }}">
    <input type="hidden" name="amount_minor" value="{{ $paymentAmount }}">
    <input type="hidden" name="currency" value="{{ $paymentCurrency }}">
    <input type="hidden" name="kind" value="{{ $paymentKind }}">
    <input type="hidden" name="provider" value="{{ $paymentProvider['provider'] }}">
    <input type="hidden" name="environment" value="{{ $paymentProvider['environment'] }}">
    <p>{{ ucfirst($paymentProvider['provider']) }} · {{ $paymentProvider['environment'] === 'sandbox' ? __('Test payment') : __('Real payment') }}</p>
    <p>{{ __('Subtotal') }}: {{ $paymentCurrency }} {{ \App\Domain\Commercial\CreditPackages::money($paymentAmount) }} · {{ __('Tax') }}: {{ \App\Domain\Commercial\CreditPackages::money($taxQuote['tax_minor']) }} · {{ __('Total') }}: {{ \App\Domain\Commercial\CreditPackages::money($taxQuote['total_minor']) }}</p>
    <p><a href="{{ route('billing.index') }}">{{ __('Review billing address and invoices') }}</a></p>
    @include('commercial.accept', ['documents' => $paymentKind === 'one_time' ? ['terms', 'privacy', 'purchase'] : ['terms', 'privacy', 'purchase', 'recurring']])
    <label class="guide-check"><input type="checkbox" name="confirm" value="1" required>
        @if ($paymentKind === 'one_time')
            {{ __('I confirm this one-time purchase for') }} {{ $paymentCurrency }} {{ \App\Domain\Commercial\CreditPackages::money($taxQuote['total_minor']) }}.
        @elseif ($paymentKind === 'switch')
            {{ __('I authorize this provider to make my monthly purchases for') }} {{ $paymentCurrency }} {{ \App\Domain\Commercial\CreditPackages::money($taxQuote['total_minor']) }}. {{ __('No charge now. My existing renewal date and credits stay unchanged.') }}
        @else
            {{ __('I authorize a purchase now and monthly purchases for') }} {{ $paymentCurrency }} {{ \App\Domain\Commercial\CreditPackages::money($taxQuote['total_minor']) }}. {{ __('I can pause or cancel future purchases at any time.') }}
        @endif
        @if ($paymentKind !== 'one_time')
            {{ __('Future purchases use the applicable tax rules and your current billing address.') }}
            {{ __('Failed renewals are retried after 1, 3 and 7 days. My payment method will be saved for these purchases.') }}
        @endif
    </label>
    <button class="guide-button">{{ $paymentKind === 'switch' ? __('Authorize payment provider') : __('Continue to payment') }}</button>
</x-form>
