<x-owner.layout title="News Outcome tournament">
    <p class="owner-actions"><a href="{{ route('owner.tournaments.index') }}">← Dashboard</a><a href="{{ route('owner.tournaments.category', 'news-outcome') }}">← News Outcome</a></p>
    <section class="owner-panel">
        <h2>{{ $tournament->exchange ?? 'Unknown' }} · {{ $tournament->symbol ?? 'Unknown' }} · {{ $tournament->period }} · {{ $tournament->target }}</h2>
        <p><span class="owner-badge">{{ $tournament->status }}</span> · Tournament #{{ $tournament->id }} · {{ $tournament->reason ?? 'No recorded reason' }}</p>
        <dl class="owner-details">
            <dt>Winning learner</dt><dd>{{ $tournament->leader ?? 'Not selected' }}</dd>
            <dt>Market-only benchmark</dt><dd>{{ $tournament->benchmark ?? 'Unavailable' }}</dd>
            <dt>Created</dt><dd><x-display-time :value="$tournament->created_at"/></dd>
            <dt>{{ $tournament->status === 'active' ? 'Refresh due' : 'Expiration' }}</dt><dd>{{ gmdate('Y-m-d H:i:s', intdiv($tournament->expires_ms, 1000)) }} UTC</dd>
            <dt>Training cutoff</dt><dd>{{ gmdate('Y-m-d H:i:s', intdiv($tournament->cutoff_ms, 1000)) }} UTC</dd>
            <dt>Shadow start</dt><dd>{{ $tournament->shadow_ms ? gmdate('Y-m-d H:i:s', intdiv($tournament->shadow_ms, 1000)).' UTC' : 'Not started' }}</dd>
            <dt>Comparison window</dt><dd>{{ $manifest['days'] ?? 'Unavailable' }} days</dd>
            <dt>Sample SHA-256</dt><dd><code>{{ $tournament->sample }}</code></dd>
        </dl>
    </section>
    <section class="owner-panel">
        <h2>Candidate algorithms and validation</h2>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Candidate</th><th>Stage</th><th>Validation</th><th>Holdout</th><th>Reason</th></tr></thead><tbody>
        @forelse($candidates as $candidate)
            <tr><td>{{ $candidate->name }}</td><td>{{ ['Fold 1', 'Fold 2', 'Fold 3', 'Holdout', 'Completed / skipped'][$candidate->step] ?? 'Unknown' }}</td>
                <td>{{ isset($candidate->metrics['validation']) ? json_encode($candidate->metrics['validation'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</td>
                <td>{{ isset($candidate->metrics['holdout']) ? json_encode(array_diff_key($candidate->metrics['holdout'], ['observations'=>true]), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</td>
                <td>{{ $candidate->metrics['skipped'] ?? '—' }}</td></tr>
        @empty<tr><td colspan="5">No candidates recorded.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <section class="owner-panel">
        <h2>Qualification and prospective evidence</h2>
        <dl class="owner-details">
            <dt>Holdout confirmation</dt><dd>{{ isset($report['confirmation']) ? json_encode($report['confirmation'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</dd>
            <dt>Relative quality</dt><dd>{{ isset($report['relative']) ? json_encode($report['relative'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</dd>
            <dt>Market-only comparison</dt><dd>{{ isset($report['market']) ? json_encode($report['market'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</dd>
            <dt>Prospective shadow</dt><dd>{{ isset($report['prospective']) ? json_encode($report['prospective'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : 'Pending' }}</dd>
        </dl>
        <h3>Recorded predictions</h3>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Mode</th><th>Qualified</th><th>Count</th></tr></thead><tbody>
            @forelse($predictions as $group)
                <tr><td>{{ $group->mode }}</td><td>{{ $group->qualified ? 'Yes' : 'No' }}</td><td>{{ $group->total }}</td></tr>
            @empty<tr><td colspan="3">No prospective predictions recorded yet.</td></tr>@endforelse
        </tbody></table></div>
        <p class="owner-muted">Historical evidence only. This page cannot train, promote or change any trading behavior.</p>
    </section>
</x-owner.layout>
