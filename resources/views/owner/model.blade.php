<x-owner.layout title="Model validation details">
    <p><a href="{{ route('owner.evaluations.show', $model) }}">View candlestick evaluation and prediction overlays →</a></p>
    <section class="owner-panel"><h2>{{ $report['exchange'] ?? '' }} · {{ $report['symbol'] ?? '' }} · {{ $report['period'] ?? '' }}</h2>
        <dl class="owner-details"><dt>Model UUID</dt><dd><code>{{ $model }}</code></dd><dt>Dataset UUID</dt><dd><code>{{ $report['dataset_id'] ?? 'Unknown' }}</code></dd>
            <dt>Intelligence readiness</dt><dd><x-intelligence-readiness :report="$report" :coingecko="$coingecko" /></dd><dt>Build result</dt><dd>{{ $report['status'] ?? 'Unknown' }} · {{ $report['reason'] ?? 'Unknown' }}</dd><dt>Knowledge rows</dt><dd>{{ isset($report['knowledge_rows']) ? \App\Helpers\Decimal::format($report['knowledge_rows']) : 'Not recorded' }}</dd><dt>Algorithms</dt><dd><x-algorithm-target-summary :report="$report" /></dd><dt>Built at</dt><dd><x-display-time :value="$report['created_at'] ?? null" fallback="Unknown" /></dd>
        </dl>
    </section>
    <section class="owner-panel">
        <h2>Independent Outcome / Action holdout diagnostics</h2>
        @include('owner.partials.action-validation', ['report' => $report])
    </section>
    @foreach (['outcome', 'action'] as $target)
        <section class="owner-panel">
            <h2>{{ \App\View\IntelligencePresentation::targetLabel($report, $target) }} · algorithm diagnostics</h2>
            <x-algorithm-diagnostics :diagnostics="\App\View\IntelligencePresentation::diagnostics($report, $target)" :feature-keys="$report['keys'] ?? []" />
            @php $automatic = $report[$target]['algorithmic'] ?? []; @endphp
            @if (\App\View\IntelligencePresentation::algorithm($report, $target) === 'weighted_knn')
                @php $automatic = array_replace(['selection' => $report[$target === 'outcome' ? 'selection' : 'action_selection'] ?? null, 'holdout' => $report[$target === 'outcome' ? 'holdout' : 'action_holdout'] ?? null], $automatic); @endphp
            @endif
            @if (isset($automatic['selection']) || isset($automatic['holdout']))
                <details><summary>Raw recorded selection / holdout</summary><pre>{{ json_encode(array_intersect_key($automatic, array_flip(['selection', 'holdout'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></details>
            @endif
        </section>
    @endforeach
    @foreach(['patterns' => 'Pattern intelligence', 'lead_lag' => 'Cross-exchange lead / lag', 'human_guidance' => 'Human Outcome Training source', 'candle_guidance' => 'Human Action Training source'] as $key => $label)
        <section class="owner-panel"><h2>{{ $label }}</h2><pre>{{ json_encode($report[$key] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></section>
    @endforeach
</x-owner.layout>
