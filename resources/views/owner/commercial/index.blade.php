<x-owner.layout title="Commercial settings">
    <div class="commerce">
        <nav class="owner-nav" aria-label="Commercial">
            <a href="{{ route('owner.commercial.diagnostics') }}">Commercial diagnostics</a>
            <a href="{{ route('owner.commercial.emergency') }}">Emergency controls and API quotas</a>
            <a href="{{ route('owner.commercial.credits') }}">Reports, campaigns and credit grants</a>
            <a href="{{ route('owner.commercial.billing.index') }}">{{ __('Billing, taxes and reconciliation') }}</a>
            <a href="#packages">Credit packages</a>
            <a href="#plans">Legacy access plans</a>
            <a href="#settings">Settings</a>
            <a href="{{ route('owner.commercial.providers.index') }}">Payment providers</a>
            @if (Route::has('owner.commercial.grants.index'))
                <a href="{{ route('owner.commercial.grants.index') }}">Complimentary access and allowances</a>
            @endif
            <a href="#history">Change history</a>
            @if ($settings->public_api_enabled)
                <a href="{{ url('/api/v1/plans') }}">Public catalogue JSON ↗</a>
            @endif
        </nav>
        <div class="owner-grid">
            <div class="owner-stat"><span>Commercial mode</span><strong>{{ $modes[$settings->mode] }}</strong><span>{{ $paymentCheckoutEnabled ? 'Checkout enabled' : 'Checkout disabled' }}</span></div>
            <div class="owner-stat"><span>Credit packages</span><strong>{{ $packages->count() }}</strong><span>Public API {{ $settings->public_api_enabled ? 'enabled' : 'disabled' }}</span></div>
            <div class="owner-stat"><span>Default currency</span><strong>{{ $settings->default_currency }}</strong><span>{{ $settings->tax_inclusive ? 'Tax included' : 'Tax excluded' }}</span></div>
        </div>

        <section class="owner-panel" id="packages">
            <h2>Credit packages</h2>
            <p>Each paid market hour uses one credit. Adding a market to a watchlist is free.</p>
            <p>Six fixed packages, with independent one-time and monthly recurring prices. Review reference prices and enable purchases for each package. CAD prices are configured separately.</p>
            <div class="owner-scroll"><table class="owner-table">
                <thead><tr><th>Package</th><th>Credits</th><th>Purchases</th><th>Version</th></tr></thead>
                <tbody>@foreach ($packages as $package)
                    <tr><td><a href="{{ route('owner.commercial.packages.edit', $package->slug) }}">{{ ucfirst($package->slug) }}</a></td>
                        <td>{{ number_format($package->credits) }}</td><td>{{ $package->purchasable ? 'Enabled' : 'Disabled' }}</td><td>{{ $package->current_version }}</td></tr>
                @endforeach</tbody>
            </table></div>
        </section>
        <details class="owner-panel" id="plans"><summary>Legacy access plans</summary>
            <h2>Plans in {{ $settings->default_currency }}</h2>
            <div class="owner-scroll">
                <table class="owner-table">
                    <thead><tr><th>Plan</th><th>Status</th><th>Market limit</th><th>Onboardings / month</th><th>Monthly</th><th>Annual</th><th>Version</th></tr></thead>
                    <tbody>
                        @foreach ($plans as $plan)
                            <tr>
                                <td><a href="{{ route('owner.commercial.plans.edit', $plan->id) }}">{{ $plan->name }}</a><small>{{ $plan->slug }}</small></td>
                                <td>{{ ucfirst($plan->status) }}<small>{{ $plan->is_public ? 'Public' : 'Private' }}</small></td>
                                <td>{{ $plan->market_slots }}</td><td>{{ $plan->monthly_onboardings }}</td>
                                <td>{{ $plan->price['monthly'] ?? '—' }}</td><td>{{ $plan->price['annual'] ?? '—' }}</td>
                                <td>{{ $plan->current_version }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="owner-actions"><a href="{{ route('owner.commercial.plans.create') }}">Create plan</a></div>
        </details>
        <form id="settings" class="owner-panel" method="POST" action="{{ route('owner.commercial.update') }}">
            @csrf
            @method('PUT')
            @php
                $value = static function (string $key) use ($settings, $errors): mixed {
                    $old = old($key);
                    return ! $errors->has('revision') && is_scalar($old) ? $old : $settings->$key;
                };
            @endphp
            <input type="hidden" name="revision" value="{{ $value('revision') }}">
            <h2>Commercial mode</h2>
            <p class="owner-muted">These settings prepare the catalogue for billing. Checkout is disabled. Outside Development mode, market changes use commercial limits.</p>
            <div class="owner-filters">
                <label>Mode
                    <select name="mode">
                        @foreach ($modes as $code => $label)
                            <option value="{{ $code }}" @selected($value('mode') === $code)>{{ $label }} ({{ $code }})</option>
                        @endforeach
                    </select>
                </label>
                <label>To change modes, type the new mode code<input autocomplete="off" name="confirm_mode" maxlength="20"></label>
            </div>
            <h3>Pricing and publication</h3>
            <div class="owner-filters">
                <label>Enabled currencies, separated by commas<input name="currencies" required value="{{ $currencies }}"></label>
                <label>Default currency
                    <select name="default_currency">
                        @foreach (explode(', ', $currencies) as $code)
                            <option @selected($value('default_currency') === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <p class="owner-muted">Enable a currency first, then add its prices to each active plan before making it the default. Prices are never converted automatically.</p>
            <div class="owner-grid">
                <input type="hidden" name="tax_inclusive" value="0">
                <p>Credit package prices exclude tax. Configure tax rules under Billing.</p>
                @foreach (['grandfather_existing'=>'Keep existing prices by default','promotion_stacking'=>'Allow promotion stacking','public_api_enabled'=>'Publish catalogue API'] as $field => $label)
                    <label>{{ $label }}
                        <select name="{{ $field }}"><option value="1" @selected($value($field))>Yes</option><option value="0" @selected(! $value($field))>No</option></select>
                    </label>
                @endforeach
            </div>
            <h3>Credit package policy</h3>
            <div class="owner-grid">
                <label>Recurring discount (basis points; 800 = 8%)<input type="number" name="recurring_discount_bps" min="0" max="9999" value="{{ $value('recurring_discount_bps') }}" required></label>
                <label>Paused price retention (days)<input type="number" name="paused_price_days" min="0" max="365" value="{{ $value('paused_price_days') }}" required></label>
            </div>
            <p class="owner-muted">The discount prefills a blank recurring price when saving a package. Existing prices stay unchanged. USD is available internationally; other currencies require a verified billing country in the list below.</p>
            @foreach ($countryMappings as $mapping)
                @if ($mapping->code !== 'USD')
                    <label>{{ $mapping->code }} billing countries (two-letter codes, separated by commas)
                        <input name="country_mappings[{{ $mapping->code }}]" value="{{ implode(', ', json_decode($mapping->billing_countries ?? '[]', true)) }}">
                    </label>
                @endif
            @endforeach
            <h3>Legacy policy periods in days</h3>
            <div class="owner-grid">
                @foreach (['confirmation_days'=>'Replacement confirmation','grace_days'=>'Payment grace period','recovery_days'=>'Payment recovery','transition_days'=>'Launch transition'] as $field => $label)
                    <label>{{ $label }}<input name="{{ $field }}" type="number" required min="{{ $field === 'confirmation_days' ? 1 : 0 }}" max="365" value="{{ $value($field) }}"></label>
                @endforeach
            </div>
            <button type="submit">Save settings</button>
        </form>
        <section class="owner-panel" id="history">
            <h2>Change history</h2>
            <div class="owner-scroll">
                <table class="owner-table">
                    <thead><tr><th>Revision</th><th>When</th><th>Actor</th><th>Change</th></tr></thead>
                    <tbody>
                        @foreach ($audit as $entry)
                            <tr>
                                <td>{{ $entry->revision }}</td><td><x-display-time :value="$entry->created_at" /></td>
                                <td>{{ $entry->actor_id ?? 'Installation' }}</td>
                                <td><details><summary>{{ $entry->action }}</summary><pre>{{ json_encode(json_decode($entry->details), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></details></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $audit->fragment('history')->links() }}
        </section>
    </div>
</x-owner.layout>
