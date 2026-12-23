<x-owner.layout :title="$plan ? 'Edit '.$translations['en']['name'] : 'Create plan'">
    <div class="commerce">
        @php
            $free = $plan?->slug === 'free';
            $value = static function (string $key, mixed $default = '') use ($errors): mixed {
                $previous = $errors->has('revision') ? $default : old($key, $default);

                return is_scalar($previous) || $previous === null ? $previous : $default;
            };
        @endphp
        <nav class="owner-nav"><a href="{{ route('owner.commercial.index') }}">← Commercial settings</a></nav>
        <form method="POST" action="{{ $plan ? route('owner.commercial.plans.update', $plan->id) : route('owner.commercial.plans.store') }}">
            @csrf
            @if ($plan)
                @method('PUT')
            @endif
            <input type="hidden" name="revision" value="{{ $value('revision', $settings->revision) }}">
            <section class="owner-panel">
                <h2>Catalogue settings</h2>
                <p>These legacy access limits do not set credit prices. Manage purchases under Credit packages.</p>
                <div class="owner-grid">
                    <label>Permanent slug
                        <input name="slug" required maxlength="64" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="starter"
                               value="{{ $plan?->slug ?? $value('slug') }}" @readonly($plan !== null)>
                    </label>
                    <label>Plan status
                        <select name="status">
                            @foreach ($free ? ['active'] : ['draft', 'active', 'discontinued', 'archived'] as $status)
                                <option value="{{ $status }}" @selected($value('status', $plan?->status ?? 'draft') === $status)>{{ ucfirst($status) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Display order
                        <input type="number" name="sort_order" min="0" max="65535" required value="{{ $value('sort_order', $plan?->sort_order ?? 0) }}">
                    </label>
                    @foreach (['is_public' => 'Show in public catalogue', 'purchasable' => 'Allow purchases'] as $key => $label)
                        <label>{{ $label }}
                            <select name="{{ $key }}">
                                @foreach ($free ? [(int) $plan->$key] : [0, 1] as $option)
                                    <option value="{{ $option }}" @selected((int) $value($key, $plan?->$key ?? 0) === $option)>{{ $option ? 'Yes' : 'No' }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
                <p class="owner-muted">Only active public plans appear in the catalogue. Discontinued plans remain available to existing subscribers.</p>
            </section>
            <section class="owner-panel">
                <h2>Commercial terms @if ($plan)<span class="owner-badge">Version {{ $terms->version }}</span>@endif</h2>
                <div class="owner-grid">
                    @foreach (['market_slots' => 'Market limit', 'monthly_onboardings' => 'Monthly onboardings'] as $key => $label)
                        <label>{{ $label }}
                            <input type="number" name="{{ $key }}" min="{{ $key === 'market_slots' ? 1 : 0 }}" max="1000000" required value="{{ $value($key, $terms?->$key ?? 1) }}">
                        </label>
                    @endforeach
                    @foreach (['paper_trading' => 'Paper trading', 'live_trading' => 'Live trading eligibility'] as $key => $label)
                        <label>{{ $label }}
                            <select name="{{ $key }}">
                                @foreach ($free && $key === 'live_trading' ? [0] : [0, 1] as $option)
                                    <option value="{{ $option }}" @selected((int) $value($key, $terms?->$key ?? ($key === 'paper_trading')) === $option)>{{ $option ? 'Yes' : 'No' }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
                <h3>Recurring prices</h3>
                <p class="owner-muted">Enter each amount with two decimal places. Active plans require both {{ $settings->default_currency }} prices. Leave both fields blank to omit an optional currency.</p>
                @foreach ($currencies as $code)
                    <div class="owner-filters">
                        @foreach (['monthly' => 'Monthly', 'annual' => 'Annual'] as $period => $label)
                            <label>{{ $label }} ({{ $code }})
                                <input name="prices[{{ $code }}][{{ $period }}]" inputmode="decimal" pattern="(0|[1-9][0-9]{0,8})\.[0-9]{2}"
                                       placeholder="0.00" value="{{ $value('prices.'.$code.'.'.$period, $prices[$code][$period] ?? ($free ? '0.00' : '')) }}" @readonly($free)>
                            </label>
                        @endforeach
                    </div>
                @endforeach
                <label>Keep existing subscribers on their original terms for this revision
                    <select name="grandfather_existing">
                        <option value="1" @selected($value('grandfather_existing', $settings->grandfather_existing))>Yes</option>
                        <option value="0" @selected(! $value('grandfather_existing', $settings->grandfather_existing))>No</option>
                    </select>
                </label>
                <p class="owner-muted">Changes to prices, limits or trading eligibility create a new version. This choice applies only to new versions.</p>
            </section>
            <section class="owner-panel">
                <h2>Plan descriptions</h2>
                <p class="owner-muted">Leave a French or Spanish field blank to use its English text.</p>
                @foreach (['en' => 'English', 'fr' => 'French', 'es' => 'Spanish'] as $locale => $language)
                    @php($copy = $translations[$locale] ?? [])
                    <h3>{{ $language }}</h3>
                    <div class="owner-grid">
                        <label>Name
                            <input name="translations[{{ $locale }}][name]" maxlength="100" value="{{ $value('translations.'.$locale.'.name', $copy['name'] ?? '') }}" @required($locale === 'en')>
                        </label>
                        <label>Description
                            <textarea name="translations[{{ $locale }}][description]" class="block w-full rounded border p-2 dark:bg-gray-700" rows="3" maxlength="500" @required($locale === 'en')>{{ $value('translations.'.$locale.'.description', $copy['description'] ?? '') }}</textarea>
                        </label>
                        <label>Features (one per line)
                            <textarea name="translations[{{ $locale }}][features]" class="block w-full rounded border p-2 dark:bg-gray-700" rows="3" maxlength="2000">{{ $value('translations.'.$locale.'.features', implode("\n", $copy['features'] ?? [])) }}</textarea>
                        </label>
                    </div>
                @endforeach
                <div class="owner-actions">
                    <button type="submit">{{ $plan ? 'Save plan' : 'Create plan' }}</button>
                    <a href="{{ route('owner.commercial.index') }}">Cancel</a>
                </div>
            </section>
        </form>
        @if ($plan)
            <section class="owner-panel">
                <h2>Recent versions</h2>
                <div class="owner-scroll">
                    <table class="owner-table">
                        <thead><tr><th>Version</th><th>Saved</th><th>Market limit</th><th>Onboardings</th><th>Paper</th><th>Live eligibility</th><th>Monthly / Annual</th><th>Keep prior terms</th></tr></thead>
                        <tbody>
                        @foreach ($versions as $version)
                            <tr>
                                <td>{{ $version->version }}</td>
                                <td><x-display-time :value="$version->created_at" /></td>
                                <td>{{ $version->market_slots }}</td>
                                <td>{{ $version->monthly_onboardings }}</td>
                                <td>{{ $version->paper_trading ? 'Yes' : 'No' }}</td>
                                <td>{{ $version->live_trading ? 'Yes' : 'No' }}</td>
                                <td>
                                    @foreach (json_decode($version->prices, true) as $code => $row)
                                        <div>{{ $code }} {{ $row['monthly'] }} / {{ $row['annual'] }}</div>
                                    @endforeach
                                </td>
                                <td>{{ $version->grandfather_existing ? 'Yes' : 'No' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-owner.layout>
