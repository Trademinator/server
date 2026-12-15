<?php $dailyProfit = isset($task['profit_rank']); $fmt = \App\Domain\Intelligence\OwnerTournamentReport::class; ?>
<section class="owner-panel" id="{{ $target }}">
    <h2>{{ ucfirst($target) }} leaderboard · {{ $target === 'outcome' ? 'Macro F1' : (isset($task['balance_policy']) ? 'Realized profit' : 'Directional BUY/SELL precision') }}</h2>
    <div class="owner-grid">
        <div class="owner-stat"><span>{{ $dailyProfit ? 'Validation precision leader' : 'Validation-selected leader' }}</span><strong>{{ $task['validation_leader'] === null ? 'None' : $fmt::label($task['validation_leader']) }}</strong></div>
        <div class="owner-stat"><span>{{ $dailyProfit ? 'Confirmed 30-day profit winner' : 'Holdout-confirmed research leader' }}</span><strong>{{ $fmt::label($task['research_leader']) }}</strong></div>
        <div class="owner-stat"><span>Evaluation</span><strong>{{ $task['complete_evaluation'] ? 'Complete' : 'Incomplete' }}</strong><span>Production promotion: not authorized</span></div>
    </div>
    @include('owner.tournaments.shadow-requirement',['requirement'=>$requirements[$target] ?? null])
    <p class="owner-muted">Current shadow requirement is advisory only. It does not qualify a newly fitted artifact or change the historical tournament ranking.</p>
    @if(isset($task['balance_policy']))
        @include('owner.tournaments.balances')
    @endif
    @if($task['research_leader'] === null && empty($task['balance_tie']) && ($task['balance_policy']['status'] ?? 'ready') === 'ready')
        @if ($dailyProfit)
            <p class="owner-notice owner-warning">{{ ! $task['complete_evaluation'] ? 'The daily evaluation is incomplete.' : ($task['profit_leader'] === null ? 'No qualified learner has a verified winning balance.' : 'The profit leader failed its final quality checks. The incumbent stays in place.') }}</p>
        @else
        <p class="owner-notice owner-warning">{{ !$task['complete_evaluation'] ? 'Incomplete validation or holdouts: no champion.' : ($task['validation_leader'] === null ? 'No candidate satisfied the validation selection requirements.' : 'The preselected validation leader failed final holdout confirmation. No holdout-based fallback is permitted.') }}</p>
        @endif
    @endif
    @if ($dailyProfit)
        <h3>Validation and final quality checks</h3>
        <p class="owner-muted">The table below shows prediction quality in validation order. The profit table above determines the challenger.</p>
    @else
    <p class="owner-muted">Rank order is the persisted validation ranking, never sorted by holdout results. A candidate can pass its own gates without becoming the research leader. Abstentions remain in recall denominators; unavailable metrics are not zero.</p>
    @endif
    <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Validation rank / learner</th><th>Validation score / coverage</th><th>Holdout score / coverage</th><th>Directional evidence / calibration</th><th>Research gates / retained fit</th></tr></thead><tbody>
    @foreach($task['validation_rank'] as $name)
        @php
            $c = $task['candidates'][$name]; $v = $c['validation']; $h = $c['holdout'];
            $pointer = $h['evaluated_fit'] ?? []; $stored = $fits[$pointer['step_id'] ?? ''] ?? null;
            $matched = $stored !== null && hash_equals($stored->artifact_sha256, $pointer['sha256'] ?? '');
        @endphp
        <tr><td>{{ $loop->iteration }} · <strong>{{ $fmt::label($name) }}</strong>
            @if($task['research_leader']===$name)<small>Confirmed research leader</small>@elseif($task['validation_leader']===$name)<small>Validation leader only</small>@endif
            <small>Variant <code>{{ $c['selected_variant'] }}</code></small></td>
            <td>{{ $fmt::percentage($v['walk_forward_mean'] ?? null) }} / {{ $fmt::percentage($v['walk_forward_coverage'] ?? null) }}<small>Worst fold {{ $fmt::percentage($v['walk_forward_min'] ?? null) }} · baseline {{ $fmt::percentage($v['walk_forward_baseline'] ?? null) }}</small></td>
            <td>{{ $fmt::percentage($h['score'] ?? null) }} / {{ $fmt::percentage($h['coverage'] ?? null) }}<small>{{ $h['supported'] ?? '—' }} supported / {{ $h['evaluated'] ?? '—' }} evaluated · {{ $h['abstained'] ?? '—' }} abstained</small><small>{{ $h['status'] ?? 'Unavailable' }} · {{ $fmt::reason($h['reason'] ?? null) }}</small></td>
            <td>@if($target==='action')<small>Holdout F1 {{ $fmt::percentage($h['macro_f1'] ?? null) }}</small>{{ $h['directional_correct'] ?? '—' }}/{{ $h['directional_predictions'] ?? '—' }} correct calls<small>Wilson lower {{ $fmt::percentage($h['directional_wilson_lower_95'] ?? null) }} · recall {{ $fmt::percentage($h['directional_recall'] ?? null) }}</small>@endif
                <small>Validation ECE {{ $fmt::percentage($v['calibration_error'] ?? null) }} · Holdout ECE {{ $fmt::percentage($h['calibration_error'] ?? null) }}</small></td>
            <td>{{ ($c['eligible'] ?? false) ? 'Individual gates passed' : 'Not qualified' }}
                <small>Validation: {{ implode(', ', array_map($fmt::reason(...), $v['failed_gates'] ?? [])) ?: 'No failed gates' }}</small>
                <small>Holdout: {{ implode(', ', array_map($fmt::reason(...), $c['holdout_failed_gates'] ?? [])) ?: 'No failed gates' }}</small>
                <small>{{ $pointer === [] ? 'No retained fit' : ($matched ? 'Fit pointer matches stored digest' : 'Fit pointer missing or mismatched') }}</small>
                @if($task['research_leader']===$name && $matched && !$cohortError)<small>Retained research fit — publication checks required if replacement is proposed</small>@endif
            </td></tr>
    @endforeach
    </tbody></table></div>
    @if(isset($task['relative_holdout']))
        <h3>Relative holdout confirmation</h3>
        @include('owner.tournaments.relative-quality',['quality'=>$task['relative_holdout'],'note'=>'The validation-selected leader must equal or exceed the strongest measurable other learner on the same holdout. No minimum primary score or mandatory improvement margin applies. The holdout cannot select a replacement.'])
    @elseif(isset($task['balance_policy']))
        <p class="owner-muted">Macro F1 and directional precision provide qualification evidence. Holdout coverage, calibration and directional evidence must pass before confirmation.</p>
    @else
        <p class="owner-muted">Historical fixed-score research policy. This saved attempt is not recalculated under the new relative policy.</p>
    @endif
    <h3>Frozen research thresholds</h3>
    <dl class="owner-details">
    @foreach(\App\Domain\Intelligence\ResearchAlgorithmParameters::thresholdDiagnostics($manifest['thresholds'][$target] ?? []) as $key=>$threshold)
        <dt>{{ $threshold['label'] }}</dt><dd>{{ $threshold['format'] === 'percent' ? $fmt::percentage($threshold['value']) : $fmt::value($threshold['value']) }}</dd>
    @endforeach
    </dl>
    <h3>Candidate parameters and fold evidence</h3>
    @foreach($task['validation_rank'] as $name)
        <?php $candidate=$task['candidates'][$name]; ?>
        <details class="owner-tournament-details"><summary>{{ $fmt::label($name) }} · {{ count($candidate['variants'] ?? []) }} variants</summary>
            @foreach($candidate['validation_rank'] ?? array_keys($candidate['variants'] ?? []) as $variant)
                @php
                    $v=$candidate['variants'][$variant]; $plan=$manifest['candidates'][$target][$name][$variant] ?? [];
                    $selected=$variant===$candidate['selected_variant'];
                    $params=$plan['splits'][$task['holdout_split_sha256']]['parameters'] ?? [];
                @endphp
                <h3>{{ $selected ? 'Selected variant' : 'Explored variant' }} · <code>{{ substr($variant,0,12) }}</code></h3>
                <p class="owner-muted">Full variant digest <code>{{ $variant }}</code> · policy {{ $plan['policy'] ?? 'Unrecorded' }}</p>
                <dl class="owner-details">
                    @foreach($params as $key=>$param)<dt>{{ $param['label'] ?? $key }}</dt><dd>{{ $fmt::value($param['value'] ?? null) }} · {{ $param['mode'] ?? 'recorded' }}</dd>@endforeach
                </dl>
                <p class="owner-muted">Parameters above are the frozen holdout configuration for this variant. Unselected variants were not evaluated on holdout.</p>
                @if(isset($v['validation']['balance']['realized_profit']))
                    <p>Realized profit {{ \App\Helpers\Decimal::format($v['validation']['balance']['realized_profit'], 6) }} {{ $task['balance_policy']['quote_asset'] }} · {{ \App\Helpers\Decimal::format($v['validation']['balance']['base'], 8) }} {{ $task['balance_policy']['base_asset'] }} held</p>
                @endif
                <p>Validation: {{ $fmt::percentage($v['validation']['walk_forward_mean'] ?? null) }} · {{ ($v['validation']['validation_eligible'] ?? false) ? 'Eligible' : 'Not eligible' }} · {{ implode(', ', array_map($fmt::reason(...),$v['validation']['failed_gates'] ?? [])) ?: 'No failed gates' }}</p>
                <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Fold</th><th>Result</th><th>Score / coverage</th><th>Evaluated / abstained</th><th>Fit / prediction ms</th><th>Peak MiB / seed</th><th>Parameters</th></tr></thead><tbody>
                    @foreach($v['folds'] ?? [] as $fold)
                        <tr><td>{{ $loop->iteration }}<small><code>{{ $fold['split_sha256'] ?? '—' }}</code></small></td><td>{{ $fold['status'] ?? 'Unavailable' }}<small>{{ $fmt::reason($fold['reason'] ?? null) }}</small></td>
                            <td>{{ $fmt::percentage($fold['score'] ?? null) }} / {{ $fmt::percentage($fold['coverage'] ?? null) }}</td><td>{{ $fold['evaluated'] ?? '—' }} / {{ $fold['abstained'] ?? '—' }}</td><td>{{ $fold['fit_ms'] ?? '—' }} / {{ $fold['prediction_ms'] ?? '—' }}</td><td>{{ $fold['peak_memory_mb'] ?? '—' }} / {{ $fold['seed'] ?? '—' }}</td>
                            <td><details><summary>Effective values</summary>@foreach($fold['parameters'] ?? [] as $k=>$p)<small>{{ $p['label'] ?? $k }}: {{ $fmt::value($p['value'] ?? null) }}</small>@endforeach</details></td></tr>
                    @endforeach
                </tbody></table></div>
            @endforeach
            <?php $holdout=$candidate['holdout']; ?>
            <h3>Selected holdout evidence</h3>
            <p>Fit {{ $holdout['fit_ms'] ?? '—' }} ms · prediction {{ $holdout['prediction_ms'] ?? '—' }} ms · subprocess peak {{ $holdout['peak_memory_mb'] ?? '—' }} MiB · seed {{ $holdout['seed'] ?? '—' }}</p>
            <p class="owner-muted">Observation digest: <code>{{ $holdout['observations_sha256'] ?? 'Unavailable' }}</code></p>
            @if(isset($holdout['evaluated_fit']))
                <p class="owner-muted">Retained fit digest: <code>{{ $holdout['evaluated_fit']['sha256'] }}</code> · step <code>{{ $holdout['evaluated_fit']['step_id'] }}</code> · training digest <code>{{ $holdout['evaluated_fit']['training_sha256'] ?? '—' }}</code></p>
            @endif
            @include('owner.tournaments.metrics',['metrics'=>$holdout,'target'=>$target])
        </details>
    @endforeach
    <h3>Pinned incumbent · identical historical holdout</h3>
    <?php $inc=$task['incumbent_holdout'] ?? []; ?>
    <p>{{ $inc['status'] ?? 'Unavailable' }} · {{ $fmt::reason($inc['reason'] ?? null) }} · model <code>{{ $inc['model_id'] ?? 'Unavailable' }}</code></p>
    <p>Score {{ $fmt::percentage($inc['score'] ?? null) }} · coverage {{ $fmt::percentage($inc['coverage'] ?? null) }} · evaluated {{ $inc['evaluated'] ?? '—' }}</p>
    <?php $comparison=$task['incumbent_comparison'] ?? []; ?>
    @if(($comparison['status'] ?? null)==='comparable_research_only')
        <p>Challenger minus incumbent: score {{ $fmt::percentage($comparison['score_delta'] ?? null) }} · coverage {{ $fmt::percentage($comparison['coverage_delta'] ?? null) }} (percentage-point differences).</p>
        @include('owner.tournaments.relative-quality',['quality'=>$comparison['relative_quality'] ?? null,'note'=>'This comparison uses historical predictions. Prospective qualification and the other production checks still apply.'])
        <dl class="owner-details">@foreach($comparison['paired_counts'] ?? [] as $key=>$value)<dt>{{ str_replace('_',' ',$key) }}</dt><dd>{{ $value }}</dd>@endforeach</dl>
    @else<p class="owner-muted">No comparable incumbent evidence: {{ $fmt::reason($comparison['reason'] ?? null) }}</p>@endif
    <p class="owner-muted">Artifact metadata is not an artifact-byte verification or a current compatibility check. Publication performs those checks separately. Historical comparisons are automatic target evidence, not fused live signals or investment returns.</p>
</section>
