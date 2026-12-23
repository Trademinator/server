<x-owner.layout title="Complimentary access">
    <div class="commerce">
        <nav class="owner-nav" aria-label="Commercial">
            <a href="{{ route('owner.commercial.index') }}">← Commercial settings</a>
            <a href="{{ route('owner.users') }}">User directory</a>
        </nav>
        <section class="owner-panel">
            <form class="owner-filters" method="GET" action="{{ route('owner.commercial.grants.index') }}">
                <label>Customer email or UUID
                    <input name="user_id" size="40" maxlength="255" required value="{{ $lookup }}">
                </label>
                <button>Find account</button>
            </form>
            @if ($target)
                <a href="{{ route('owner.users.show', $target) }}">{{ $target->name }}</a> · {{ $target->email }}
                <p class="owner-muted">{{ $target->getKey() }}</p>
            @elseif ($lookup)
                <p role="alert">No account matches that email or UUID.</p>
            @endif
        </section>
        @if ($target)
            <div class="owner-grid">
                <div class="owner-stat"><span>Current access</span><strong>{{ ucfirst($access['slug']) }}</strong><span>{{ $access['unrestricted'] ? 'Unrestricted' : ucfirst($account->type).' account' }}</span></div>
                <div class="owner-stat"><span>Market capacity</span><strong>{{ $access['slots'] ?? 'Unlimited' }}</strong><span>Across all Clients</span></div>
                <div class="owner-stat"><span>Remaining onboardings</span><strong>{{ $summary['remaining'] ?? 'Unlimited' }}</strong><span>Resets <x-display-time :value="$summary['reset_at']" /></span></div>
            </div>
            <section class="owner-panel">
                <h2>Grant access</h2>
                <p>Extensions keep the existing billing period. Scheduled grants take over after the paid term ends.</p>
                @if ($account->type === 'paid')
                    <p>Current paid term ends <x-display-time :value="$account->ends_at" />.</p>
                @endif
                <form method="POST" action="{{ route('owner.commercial.grants.store') }}">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ $target->getKey() }}">
                    <div class="owner-filters">
                        <label>Behaviour
                            <select name="type">
                                <option value="extension">Extend privileges</option>
                                @if ($account->type === 'paid')
                                    <option value="scheduled">After paid term</option>
                                @endif
                            </select>
                        </label>
                        <label>Plan
                            <select name="plan_version_id">
                                <option value="">Custom overrides only</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}">{{ ucfirst($plan->slug) }} · v{{ $plan->version }} · {{ $plan->market_slots }} markets</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <h3>Individual overrides</h3>
                    <p class="owner-muted">Leave amounts blank to use the plan limits. Unlimited overrides the amount. Existing paid capacity is preserved. Eligibility never starts trading.</p>
                    <div class="owner-grid">
                        <div>
                            <label>Market limit<input type="number" name="market_slots" min="1" max="1000000"></label>
                            <label><input type="checkbox" name="unlimited_slots" value="1" style="display:inline"> Unlimited markets</label>
                        </div>
                        <div>
                            <label>Monthly onboardings<input type="number" name="monthly_onboardings" min="0" max="1000000"></label>
                            <label><input type="checkbox" name="unlimited_onboardings" value="1" style="display:inline"> Unlimited onboardings</label>
                        </div>
                        <label>Live API eligibility
                            <select name="live_trading">
                                <option value="">Use plan eligibility</option>
                                <option value="1">Allow</option>
                                <option value="0">Disable</option>
                            </select>
                        </label>
                    </div>
                    <h3>Access period · {{ $timezone }}</h3>
                    <p class="owner-muted">An empty start means now for extensions or the paid term’s end for scheduled grants. Choose an end or select lifetime.</p>
                    <div class="owner-filters">
                        <label>Start<input type="datetime-local" name="starts_at"></label>
                        <label>End<input type="datetime-local" name="ends_at"></label>
                        <label><input type="checkbox" name="lifetime" value="1" style="display:inline"> Lifetime</label>
                    </div>
                    <label>Reason for this grant<input name="reason" required maxlength="500" size="72"></label>
                    <div class="owner-actions"><button>Grant access</button></div>
                </form>
            </section>
            <section class="owner-panel">
                <h2>Grant history</h2>
                <div class="owner-scroll">
                    <table class="owner-table">
                        <thead><tr><th>Grant</th><th>Period</th><th>Details</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse ($grants as $grant)
                                <tr>
                                    <td>
                                        {{ $grant->slug ? ucfirst($grant->slug).' v'.$grant->version : 'Custom' }} · {{ ucfirst($grant->type) }}
                                        <small>Market limit · {{ $grant->unlimited_slots ? 'Unlimited' : ($grant->market_slots ?? 'Plan') }}</small>
                                        <small>Onboardings · {{ $grant->unlimited_onboardings ? 'Unlimited' : ($grant->monthly_onboardings ?? 'Plan') }}</small>
                                        <small>Live eligibility · {{ $grant->live_trading === null ? 'Plan' : ($grant->live_trading ? 'Allowed' : 'Disabled') }}</small>
                                    </td>
                                    <td><x-display-time :value="$grant->starts_at" /><small>Until <x-display-time :value="$grant->ends_at" fallback="revoked" /></small></td>
                                    <td>
                                        {{ $grant->reason }}
                                        <small>Granted by {{ $grant->granted_by }} on <x-display-time :value="$grant->created_at" /></small>
                                        @if ($grant->revoked_at)
                                            <small>{{ $grant->revocation_reason }} · Revoked by {{ $grant->revoked_by }} on <x-display-time :value="$grant->revoked_at" /></small>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($grant->revoked_at)
                                            Revoked
                                        @elseif ($grant->finished_at || ($grant->ends_at && $grant->ends_at <= now()->toDateTimeString()))
                                            Expired
                                        @else
                                            <span class="owner-badge">{{ $grant->starts_at <= now()->toDateTimeString() ? 'Active' : 'Scheduled' }}</span>
                                            <details>
                                                <summary>Revoke grant</summary>
                                                <form method="POST" action="{{ route('owner.commercial.grants.revoke', $grant->id) }}">
                                                    @csrf
                                                    <input type="hidden" name="user_id" value="{{ $target->getKey() }}">
                                                    <label>Revocation reason<input name="revocation_reason" required maxlength="500"></label>
                                                    <button class="owner-danger">Revoke immediately</button>
                                                </form>
                                            </details>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4">No grants yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $grants->links() }}
            </section>
            <section class="owner-panel">
                <h2>Monthly onboarding allowance</h2>
                <p>{{ $summary['used'] }} used · {{ $summary['adjustment'] }} net adjustment</p>
                <form method="POST" class="owner-filters" action="{{ route('owner.commercial.grants.adjust') }}">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ $target->getKey() }}">
                    <label>Amount to add or subtract<input name="amount" type="number" required min="-1000000" max="1000000" placeholder="e.g. 2 or -1"></label>
                    <label>Reason<input name="adjustment_reason" required maxlength="500" size="48"></label>
                    <button>Adjust current month</button>
                </form>
                <div class="owner-scroll">
                    <table class="owner-table">
                        <thead><tr><th>When</th><th>State</th><th>Market or adjustment</th><th>Reason</th></tr></thead>
                        <tbody>
                            @forelse ($usage as $entry)
                                <tr>
                                    <td><x-display-time :value="$entry->created_at" /></td><td>{{ ucfirst($entry->state) }}</td>
                                    <td>{{ $entry->market_id ?? $entry->adjustment }}</td><td>{{ $entry->reason }}<small>{{ $entry->actor_id }}</small></td>
                                </tr>
                            @empty
                                <tr><td colspan="4">No onboarding activity yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $usage->links() }}
            </section>
        @endif
    </div>
</x-owner.layout>
