@php($navigationCategory = $category ?? 'market-'.($selectedTarget ?? 'action'))
<nav class="owner-nav" aria-label="Tournament reports">
    <a href="{{ route('owner.tournaments.index') }}">← Tournament dashboard</a>
    @foreach (['latest' => 'Latest fair leaderboard', 'history' => 'Run history', 'shadow' => 'Shadow sessions', 'weekly' => 'Saturday decisions', 'legacy' => 'Legacy reports'] as $scope => $label)
        @continue($scope === 'weekly' && $navigationCategory === 'market-outcome')
        <a href="{{ route('owner.tournaments.category', ['category' => $navigationCategory, 'scope' => $scope]) }}" @if (($active ?? null) === $scope) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
