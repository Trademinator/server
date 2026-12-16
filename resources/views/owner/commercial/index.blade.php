<x-owner.layout title="Commercial settings">
    <nav class="owner-nav" aria-label="Commercial">
        <a href="#plans">Plans</a>
        <a href="#settings">Settings</a>
        @if (Route::has('owner.commercial.grants.index'))
            <a href="{{ route('owner.commercial.grants.index') }}">Complimentary access and allowances</a>
        @endif
        <a href="#history">Change history</a>
        @if ($settings->public_api_enabled)
            <a href="{{ url('/api/v1/plans') }}">Public catalogue JSON ↗</a>
        @endif
    </nav>
    <div class="owner-grid">
        <div class="owner-stat"><span>Commercial mode</span><strong>{{ $modes[$settings->mode] }}</strong><span>Checkout disabled</span></div>
        <div class="owner-stat"><span>Active public plans</span><strong>{{ $plans->where('status', 'active')->where('is_public', true)->count() }}</strong><span>Public API {{ $settings->public_api_enabled ? 'enabled' : 'disabled' }}</span></div>
        <div class="owner-stat"><span>Default currency</span><strong>{{ $settings->default_currency }}</strong><span>{{ $settings->tax_inclusive ? 'Tax included' : 'Tax excluded' }}</span></div>
    </div>

    <section class="owner-panel" id="plans">
        <h2>Plans in {{ $settings->default_currency }}</h2>
        <div class="owner-scroll">
            <table class="owner-table">
                <thead><tr><th>Plan</th><th>Status</th><th>Slots</th><th>Onboardings / month</th><th>Monthly</th><th>Annual</th><th>Version</th></tr></thead>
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
    </section>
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
            @foreach (['tax_inclusive'=>'Prices include tax','grandfather_existing'=>'Keep existing prices by default','promotion_stacking'=>'Allow promotion stacking','public_api_enabled'=>'Publish catalogue API'] as $field => $label)
                <label>{{ $label }}
                    <select name="{{ $field }}"><option value="1" @selected($value($field))>Yes</option><option value="0" @selected(! $value($field))>No</option></select>
                </label>
            @endforeach
        </div>
        <h3>Policy periods in days</h3>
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
</x-owner.layout>
