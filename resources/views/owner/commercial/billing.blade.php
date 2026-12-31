<x-owner.layout :title="__('Billing administration')">
    <div class="commerce commerce-billing">
        <div class="commerce-pair">
            <section class="owner-panel">
                <h2>{{ __('Issuer and tax readiness') }}</h2>
                <x-form method="put" :action="route('owner.commercial.billing.settings')">
                    <input type="hidden" name="revision" value="{{ $settings->revision }}">
                    @foreach(['name' => 'Issuer name', 'address' => 'Issuer address', 'tax_registration' => 'Tax registrations'] as $field => $label)
                        <p><label>{{ __($label) }} <input name="{{ $field }}" value="{{ $issuer[$field] ?? '' }}" @required($field !== 'tax_registration')></label></p>
                    @endforeach
                    <input type="hidden" name="live_ready" value="0">
                    <p><label><input type="checkbox" name="live_ready" value="1" @checked($settings->live_ready)> {{ __('I have verified the issuer identity, tax registrations and applicable tax rules for live sales.') }}</label></p>
                    <button>{{ __('Save billing settings') }}</button>
                </x-form>
            </section>
            <section class="owner-panel">
                <h2>{{ __('Schedule a tax rule') }}</h2>
                <p>{{ __('Rules are effective-dated. A later rule with the same name and jurisdiction replaces the earlier rate. Use a zero rate to end that tax. Prices exclude tax; taxes never change the number of credits.') }}</p>
                <x-form method="post" :action="route('owner.commercial.billing.tax-rule')">
                    <label>{{ __('Tax name') }} <input name="name" required></label>
                    <label>{{ __('Country code') }} <input name="country" maxlength="2" required></label>
                    <label>{{ __('Province/state code (optional)') }} <input name="province"></label>
                    <label>{{ __('Rate in parts per million (5% = 50000)') }} <input type="number" name="rate_ppm" min="0" max="1000000" required></label>
                    <label>{{ __('Effective at (UTC)') }} <input type="datetime-local" name="effective_at" required></label>
                    <label>{{ __('Ends at (UTC, optional)') }} <input type="datetime-local" name="ends_at"></label>
                    <button>{{ __('Add tax rule') }}</button>
                </x-form>
                <ul>@foreach($rules as $rule)<li>{{ $rule->name }} · {{ $rule->country }} {{ $rule->province }} · {{ $rule->rate_ppm / 10000 }}% · {{ $rule->effective_at }} UTC</li>@endforeach</ul>
            </section>
        </div>
        <section class="owner-panel">
            <h2>{{ __('Approve an exemption') }}</h2>
            <x-form method="post" :action="route('owner.commercial.billing.exemption')">
                <label>{{ __('User UUID') }} <input name="user_id" required></label>
                <label>{{ __('Valid until (UTC)') }} <input type="datetime-local" name="until" required></label>
                <label>{{ __('Verification evidence / reason') }} <input name="reason" required maxlength="1000"></label>
                <button>{{ __('Record verified exemption') }}</button>
            </x-form>
        </section>
        <section class="owner-panel">
            <h2>{{ __('Documents') }}</h2>
            <form method="get"><label>{{ __('Environment') }} <select name="environment"><option value="live" @selected($environment === 'live')>{{ __('Live sales') }}</option><option value="sandbox" @selected($environment === 'sandbox')>{{ __('Sandbox (excluded from sales)') }}</option></select></label>
                <label>{{ __('Currency') }} <input name="currency" maxlength="3" value="{{ request('currency') }}"></label><button>{{ __('Filter') }}</button></form>
            <div class="owner-scroll" tabindex="0"><table class="owner-table"><thead><tr><th>{{ __('Document') }}</th><th>{{ __('Purchase') }}</th><th>{{ __('Subtotal / tax / total') }}</th><th>{{ __('Correction') }}</th></tr></thead><tbody>
            @foreach($documents as $document)
                <tr><td><a href="{{ route('owner.commercial.billing.download', $document->id) }}">{{ $document->number }}.pdf</a></td><td>{{ $document->purchase_id }}</td>
                    <td>{{ $document->currency }} {{ \App\Domain\Commercial\CreditPackages::money($document->subtotal_minor) }} / {{ \App\Domain\Commercial\CreditPackages::money($document->tax_minor) }} / {{ \App\Domain\Commercial\CreditPackages::money($document->total_minor) }}</td>
                    <td>@if($document->kind === 'invoice')<x-form method="post" :action="route('owner.commercial.billing.correct', $document->id)"><input name="reason" placeholder="{{ __('Correction reason') }}" required><label><input type="checkbox" name="confirm" value="1" required>{{ __('Replace with the current billing address') }}</label><button>{{ __('Credit and replace') }}</button></x-form>@endif</td></tr>
            @endforeach
            </tbody></table></div>{{ $documents->links() }}
        </section>
        <div class="commerce-pair">
            <section class="owner-panel">
                <h2>{{ __('Payment reconciliation') }}</h2>
                <x-form method="post" :action="route('owner.commercial.billing.reconcile')"><label>{{ __('Purchase UUID') }} <input name="purchase_id" required></label><button>{{ __('Read provider and reconcile') }}</button></x-form>
            </section>
            <section class="owner-panel">
                <h2>{{ __('Confirmed payment fraud') }}</h2>
                <x-form method="post" :action="route('owner.commercial.billing.refund')">
                    <input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid7() }}">
                    <label>{{ __('Purchase UUID') }} <input name="purchase_id" required></label>
                    <input type="hidden" name="reason" value="confirmed_fraud">
                    <label><input type="checkbox" name="fraud_confirmed" value="1" required>{{ __('I have verified payment fraud for this purchase and documented the evidence below.') }}</label>
                    <label>{{ __('Evidence or case reference (omit payment credentials)') }} <input name="details" required maxlength="1000"></label>
                    <label><input type="checkbox" name="confirm" value="1" required>{{ __('Refund the remaining refundable payment through its original provider') }}</label>
                    <button>{{ __('Request refund') }}</button>
                </x-form>
            </section>
            <section class="owner-panel">
                <h2>{{ __('Refund status') }}</h2>
                <ul>@foreach($refunds as $refund)<li>{{ $refund->purchase_id }} · {{ $refund->reason }} · {{ $refund->status }} · {{ $refund->remote_id }}</li>@endforeach</ul>
            </section>
            <section class="owner-panel">
                <h2>{{ __('Disputes') }}</h2>
                <ul>@foreach($disputes as $dispute)<li>{{ $dispute->provider }} · {{ $dispute->reference }} · {{ $dispute->status }} · {{ $dispute->user_id }}</li>@endforeach</ul>
            </section>
        </div>
        <section class="owner-panel">
            <h2>{{ __('Unresolved financial reviews') }}</h2>
            @foreach($reviews as $review)
                <section><p>{{ $review->purchase_id }} · {{ $review->reason }}</p><pre>{{ $review->evidence }}</pre>
                    <x-form method="post" :action="route('owner.commercial.billing.resolve', $review->id)"><label>{{ __('Resolution evidence (acknowledgment only)') }} <input name="resolution" required maxlength="1000"></label><button>{{ __('Record review') }}</button></x-form>
                </section>
            @endforeach
        </section>
    </div>
</x-owner.layout>
