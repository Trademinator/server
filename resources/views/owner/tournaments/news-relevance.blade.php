<x-owner.layout title="News Relevance tournament">
    <p class="owner-actions"><a href="{{ route('owner.tournaments.index') }}">← Dashboard</a><a href="{{ route('owner.tournaments.category', 'news-relevance') }}">← News Relevance</a></p>
    <section class="owner-panel">
        <h2>News Relevance · {{ $language }} · {{ $scope }}</h2>
        <p class="owner-muted">Last classifier-selection evaluation. This process keeps its latest evaluation summary and promoted model, not a complete immutable run history.</p>
        <dl class="owner-details">
            <dt>Winning algorithm</dt><dd>{{ $evaluation['winner'] ?? $model['winner'] ?? 'No qualified model' }}</dd>
            <dt>Training rows</dt><dd>{{ $evaluation['rows'] ?? $model['rows'] ?? 'Unavailable' }}</dd>
            <dt>Validation rows</dt><dd>{{ $evaluation['held'] ?? $model['held'] ?? 'Unavailable' }}</dd>
            <dt>Selected F1</dt><dd>{{ isset($evaluation['f1']) ? number_format($evaluation['f1'] * 100, 2).'%' : 'Unavailable' }}</dd>
            <dt>Promoted model</dt><dd>{{ $trained ? 'Stored' : 'No model promoted' }}</dd>
            <dt>Last promotion</dt><dd>{{ $trained ? $trained->updated_at : '—' }}</dd>
        </dl>
    </section>
    <section class="owner-panel">
        <h2>Candidate validation results</h2>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Algorithm</th><th>Precision</th><th>Recall</th><th>F1</th><th>Confusion / error</th></tr></thead><tbody>
        @forelse(($evaluation['candidates'] ?? $model['candidates'] ?? []) as $name => $candidate)
            <tr><td><strong>{{ str_replace('_',' ',ucwords($name,'_')) }}</strong> @if($name===($evaluation['winner']??$model['winner']??null))<small>Selected winner</small>@endif</td>
                <td>{{ isset($candidate['precision']) ? number_format(100*$candidate['precision'], 2).'%' : '—' }}</td>
                <td>{{ isset($candidate['recall']) ? number_format(100*$candidate['recall'], 2).'%' : '—' }}</td>
                <td>{{ isset($candidate['f1']) ? number_format(100*$candidate['f1'], 2).'%' : '—' }}</td>
                <td>@if(isset($candidate['error']))Evaluation failed@else TP {{ $candidate['tp']??'—' }} · FP {{ $candidate['fp']??'—' }} · FN {{ $candidate['fn']??'—' }} · TN {{ $candidate['tn']??'—' }}@endif</td></tr>
        @empty<tr><td colspan="5">No candidate evaluation evidence recorded.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</x-owner.layout>
