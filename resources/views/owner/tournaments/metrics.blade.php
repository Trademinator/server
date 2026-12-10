<?php $fmt=\App\Domain\Intelligence\OwnerTournamentReport::class; ?>
@if(!empty($metrics['per_class']))
    <div class="owner-scroll"><table class="owner-table"><caption>Per-class holdout / paired label evidence</caption><thead><tr><th>Class</th><th>Actual</th><th>Predicted</th><th>Correct</th><th>Abstained</th><th>Precision</th><th>Recall</th><th>F1</th></tr></thead><tbody>
        @foreach($metrics['per_class'] as $class=>$values)<tr><td>{{ $class }}</td><td>{{ $values['actual'] }}</td><td>{{ $values['predicted'] }}</td><td>{{ $values['correct'] }}</td><td>{{ $values['abstained'] }}</td><td>{{ $fmt::percentage($values['precision']) }}</td><td>{{ $fmt::percentage($values['recall']) }}</td><td>{{ $fmt::percentage($values['f1']) }}</td></tr>@endforeach
    </tbody></table></div>
@endif
@if(!empty($metrics['confusion']))
    <?php $classes=array_keys($metrics['confusion']); ?>
    <div class="owner-scroll"><table class="owner-table"><caption>Confusion matrix — actual rows, supported predicted columns</caption><thead><tr><th>Actual / predicted</th>@foreach($classes as $class)<th>{{ $class }}</th>@endforeach<th>Abstained</th></tr></thead><tbody>
        @foreach($metrics['confusion'] as $class=>$values)<tr><th scope="row">{{ $class }}</th>@foreach($classes as $predicted)<td>{{ $values[$predicted] ?? '—' }}</td>@endforeach<td>{{ $metrics['per_class'][$class]['abstained'] ?? '—' }}</td></tr>@endforeach
    </tbody></table></div>
@endif
@if(!empty($metrics['calibration']))
    <div class="owner-scroll"><table class="owner-table"><caption>Calibration of supported predictions</caption><thead><tr><th>Bin</th><th>Samples</th><th>Mean confidence</th><th>Accuracy</th></tr></thead><tbody>
        @foreach($metrics['calibration'] as $bin=>$values)<tr><td>{{ $bin+1 }}</td><td>{{ $values['samples'] ?? 0 }}</td><td>{{ $fmt::percentage($values['mean_confidence'] ?? null) }}</td><td>{{ $fmt::percentage($values['accuracy'] ?? null) }}</td></tr>@endforeach
    </tbody></table></div>
@endif
