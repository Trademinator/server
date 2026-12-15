@php
    $outcomeAutomatic = $report['outcome']['algorithmic'] ?? [];
    $outcomeHoldout = $outcomeAutomatic['holdout'] ?? [];
    $actionSources = [
        'Algorithmic '.\App\View\IntelligencePresentation::targetLabel($report, 'action') => $report['action']['algorithmic'] ?? [],
        'Human Action source' => $report['action']['human'] ?? [],
    ];
@endphp
<p class="owner-muted">Action validation determines trading readiness. Outcome validation qualifies an informational forecast independently. The following are retrospective, finalized-label holdouts; they do not measure live profitability. A supported HOLD differs from an abstention.</p>
<div class="owner-scroll">
    <table class="owner-table">
        <thead><tr><th scope="col">Outcome source</th><th scope="col">Status</th><th scope="col">Five-class F1</th><th scope="col">Coverage</th><th scope="col">Failed gates</th></tr></thead>
        <tbody>
            <tr>
                <th scope="row">Algorithmic {{ \App\View\IntelligencePresentation::targetLabel($report, 'outcome') }}</th>
                <td>{{ $outcomeAutomatic['reason'] ?? $outcomeAutomatic['status'] ?? 'Unavailable' }}</td>
                <td>{{ isset($outcomeHoldout['macro_f1']) ? \App\Helpers\Decimal::format($outcomeHoldout['macro_f1'] * 100, 2).'%' : '—' }}</td>
                <td>{{ isset($outcomeHoldout['coverage']) ? \App\Helpers\Decimal::format($outcomeHoldout['coverage'] * 100, 2).'%' : '—' }}</td>
                <td>{{ implode(', ', $outcomeHoldout['failed_gates'] ?? []) ?: 'None reported' }}</td>
            </tr>
            <tr>
                <th scope="row">Human Outcome source</th>
                <td>{{ $report['outcome']['human']['status'] ?? 'Unavailable' }}</td>
                <td colspan="3">Independent human assessment source</td>
            </tr>
        </tbody>
    </table>
</div>
@foreach ($actionSources as $sourceName => $source)
    @php($holdout = $source['holdout'] ?? [])
    <h3>{{ $sourceName }}</h3>
    @if (!$loop->last && \App\View\IntelligencePresentation::algorithm($report, 'action') !== 'weighted_knn')
        <x-algorithm-diagnostics :diagnostics="\App\View\IntelligencePresentation::diagnostics($report, 'action')" :feature-keys="$report['keys'] ?? []" />
    @elseif (empty($holdout))
        <p>Holdout evidence was not recorded.</p>
    @else
    <div class="owner-scroll">
        <table class="owner-table">
            <tbody>
                <tr><th scope="row">Readiness / reason</th><td>{{ $source['reason'] ?? $source['status'] ?? 'Unavailable' }} · {{ $holdout['validation_status'] ?? 'No holdout' }}</td></tr>
                <tr><th scope="row">Historical evidence</th><td>{{ isset($holdout['evaluated']) ? \App\Helpers\Decimal::format($holdout['evaluated']) : '—' }} evaluated · {{ isset($holdout['directional_opportunities']) ? \App\Helpers\Decimal::format($holdout['directional_opportunities']) : '—' }} BUY/SELL opportunities · {{ isset($holdout['directional']) ? \App\Helpers\Decimal::format($holdout['directional']) : '—' }} supported directional predictions</td></tr>
                <tr><th scope="row">Supported HOLD versus abstention</th><td>{{ isset($holdout['supported_holds']) ? \App\Helpers\Decimal::format($holdout['supported_holds']) : '—' }} supported HOLD ({{ isset($holdout['correct_holds']) ? \App\Helpers\Decimal::format($holdout['correct_holds']) : '—' }} correct) · {{ isset($holdout['abstained']) ? \App\Helpers\Decimal::format($holdout['abstained']) : '—' }} abstentions</td></tr>
                <tr><th scope="row">Natural BUY / HOLD / SELL labels</th><td>BUY {{ isset($holdout['natural_class_counts']['buy']) ? \App\Helpers\Decimal::format($holdout['natural_class_counts']['buy']) : '—' }} · HOLD {{ isset($holdout['natural_class_counts']['hodl']) ? \App\Helpers\Decimal::format($holdout['natural_class_counts']['hodl']) : '—' }} · SELL {{ isset($holdout['natural_class_counts']['sell']) ? \App\Helpers\Decimal::format($holdout['natural_class_counts']['sell']) : '—' }}</td></tr>
                <tr><th scope="row">Directional precision</th><td>{{ isset($holdout['semantic_precision']) || isset($holdout['directional_annotation_agreement']) ? \App\Helpers\Decimal::format(($holdout['semantic_precision'] ?? $holdout['directional_annotation_agreement']) * 100, 2).'%' : '—' }} · Wilson 95% lower {{ isset($holdout['directional_wilson_95']['lower']) ? \App\Helpers\Decimal::format($holdout['directional_wilson_95']['lower'] * 100, 2).'%' : '—' }}</td></tr>
                <tr><th scope="row">Directional disagreements</th><td>Opposite actions {{ isset($holdout['opposite_action_predictions']) ? \App\Helpers\Decimal::format($holdout['opposite_action_predictions']) : '—' }} · BUY/SELL on HOLD {{ isset($holdout['directional_predictions_on_hold']) ? \App\Helpers\Decimal::format($holdout['directional_predictions_on_hold']) : '—' }}</td></tr>
                <tr><th scope="row">Failed gates</th><td>{{ implode(', ', $holdout['failed_gates'] ?? []) ?: 'None reported' }}</td></tr>
            </tbody>
        </table>
        @if (! empty($holdout['by_action']))
            <table class="owner-table">
                <thead><tr><th scope="col">Action</th><th scope="col">Predicted</th><th scope="col">Correct</th><th scope="col">Precision</th><th scope="col">Recall</th><th scope="col">False positives</th><th scope="col">Wilson 95% lower</th></tr></thead>
                <tbody>
                    @foreach (['buy' => 'BUY', 'sell' => 'SELL'] as $action => $label)
                        @php($metrics = $holdout['by_action'][$action] ?? [])
                        <tr>
                            <th scope="row">{{ $label }}</th>
                            <td>{{ isset($metrics['predicted']) ? \App\Helpers\Decimal::format($metrics['predicted']) : '—' }}</td>
                            <td>{{ isset($metrics['correct']) ? \App\Helpers\Decimal::format($metrics['correct']) : '—' }}</td>
                            <td>{{ isset($metrics['precision']) ? \App\Helpers\Decimal::format($metrics['precision'] * 100, 2).'%' : '—' }}</td>
                            <td>{{ isset($metrics['recall']) ? \App\Helpers\Decimal::format($metrics['recall'] * 100, 2).'%' : '—' }}</td>
                            <td>{{ isset($metrics['false_positives']) ? \App\Helpers\Decimal::format($metrics['false_positives']) : '—' }}</td>
                            <td>{{ isset($metrics['precision_wilson_95']['lower']) ? \App\Helpers\Decimal::format($metrics['precision_wilson_95']['lower'] * 100, 2).'%' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    @endif
@endforeach
