<nav class="owner-nav" aria-label="Tournament reports">
    @foreach (['latest' => 'Latest fair leaderboard', 'history' => 'Run history', 'shadow' => 'Shadow sessions', 'weekly' => 'Saturday decisions', 'legacy' => 'Legacy reports'] as $scope => $label)
        <a href="{{ route('owner.tournaments.index', ['scope' => $scope]) }}" @if (($active ?? null) === $scope) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
