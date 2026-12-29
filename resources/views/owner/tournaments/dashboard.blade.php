<section class="owner-panel" aria-labelledby="tournament-dashboard-title">
    <h2 id="tournament-dashboard-title">Tournament dashboard</h2>
    <p class="owner-muted">Choose a competition to inspect its runs, candidates, evaluation evidence and qualification status. News Relevance is a classifier-selection competition; the others use recorded tournament runs.</p>
    <div class="owner-grid tournament-categories">
        @foreach ([
            'market-action' => ['Market Action', 'Directional trading decisions'],
            'market-outcome' => ['Market Outcome', 'Market movement classification'],
            'news-relevance' => ['News Relevance', 'Article classification and relevance'],
            'news-outcome' => ['News Outcome', 'News-driven market reaction']
        ] as $key => [$name, $description])
            <a class="owner-stat tournament-category" href="{{ route('owner.tournaments.category', $key) }}">
                <span>{{ $name }}</span>
                <strong>{{ number_format($dashboard[$key] ?? 0) }}</strong>
                <span>{{ $key === 'news-relevance' ? 'Evaluated language/scope combinations' : 'Recorded runs' }}</span>
                <p>{{ $description }}</p>
                <span>Open details →</span>
            </a>
        @endforeach
    </div>
    <p class="owner-muted">Market Action and Market Outcome share the same recorded research runs, with independent leaderboards within each run. The counts therefore overlap by design.</p>
</section>
