<?php $fmt = \App\Domain\Intelligence\OwnerTournamentReport::class; ?>
<p>Recorded evaluator: {{ $report['version'] ?? 'Unrecorded' }}</p>
@foreach (!empty($selectedTarget) ? [$selectedTarget] : ['outcome','action'] as $target)
    <?php $task = $report['tasks'][$target] ?? []; ?>
    <h3>{{ ucfirst($target) }} · historical metrics only</h3>
    <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Algorithm</th><th>Recorded validation</th><th>Recorded holdout</th><th>Coverage</th><th>Recorded reasons</th></tr></thead><tbody>
        @forelse (is_array($task['candidates'] ?? null) ? $task['candidates'] : [] as $name => $candidate)
            @continue(!is_array($candidate))
            <tr><td>{{ $fmt::label((string)$name) }}</td><td>{{ $fmt::percentage($candidate['walk_forward_mean'] ?? null) }}</td>
                <td>{{ $fmt::percentage($candidate['score'] ?? null) }}</td><td>{{ $fmt::percentage($candidate['coverage'] ?? null) }}</td>
                <td>{{ implode(', ', array_map($fmt::reason(...), is_array($candidate['failed_gates'] ?? null) ? $candidate['failed_gates'] : [])) ?: '—' }}</td></tr>
        @empty<tr><td colspan="5">No recorded candidate metrics.</td></tr>@endforelse
    </tbody></table></div>
@endforeach
