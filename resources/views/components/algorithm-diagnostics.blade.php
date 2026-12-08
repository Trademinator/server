@props(['diagnostics', 'featureKeys' => [], 'validation' => true, 'statistics' => true])
@php
    $format = \App\View\IntelligencePresentation::value(...);
    $optimization = $diagnostics['optimization'] ?? [];
    $assessment = $diagnostics['validation'] ?? [];
@endphp
<div {{ $attributes->class(['algorithm-diagnostics']) }}>
    @if (($diagnostics['source'] ?? null) !== 'recorded')
        <p class="algorithm-diagnostics-note">Historical or incomplete metadata. Unrecorded values are not estimated.</p>
    @endif
    <h4>Parameters</h4>
    @if (!empty($diagnostics['parameters']))
        <dl class="algorithm-diagnostics-grid">
            @foreach ($diagnostics['parameters'] as $key => $parameter)
                <div>
                    <dt>{{ $parameter['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt>
                    <dd>{{ $format($parameter, $featureKeys) }}
                        @if (!empty($parameter['mode']))<small>{{ ucfirst($parameter['mode']) }}</small>@endif
                        @php $range = $optimization['ranges'][$key] ?? []; @endphp
                        @if (isset($range['min'], $range['max']))
                            <small>Search range: {{ $range['min'] }}–{{ $range['max'] }}@if(isset($range['step'])) · step {{ $range['step'] }}@endif</small>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @else
        <p>Parameters were not recorded.</p>
    @endif
    @if (!empty($optimization['strategy']))
        <p class="algorithm-diagnostics-note">Optimization: {{ ucfirst(str_replace('_', ' ', $optimization['strategy'])) }}.
            @if(isset($optimization['candidates_evaluated'])) {{ $optimization['candidates_evaluated'] }} candidates evaluated.@endif
            @if(isset($optimization['folds'])) {{ $optimization['folds'] }} chronological folds.@endif
        </p>
    @endif
    @if ($statistics && !empty($diagnostics['statistics']))
        <h4>Model statistics</h4>
        <dl class="algorithm-diagnostics-grid">
            @foreach ($diagnostics['statistics'] as $key => $field)
                <div><dt>{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt><dd>{{ $format($field, $featureKeys) }}</dd></div>
            @endforeach
        </dl>
    @endif
    @if ($validation)
        @if (!empty($assessment['metrics']))
            <h4>Validation metrics</h4>
            <dl class="algorithm-diagnostics-grid">
                @foreach ($assessment['metrics'] as $key => $field)
                    <div><dt>{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt><dd>{{ $format($field, $featureKeys) }}</dd></div>
                @endforeach
            </dl>
        @endif
        @if (!empty($assessment['gates']))
            <p><strong>Holdout gates:</strong> @foreach($assessment['gates'] as $gate => $passed)<span>{{ ucfirst(str_replace('_', ' ', $gate)) }}: {{ $passed ? 'Passed' : 'Failed' }}</span>@if(!$loop->last) · @endif @endforeach</p>
        @endif
        @if (!empty($assessment['thresholds']) || !empty($assessment['qualification']['thresholds']))
            <details>
                <summary>Validation requirements</summary>
                <dl class="algorithm-diagnostics-grid">
                    @foreach (($assessment['thresholds'] ?? $assessment['qualification']['thresholds']) as $key => $field)
                        <div><dt>{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt><dd>{{ $format($field) }}</dd></div>
                    @endforeach
                </dl>
            </details>
        @endif
        @if (!empty($assessment['qualification']['metrics']))
            <h4>Walk-forward qualification</h4>
            <dl class="algorithm-diagnostics-grid">
                @foreach ($assessment['qualification']['metrics'] as $key => $field)
                    <div><dt>{{ $field['label'] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt><dd>{{ $format($field) }}</dd></div>
                @endforeach
            </dl>
        @endif
        @if (!empty($assessment['reason']))
            <p class="algorithm-diagnostics-note">{{ ucfirst(str_replace('_', ' ', $assessment['reason'])) }}</p>
        @endif
    @endif
</div>
