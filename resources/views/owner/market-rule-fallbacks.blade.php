<x-owner.layout title="Missing exchange rules" :wide="true">
    <div class="owner-panel">
        <h2>Exchange market-rule fallbacks</h2>
        <p>Missing values: <strong>{{ $pending }}</strong>. CCXT always takes priority. Manually entered values are used only when CCXT omits a rule. A missing rule never becomes a zero trading limit.</p>
        <p>Choose quantity only when the exchange explicitly confirms there is no independent minimum order value. Leave the value blank and supply the official source. Unknown keeps orders blocked unless another verified exchange rule applies.</p>
        @if($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
        <p><a href="{{ route('owner.overview') }}">Owner dashboard</a></p>
        @if(session('status')) <p role="status">{{ session('status') }}</p> @endif
    </div>
    <div class="owner-panel">
        <table class="owner-table">
            <thead><tr><th>Exchange</th><th>Market</th><th>Rule</th><th>Fallback value</th><th>Evidence URL</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($records as $record)
                <tr>
                    <td>{{ $record->exchange }}</td><td>{{ $record->symbol }}</td><td>{{ str_replace('_', ' ', $record->rule) }}</td>
                    <td colspan="3">
                        <form method="POST" action="{{ route('owner.market-rule-fallbacks.update', $record->id) }}" style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center">
                            @csrf @method('PUT')
                            @if($record->rule === 'cost_min')
                                <label>Minimum cost
                                    <select name="condition">
                                        <option value="unknown" @selected(!$record->quantity_only && $record->value === null)>Unknown</option>
                                        <option value="fixed" @selected($record->value !== null)>Fixed in quote currency</option>
                                        @if($record->exchange !== 'cryptocom')
                                            <option value="quantity_only" @selected($record->quantity_only)>Quantity only (confirmed)</option>
                                        @endif
                                    </select>
                                </label>
                            @endif
                            <label>Value <input type="text" inputmode="decimal" name="value" value="{{ $record->value }}" @required($record->rule !== 'cost_min') placeholder="Positive decimal" aria-label="Fallback value for {{ $record->symbol }} {{ $record->rule }}"></label>
                            <label>Official source <input type="url" name="source_url" value="{{ $record->source_url }}" @required($record->rule !== 'cost_min') placeholder="https://..." style="min-width:18rem"></label>
                            <button type="submit">Save</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">No fallback rules discovered yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $records->links() }}
    </div>
</x-owner.layout>
