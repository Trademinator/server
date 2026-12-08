@props(['signal', 'report' => null, 'compact' => false, 'showThresholds' => false])
@foreach (['outcome', 'action'] as $target)
    @php $evidence = \App\View\IntelligencePresentation::prediction($signal, $target, $report); @endphp
    @if ($evidence['component'] !== null || $evidence['metrics'] !== [])
        <div class="algorithm-prediction-evidence">
            <strong>{{ ucfirst($target) }} · {{ $evidence['label'] }}</strong>
            @if (!$compact)<small>{{ $evidence['source'] }}</small>@endif
            @foreach ($evidence['metrics'] as $metric)
                @if (!$compact || ($metric['label'] ?? null) !== 'Confidence')
                    <span>{{ $metric['label'] }}: {{ \App\View\IntelligencePresentation::value($metric) }}</span>
                @endif
            @endforeach
            @if ($showThresholds && $report && $evidence['automatic_only'] && $evidence['algorithm'] === 'weighted_knn')
                @php $parameters = \App\View\IntelligencePresentation::diagnostics($report, $target)['parameters']; @endphp
                @foreach (['effective_neighbors' => 'min_effective_neighbors', 'confidence' => 'min_confidence'] as $key => $parameter)
                    @php
                        $actual = $evidence['metrics'][$key]['value'] ?? null;
                        $required = $parameters[$parameter]['value'] ?? null;
                        $isPercent = $key === 'confidence';
                    @endphp
                    @if (is_numeric($actual) && is_numeric($required) && $required > 0)
                        <x-intelligence-progress :label="ucfirst($target).' · '.$parameters[$parameter]['label']" :value="$actual * ($isPercent ? 100 : 1)" :target="$required * ($isPercent ? 100 : 1)" :decimals="1" :suffix="$isPercent ? '%' : ''" />
                    @endif
                @endforeach
            @endif
        </div>
    @endif
@endforeach
