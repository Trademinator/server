<x-owner.layout :title="$title.' tournaments'">
    <p class="owner-actions"><a href="{{ route('owner.tournaments.index') }}">← Tournament dashboard</a></p>
    <section class="owner-panel">
        <h2>{{ $title }} tournaments</h2>
        @if ($category === 'news-relevance')
            <p class="owner-muted">A classifier-selection competition per language and content scope. Historical attempts are retained as the most recent evaluation snapshot, not immutable tournament runs.</p>
        @elseif (str_starts_with($category, 'market-'))
            <p class="owner-muted">Both market prediction targets are evaluated within each recorded research run. Open a run to jump directly to its {{ $category === 'market-action' ? 'Action' : 'Outcome' }} leaderboard and full validation evidence.</p>
        @else
            <p class="owner-muted">Independent News Outcome competitions by market, candle period and target (T1–T4). Only qualified active models are eligible for production predictions.</p>
        @endif
        <p>{{ $runs->total() }} recorded {{ $category === 'news-relevance' ? 'evaluation scopes' : 'runs' }}.</p>
        <div class="owner-scroll"><table class="owner-table">
            @if (str_starts_with($category, 'market-'))
                <thead><tr><th>Market / period</th><th>Run</th><th>State</th><th>Created</th><th>Details</th></tr></thead>
                <tbody>
                @forelse($runs as $run)
                    @php($manifest = json_decode($run->manifest ?? '{}', true) ?: [])
                    <tr>
                        <td>{{ $manifest['exchange'] ?? 'Unknown' }} · {{ $manifest['symbol'] ?? 'Unknown' }} · {{ $manifest['period'] ?? 'Unknown' }}</td>
                        <td><code>{{ $run->run_id }}</code></td>
                        <td>{{ $run->status }}</td>
                        <td><x-display-time :value="$run->created_at" /></td>
                        <td><a href="{{ route('owner.tournaments.show', $run->run_id) }}#{{ $category === 'market-action' ? 'action' : 'outcome' }}">View {{ $category === 'market-action' ? 'Action' : 'Outcome' }} evidence</a></td>
                    </tr>
                @empty<tr><td colspan="5">No market tournament runs recorded yet.</td></tr>@endforelse
                </tbody>
            @elseif($category === 'news-outcome')
                <thead><tr><th>Market</th><th>Target</th><th>Status</th><th>Leader</th><th>Created</th><th>Details</th></tr></thead>
                <tbody>
                @forelse($runs as $run)
                    <tr><td>{{ $run->exchange ?? 'Unknown' }} · {{ $run->symbol ?? 'Unknown' }} · {{ $run->period }}</td>
                        <td>{{ $run->target }}</td><td>{{ $run->status }}<small>{{ $run->reason }}</small></td>
                        <td>{{ $run->leader ?? 'Not selected' }}</td><td><x-display-time :value="$run->created_at"/></td>
                        <td><a href="{{ route('owner.tournaments.news-outcome', $run->id) }}">Inspect competition #{{ $run->id }}</a></td></tr>
                @empty<tr><td colspan="6">No News Outcome runs yet. Training requires sufficient eligible historical observations.</td></tr>@endforelse
                </tbody>
            @else
                <thead><tr><th>Language</th><th>Source scope</th><th>Winning learner</th><th>Precision</th><th>Recall</th><th>Details</th></tr></thead>
                <tbody>
                @forelse($runs as $run)
                    <tr><td>{{ $run->language }}</td><td>{{ $run->scope }}</td>
                        <td>{{ $run->metrics['winner'] ?? 'No qualifying winner' }}</td>
                        <td>{{ isset($run->metrics['candidates'][$run->metrics['winner'] ?? '']['precision']) ? number_format(100 * $run->metrics['candidates'][$run->metrics['winner']]['precision'], 2).'%' : '—' }}</td>
                        <td>{{ isset($run->metrics['candidates'][$run->metrics['winner'] ?? '']['recall']) ? number_format(100 * $run->metrics['candidates'][$run->metrics['winner']]['recall'], 2).'%' : '—' }}</td>
                        <td><a href="{{ route('owner.tournaments.news-relevance', [$run->language, $run->scope]) }}">Inspect classifiers</a></td></tr>
                @empty<tr><td colspan="6">No News Relevance evaluations recorded yet.</td></tr>@endforelse
                </tbody>
            @endif
        </table></div>
        {{ $runs->links() }}
    </section>
</x-owner.layout>
