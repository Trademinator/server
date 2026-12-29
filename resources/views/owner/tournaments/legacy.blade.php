<x-owner.layout title="Legacy tournament report">
    @include('owner.tournaments.nav', ['active' => 'legacy'])
    <section class="owner-panel">
        <p class="owner-notice owner-warning">Legacy compatibility projection. This report is not an immutable fair comparison and cannot establish shadow qualification or promotion.</p>
        <?php $report = $detail['report']; ?>
        <h2>{{ $report['exchange'] ?? 'Unknown' }} · {{ $report['symbol'] ?? 'Unknown' }} · {{ $report['period'] ?? 'Unknown' }}</h2>
        <p>Dataset: <code>{{ $detail['row']->dataset_id }}</code> · Updated <x-display-time :value="$detail['row']->updated_at" /></p>
        @if (isset($report['run_id']) && \Illuminate\Support\Str::isUuid($report['run_id']))
            <p><a href="{{ route('owner.tournaments.show', array_filter(['run' => $report['run_id'], 'target' => $selectedTarget])) }}">Open recorded immutable attempt (if retained)</a></p>
        @endif
        @if ($report === null)<p>Legacy report unavailable or oversized.</p>@else
            @include('owner.tournaments.legacy-metrics', ['report' => $report])
        @endif
    </section>
    <section class="owner-panel">
        <h2>Legacy shadow models</h2>
        <p class="owner-muted">Up to 50 recorded legacy models for this dataset. Unpaired historical predictions and scores are not prospective qualification or paper-trading evidence.</p>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Target / learner</th><th>Published</th><th>Predictions / supported</th><th>Scored / correct</th><th>Artifact digest</th></tr></thead><tbody>
            @forelse(collect($detail['shadows'])->filter(fn ($entry) => !$selectedTarget || $entry['model']->task === $selectedTarget) as $entry)
                <?php $model=$entry['model'];$counts=$entry['counts']; ?>
                <tr><td>{{ $model->task }} · {{ $model->algorithm }}<small>{{ $model->version }} · <code>{{ $model->shadow_model_id }}</code></small></td><td><x-display-time :value="$model->published_at_ms" unit="milliseconds" /></td><td>{{ $counts->predictions ?? 0 }} / {{ $counts->supported ?? 0 }}</td><td>{{ $counts->scored ?? 0 }} / {{ $counts->correct ?? 0 }}</td><td><code>{{ $model->sha256 }}</code></td></tr>
            @empty<tr><td colspan="5">No legacy shadow models for this dataset.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</x-owner.layout>
