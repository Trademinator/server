<x-owner.layout title="Same-cohort tournament comparison">
    @include('owner.tournaments.nav',['active'=>'history'])
    <?php $fmt=\App\Domain\Intelligence\OwnerTournamentReport::class; ?>
    <section class="owner-panel">
        <h2>Recorded attempts</h2>
        <div class="owner-grid">
            @foreach($detail['runs'] as $i=>$run)
                <div class="owner-stat"><span>{{ $i===0?'First':'Second' }} attempt</span>
                    <p><strong>{{ $run['market']['exchange'] ?? 'Unknown' }} · {{ $run['market']['symbol'] ?? 'Unknown' }} · {{ $run['market']['period'] ?? 'Unknown' }}</strong></p>
                    <a href="{{ route('owner.tournaments.show', array_filter(['run' => $run['row']->run_id, 'target' => $selectedTarget])) }}"><code>{{ $run['row']->run_id }}</code></a>
                    <p>{{ $run['row']->status }} · {{ $run['manifest']['evaluator_version'] ?? 'Legacy' }}</p>
                    <p><x-display-time :value="$run['row']->created_at" /></p>
                    <small>Cohort <code>{{ $run['row']->cohort_sha256 ?? 'Unavailable' }}</code></small>
                </div>
            @endforeach
        </div>
        @if(!$detail['comparable'])
            <p class="owner-notice owner-warning">These attempts are not comparable. Both must be completed fair runs of the same cohort, target splits, evaluator, frozen parameters, thresholds and runtime. No performance delta or new ranking is shown.</p>
        @else
            <p class="owner-muted">Both recorded candidate evaluation contracts match. The original validation ranking in each report is preserved; no new champion is selected. Incumbents may differ between attempts, so these are candidate-to-candidate comparisons only.</p>
            @foreach($detail['targets'] as $target=>$pair)
                @continue($selectedTarget && $target !== $selectedTarget)
                <h3>{{ ucfirst($target) }} · {{ $target==='action'?'Directional precision':'Macro F1' }}</h3>
                <p>Confirmed leader: {{ $fmt::label($pair['left']['research_leader']) }} → {{ $fmt::label($pair['right']['research_leader']) }}</p>
                <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Algorithm</th><th>First validation rank / score</th><th>Second validation rank / score</th><th>First holdout / coverage</th><th>Second holdout / coverage</th><th>Holdout score difference</th></tr></thead><tbody>
                    @foreach($pair['left']['validation_rank'] as $name)
                        <?php $a=$pair['left']['candidates'][$name];$b=$pair['right']['candidates'][$name];$x=$a['holdout']['score']??null;$y=$b['holdout']['score']??null; ?>
                        <tr><td>{{ $fmt::label($name) }}<small>{{ $a['selected_variant']===$b['selected_variant']?'Same selected variant':'Different selected variants' }}</small></td>
                            <td>{{ $loop->iteration }} / {{ $fmt::percentage($a['validation']['walk_forward_mean']??null) }}</td><td>{{ array_search($name,$pair['right']['validation_rank'],true)+1 }} / {{ $fmt::percentage($b['validation']['walk_forward_mean']??null) }}</td>
                            <td>{{ $fmt::percentage($x) }} / {{ $fmt::percentage($a['holdout']['coverage']??null) }}</td><td>{{ $fmt::percentage($y) }} / {{ $fmt::percentage($b['holdout']['coverage']??null) }}</td>
                            <td>{{ is_numeric($x)&&is_numeric($y)?number_format(($y-$x)*100,2).' pp':'Unavailable' }}</td></tr>
                    @endforeach
                </tbody></table></div>
            @endforeach
        @endif
        <p class="owner-muted">Research only; not production qualification.</p>
    </section>
</x-owner.layout>
