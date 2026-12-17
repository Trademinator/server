<x-owner.layout title="Payment providers">
    <div class="commerce">
        <a href="{{ route('owner.commercial.index') }}">Commercial settings</a>
        <p>Stripe and PayPal modes are independent. Changing to live requires customers to authorize live recurring payments. Existing test authorizations cannot charge real money.</p>
        <p>Renewals and retries run on the commercial queue. Run its worker with a timeout of at least 120 seconds. PayPal recurring purchases require an account approved for saved wallets and reference transactions (Vault).</p>
        <p>Taxes and invoices are configured in COM6. Keep live checkout disabled until those launch requirements are ready.</p>
        @if ($reviews->isNotEmpty())
            <section class="owner-panel"><h2>Payments requiring review</h2>
                <div class="owner-scroll" tabindex="0"><table class="owner-table"><thead><tr><th>Provider</th><th>Purchase</th><th>Provider reference</th><th>Reason</th></tr></thead><tbody>
                    @foreach ($reviews as $review)
                        <tr><td>{{ $review->provider }} / {{ $review->environment }}</td><td>{{ $review->purchase_id ?? $review->id }}</td><td>{{ $review->remote_id ?? 'Unknown' }}</td><td>{{ $review->review_reason }}</td></tr>
                    @endforeach
                </tbody></table></div>
            </section>
        @endif
        <div class="commerce-pair">
            @foreach (['stripe', 'paypal'] as $provider)
                @foreach (['sandbox', 'live'] as $environment)
                    @php($saved = $providers[$provider.':'.$environment] ?? null)
                    <section class="owner-panel">
                        <h2>{{ ucfirst($provider) }} · {{ $environment }}</h2>
                        <p>Webhook events: {{ $provider === 'stripe' ? 'checkout.session.completed, payment_intent.succeeded, payment_intent.payment_failed' : 'CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DENIED' }}</p>
                        <p>Webhook URL: <code>{{ route('payments.webhook', [$provider, $environment]) }}</code></p>
                        <x-form class="commerce-fields" method="put" :action="route('owner.commercial.providers.update', [$provider, $environment])">
                            <input type="hidden" name="revision" value="{{ $revision }}">
                            <label>Enable purchases<select name="enabled"><option value="0" @selected(! $saved?->enabled)>No</option><option value="1" @selected($saved?->enabled)>Yes</option></select></label>
                            <label>Enable recurring purchases<select name="recurring_enabled"><option value="0" @selected(! $saved?->recurring_enabled)>No</option><option value="1" @selected($saved?->recurring_enabled)>Yes</option></select></label>
                            @foreach ($currencies as $currency)
                                <label><input type="checkbox" name="currencies[]" value="{{ $currency }}" @checked(in_array($currency, json_decode($saved?->currencies ?? '["USD"]', true), true))>{{ $currency }}</label>
                            @endforeach
                            @foreach ($provider === 'stripe' ? ['secret_key', 'webhook_secret'] : ['client_id', 'client_secret', 'webhook_id', 'merchant_id'] as $field)
                                <label>{{ ucfirst(str_replace('_', ' ', $field)) }}<input type="password" name="{{ $field }}" autocomplete="new-password" value="" placeholder="{{ $saved ? 'Leave blank to keep saved value' : 'Required' }}"></label>
                            @endforeach
                            <button class="owner-button">Save {{ ucfirst($provider) }} {{ $environment }}</button>
                        </x-form>
                    </section>
                @endforeach
            @endforeach
        </div>
    </div>
</x-owner.layout>
