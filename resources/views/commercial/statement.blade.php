<x-layouts.app title="Credit statement">
    <div class="commerce owner-page commerce-billing">
        <section class="owner-panel">
                <h1>Credit statement</h1>
                <p>Current balance <strong>{{ $balance }} credits</strong> · <a href="{{ route('billing.index') }}">Invoices and receipts</a></p>
                @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
                @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
                <form method="post" action="{{ route('credits.redeem') }}">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                    <label>Promotion code <input name="code" required maxlength="64"></label>
                    <button>Redeem</button>
                </form>
        </section>
        <section class="owner-panel">
            <h2>Activity in UTC</h2>
                <form>
                    <label>From <input type="date" name="from" value="{{ $start->toDateString() }}"></label>
                    <label>Through <input type="date" name="to" value="{{ $end->subDay()->toDateString() }}"></label>
                    <label>Activity <select name="kind">
                        <option value="">All</option>
                        @foreach(['issue','debit','reversal','revocation'] as $kind)
                            <option @selected(request('kind')===$kind)>{{ $kind }}</option>
                        @endforeach
                    </select></label>
                    <button>Apply</button>
                    <button name="format" value="csv">Download allocations CSV</button>
                </form>
                <p>Expand a day for hourly changes. The CSV lists one row per lot. Entries spanning multiple lots repeat the closing balance.</p>
                @forelse($days as $day)
                    <details>
                        <summary>{{ $day->day }} · {{ sprintf('%+d',$day->change_total) }} credits</summary>
                        <div class="owner-scroll" tabindex="0"><table class="owner-table">
                            <thead><tr><th>Hour</th><th>Activity</th><th>Source</th><th>Change</th></tr></thead>
                            <tbody>
                            @foreach($details->get($day->day,[]) as $item)
                                <tr><td>{{ substr($item->hour_key,-2) }}:00</td><td>{{ $item->kind }}</td><td>{{ $item->origin }}</td><td>{{ $item->delta }}</td></tr>
                            @endforeach
                            </tbody>
                        </table></div>
                    </details>
                @empty
                    <p>No matching credit activity.</p>
                @endforelse
                {{ $days->links() }}
        </section>
    </div>
</x-layouts.app>
