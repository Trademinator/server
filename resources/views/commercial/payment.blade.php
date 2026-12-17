<x-layouts.auth :title="__('Credit purchase')">
    <div class="commerce owner-page commerce-checkout owner-panel">
        <h1>{{ __('Credit purchase') }}</h1>
        @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
        <p>{{ ucfirst($checkout->provider) }} · {{ $checkout->environment === 'sandbox' ? __('Test payment') : __('Real payment') }}</p>
        <p>{{ number_format($checkout->credits) }} {{ __('credits') }} · {{ $checkout->currency }} {{ \App\Domain\Commercial\CreditPackages::money($checkout->amount_minor) }}</p>
        @if ($purchase?->status === 'confirmed')
            <p>{{ __('Payment confirmed. Your credits are available.') }}</p>
            <p>{{ __('Payment reference') }}: {{ $receipt['reference'] }}</p>
            <p>{{ __('Paid') }}: {{ $receipt['currency'] }} {{ \App\Domain\Commercial\CreditPackages::money($receipt['amount_minor']) }}</p>
        @elseif ($checkout->kind === 'switch' && $checkout->status === 'completed')
            <p>{{ __('Payment provider updated. Your renewal date and credits are unchanged.') }}</p>
        @elseif ($checkout->status === 'review' || $attempt?->status === 'review')
            <p>{{ __('We need to review this payment. Do not pay again while it is under review.') }}</p>
        @elseif (in_array($checkout->status, ['expired', 'failed', 'cancelled'], true) || $purchase?->status === 'cancelled')
            <p>{{ __('This checkout has ended. No credits were issued.') }}</p>
        @elseif ($attempt?->status === 'failed' && $attempt->next_attempt_at)
            <p>{{ __('The payment failed. The next retry is scheduled for') }} <x-display-time :value="$attempt->next_attempt_at" />.</p>
        @else
            <p>{{ __('Awaiting payment confirmation. Returning from the provider does not by itself confirm payment.') }}</p>
            @if ($checkout->approval_url && $checkout->status === 'pending')<a href="{{ $checkout->approval_url }}">{{ __('Continue at payment provider') }}</a>@endif
            <x-form method="post" :action="route('payments.refresh', $checkout->id)"><button>{{ __('Check payment status') }}</button></x-form>
        @endif
        <p>{{ __('Credit balance') }}: {{ number_format($balance) }}</p>
        <p><a href="{{ route('billing.index') }}">{{ __('Billing documents') }}</a></p>
        <a href="{{ route('subscription.index') }}">{{ __('Manage subscription') }}</a>
    </div>
</x-layouts.auth>
