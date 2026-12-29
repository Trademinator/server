<div class="owner-scroll"><table class="owner-table">
    <thead><tr><th>Market / session</th><th>Target / challenger</th><th>Status</th><th>Paired observations</th><th>Labels / paper marks</th></tr></thead>
    <tbody>
        @forelse ($sessions as $session)
            @php
                $s = $session['row']; $m = $session['manifest'];
                $c = $session['counts']; $expected = $m['expected_candles'] ?? null;
                $incomplete = $s->status === 'closed' && $expected !== null && (
                    ($c['fair_shadow_observations']['paired'] ?? 0) !== $expected
                    || ($c['fair_shadow_labels']['scored'] ?? 0) !== $expected
                    || ($c['fair_shadow_paper_bars']['marked'] ?? 0) !== $expected
                );
            @endphp
            <tr><td><strong>{{ $m['exchange'] ?? 'Unknown' }} · {{ $m['symbol'] ?? 'Unknown' }} · {{ $m['period'] ?? 'Unknown' }}</strong>
                <small><a href="{{ route('owner.tournaments.shadow', $s->session_id) }}"><code>{{ $s->session_id }}</code></a></small>
                <small><a href="{{ route('owner.tournaments.show', ['run' => $s->run_id, 'target' => $s->target]) }}">Source tournament</a></small></td>
                <td>{{ ucfirst($s->target) }} · {{ isset($m['algorithm']) ? \App\Domain\Intelligence\OwnerTournamentReport::label($m['algorithm']) : 'Unavailable' }}</td>
                <td><span class="owner-badge">{{ $incomplete ? 'Closed · incomplete' : $s->status }}</span><small>{{ $m === null ? 'Manifest unavailable' : (isset($m['weekly_cycle']) ? 'Saturday review' : 'Research only') }}</small><small><x-display-time :value="$s->updated_at" /></small></td>
                <td>{{ $c['fair_shadow_observations']['paired'] ?? 0 }}/{{ $expected ?? '—' }}
                    <small>{{ $c['fair_shadow_observations']['missed'] ?? 0 }} missed · {{ $c['fair_shadow_observations']['unavailable'] ?? 0 }} unavailable</small></td>
                <td>{{ $c['fair_shadow_labels']['scored'] ?? 0 }} scored · {{ $c['fair_shadow_labels']['invalid'] ?? 0 }} invalid
                    <small>{{ $c['fair_shadow_paper_bars']['marked'] ?? 0 }} recorded paper bars (contiguous prefix verified in detail)</small></td>
            </tr>
        @empty<tr><td colspan="5">No fair shadow sessions match. A confirmed retained fit and a compatible incumbent are required before a session is published.</td></tr>@endforelse
    </tbody>
</table></div>
