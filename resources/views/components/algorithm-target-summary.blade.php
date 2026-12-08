@props(['report' => null])
@foreach (['outcome', 'action'] as $target)
    @php $diagnostics = \App\View\IntelligencePresentation::diagnostics($report, $target); @endphp
    <div class="algorithm-target-summary">
        <strong>{{ ucfirst($target) }} · {{ $diagnostics['label'] }}</strong>
        @foreach (\App\View\IntelligencePresentation::brief($diagnostics) as $field)
            <small>{{ $field['label'] }}: {{ \App\View\IntelligencePresentation::value($field) }}</small>
        @endforeach
    </div>
@endforeach
