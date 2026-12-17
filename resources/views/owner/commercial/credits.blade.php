<x-owner.layout title="Commercial reports and credits">
    <div class="credit-page">
        <section class="owner-panel">
            <h2>Commercial report · {{ strtoupper($env) }}</h2>
            <form class="credit-filters">
                <label>From <input type="date" name="from" value="{{ $start->toDateString() }}"></label>
                <label>Through <input type="date" name="to" value="{{ $end->subDay()->toDateString() }}"></label>
                <label>Payments <select name="environment">
                    <option>live</option><option @selected($env==='sandbox')>sandbox</option>
                </select></label>
                <label>Currency <select name="currency">
                    <option value="">All</option>
                    @foreach(['CAD','USD'] as $unit)<option @selected($currency===$unit)>{{ $unit }}</option>@endforeach
                </select></label>
                <div class="credit-actions">
                    <button>Compare</button>
                    <button name="format" value="csv">CSV</button>
                    <button name="format" value="pdf">PDF</button>
                </div>
            </form>
            <details><summary>How to read this report</summary>
                <p class="owner-muted">Dates are in UTC. Compare the selected range with the preceding period. Amounts are in minor currency units. Fees reflect known amounts by original invoice date. Recurring revenue uses current active agreements. Internal credits and registrations apply across environments.</p>
            </details>
            <div class="owner-scroll" tabindex="0" role="region" aria-label="Commercial comparison">
                <table class="owner-table">
                    <thead><tr><th>Period</th><th>Currency or scope</th><th>Metric</th><th>Value</th></tr></thead>
                    <tbody>@foreach($rows as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
                </table>
            </div>
        </section>
        <div class="credit-tools">
            <section class="owner-panel">
                <h2>Grant credits</h2>
                <form method="post" action="{{ route('owner.commercial.credits.grant') }}">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                    <label>Registered emails
                        <span class="owner-muted">One per line, up to 100 accounts</span>
                        <textarea rows="5" placeholder="name@example.com" name="recipients" required></textarea>
                    </label>
                    <label>Credits per account <input type="number" name="credits" min="1" required></label>
                    <label>Reason <input name="reason" required maxlength="500"></label>
                    <button>Grant credits to all listed accounts</button>
                </form>
                <details><summary>Latest 20 grants</summary>
                    @forelse($grants as $grant)
                        <p>{{ $grant->created_at }} · {{ $grant->actor_id }} granted {{ $grant->quantity }} credits to {{ $grant->user_id }} · {{ $grant->reason }}</p>
                    @empty
                        <p class="owner-muted">No grants yet.</p>
                    @endforelse
                </details>
            </section>
            <section class="owner-panel">
                <h2>Promotion codes</h2>
                <form class="credit-campaign" method="post" action="{{ route('owner.commercial.credits.create') }}">
                    @csrf
                    <label class="credit-half">Campaign <input name="name" required maxlength="100"></label>
                    <label class="credit-half">Code <input name="code" required pattern="[A-Za-z0-9_\-]{3,64}"></label>
                    <label class="credit-third">Credits per use <input type="number" name="credits" min="1" required></label>
                    <label class="credit-third">Total uses <input type="number" name="global_limit" min="1" required></label>
                    <label class="credit-third">Uses per account <input type="number" name="user_limit" min="1" required></label>
                    <label class="credit-half">Starts UTC <input type="datetime-local" name="starts_at" required></label>
                    <label class="credit-half">Ends UTC (exclusive) <input type="datetime-local" name="ends_at" required></label>
                    <label class="credit-check"><input type="checkbox" name="new_only" value="1"> Only accounts created from the start time onward</label>
                    <label>Reason <input name="reason" maxlength="500" required></label>
                    <button>Create campaign</button>
                </form>
            </section>
        </div>
        @foreach($campaigns as $campaign)
            <article class="owner-panel">
                <h3>{{ $campaign->name }} · {{ $campaign->code }}</h3>
                <p>{{ $campaign->credits }} credits · {{ $campaign->used }}/{{ $campaign->global_limit }} uses · {{ $campaign->user_limit }} per account · {{ $campaign->new_only ? 'New accounts' : 'All accounts' }}</p>
                <p>{{ $campaign->starts_at }} to {{ $campaign->ends_at }} UTC · {{ $campaign->actor_id }} · {{ $campaign->reason }}</p>
                @if($campaign->disabled_at)
                    <p>Disabled {{ $campaign->disabled_at }} by {{ $campaign->disabled_by }} · {{ $campaign->disable_reason }}</p>
                @else
                    <form method="post" action="{{ route('owner.commercial.credits.disable',$campaign->id) }}">
                        @csrf
                        <label>Reason <input name="reason" maxlength="500" required></label>
                        <button class="owner-danger">Disable code</button>
                    </form>
                @endif
            </article>
        @endforeach
        {{ $campaigns->links() }}
    </div>
</x-owner.layout>
