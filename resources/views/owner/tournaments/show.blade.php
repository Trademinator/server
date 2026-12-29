<x-owner.layout :title="$selectedTarget ? 'Market '.ucfirst($selectedTarget).' tournament run details' : 'Tournament run details'">
    @include('owner.tournaments.nav', ['active' => 'history'])
    @php
        $fmt = \App\Domain\Intelligence\OwnerTournamentReport::class;
        $row = $detail['row']; $m = $detail['manifest']; $report = $detail['report'];
        $market = $detail['market'];
    @endphp
    <section class="owner-panel">
        <h2>{{ $market['exchange'] ?? 'Unknown' }} · {{ $market['symbol'] ?? 'Unknown' }} · {{ $market['period'] ?? 'Unknown' }}</h2>
        <p><span class="owner-badge">{{ $row->status }}</span> {{ $detail['integrity'] }} · historical evaluation</p>
        <p class="owner-actions"><a href="{{ route('owner.tournaments.category',['category'=>'market-'.($selectedTarget ?? 'action'),'scope'=>'history','market_key'=>$row->market_key]) }}">Market history</a>
            @if($row->cohort_sha256)<a href="{{ route('owner.tournaments.category',['category'=>'market-'.($selectedTarget ?? 'action'),'scope'=>'history','cohort_sha256'=>$row->cohort_sha256]) }}">Compare same-cohort history</a>@endif
            <a href="{{ request()->fullUrl() }}">Refresh full report</a></p>
        <dl class="owner-details">
            <dt>Run UUID</dt><dd><code>{{ $row->run_id }}</code></dd>
            <dt>Dataset</dt><dd><code>{{ $row->dataset_id }}</code></dd>
            <dt>Frozen cohort</dt><dd><code>{{ $row->cohort_sha256 ?? 'Unavailable' }}</code></dd>
            <dt>Evaluator / metrics</dt><dd>{{ $m['evaluator_version'] ?? 'Legacy snapshot' }} / {{ $m['metrics_version'] ?? 'Unrecorded' }}</dd>
            <dt>Execution / runtime</dt><dd>{{ $m['execution_mode'] ?? 'Unrecorded' }} · {{ $fmt::value($m['runtime'] ?? $m['rubix_version'] ?? null) }}</dd>
            <dt>Created / finished</dt><dd><x-display-time :value="$row->created_at" /> → <x-display-time :value="$row->finished_at" /></dd>
            <dt>Run manifest SHA-256</dt><dd><code>{{ $row->manifest_sha256 }}</code></dd>
            <dt>Report SHA-256</dt><dd><code>{{ $row->report_sha256 ?? 'Not finalized' }}</code></dd>
            <dt>Source rows / sample SHA-256</dt><dd><code>{{ $m['source_rows_sha256'] ?? 'Unavailable' }}</code><br><code>{{ $m['sample_sha256'] ?? 'Unavailable' }}</code></dd>
            <dt>Selection policy</dt><dd>{{ $m['selection_policy'] ?? 'Legacy policy' }}</dd>
            <dt>Qualification</dt><dd>The tournament identifies a challenger. @if($selectedTarget !== 'outcome')<a href="{{ route('owner.tournaments.category', ['category' => 'market-action', 'scope' => 'weekly', 'q' => $row->run_id]) }}">View weekly decisions</a>@endif</dd>
            @if($row->failure)<dt>Run failure</dt><dd>{{ $fmt::reason($row->failure) }}</dd>@endif
        </dl>
    </section>
    @if ($progress !== null)
        <section class="owner-panel" id="progress" @if($row->status === 'running') data-tournament-progress="{{ route('owner.tournaments.progress',$row->run_id) }}" @endif>
            <h2>Distributed progress</h2>
            @if($selectedTarget)<p class="owner-muted">Execution progress and worker participation refer to the shared research run; evaluation steps below are limited to {{ ucfirst($selectedTarget) }}.</p>@endif
            <p><strong data-progress-phase>{{ $progress['phase'] }}</strong> · <span data-progress-count>{{ $progress['terminal'] }}/{{ $progress['total'] }} scheduled steps terminal</span></p>
            <progress data-progress-bar value="{{ $progress['terminal'] }}" max="{{ max(1,$progress['total']) }}" aria-label="Terminal scheduled steps"></progress>
            <p data-progress-summary>{{ $progress['completed'] }} completed · {{ $progress['failed'] }} failed · {{ $progress['cancelled'] }} cancelled · {{ $progress['retries'] }} retries · {{ $progress['redispatches'] }} redispatches</p>
            <p class="owner-muted" data-progress-message role="status">{{ $row->status === 'running' ? 'Live summary refreshes every 20 seconds while this tab is visible. Detailed tables refresh with the full page.' : 'Final recorded progress.' }}</p>
            <p class="owner-muted">The total grows when validation selects holdouts and creates finalization work. Terminal does not necessarily mean evaluated successfully.</p>
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Step type</th><th>Execution status</th><th>Result status</th><th>Count</th></tr></thead><tbody>
                @foreach($progress['counts'] as $count)<tr><td>{{ $count['kind'] }}</td><td>{{ $count['status'] }}</td><td>{{ $count['result_status'] ?? 'Pending' }}</td><td>{{ $count['total'] }}</td></tr>@endforeach
            </tbody></table></div>
            <h3>Worker participation</h3>
            <p class="owner-muted">Execution attempts from durable attempt history. Measured time is the sum of reported elapsed time, not wall-clock run duration or CPU time. Peak memory is the committed worker step peak, not fitted subprocess memory.</p>
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Host</th><th>Attempts</th><th>Completed</th><th>Other terminal attempts</th><th>Running</th><th>Measured ms / attempts</th><th>Peak worker MiB</th></tr></thead><tbody>
                @forelse($workers as $worker)<tr><td>{{ $worker['host'] }}</td><td>{{ $worker['attempts'] }}</td><td>{{ $worker['completed'] }}</td><td>{{ $worker['other_terminal_attempts'] }}</td><td>{{ $worker['running'] }}</td><td>{{ $worker['measured_attempts'] ? $worker['measured_ms'].' / '.$worker['measured_attempts'] : 'Unavailable' }}</td><td>{{ $worker['peak_committed_mib'] ?? 'Unavailable' }}</td></tr>
                @empty<tr><td colspan="7">No execution attempts recorded.</td></tr>@endforelse
            </tbody></table></div>
            <h3>Evaluation step history</h3>
            <form class="owner-filters" action="{{ route('owner.tournaments.show',$row->run_id) }}" method="GET">
                <label>Step type<select name="step_kind"><option value="">All types</option>@foreach(['fold','select','holdout','incumbent','finalize'] as $kind)<option value="{{ $kind }}" @selected($filters['step_kind']===$kind)>{{ $kind }}</option>@endforeach</select></label>
                @if($selectedTarget)<input type="hidden" name="target" value="{{ $selectedTarget }}">@else<label>Target<select name="step_target"><option value="">All targets</option>@foreach(['outcome','action'] as $target)<option value="{{ $target }}" @selected($filters['step_target']===$target)>{{ $target }}</option>@endforeach</select></label>@endif
                <label>Status<select name="step_status"><option value="">All statuses</option>@foreach(['pending','blocked','queued','running','completed','failed','cancelled'] as $state)<option value="{{ $state }}" @selected($filters['step_status']===$state)>{{ $state }}</option>@endforeach</select></label>
                <button type="submit">Filter steps</button>
            </form>
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Step</th><th>State / reason</th><th>Attempts / dispatches</th><th>Worker / resources</th><th>Evidence</th></tr></thead><tbody>
                @forelse($steps as $step)
                    <tr><td>{{ $step->kind }} · {{ $step->target ?? 'Coordinator' }}<small>{{ $step->algorithm ? $fmt::label($step->algorithm) : '—' }}</small><small><code>{{ $step->step_id }}</code></small></td>
                        <td>{{ $step->status }} / {{ $step->result_status ?? 'Pending' }}<small>{{ $fmt::reason($step->result_reason ?? $step->last_error) }}</small></td>
                        <td>{{ $step->attempts }} / {{ $step->dispatches }}<small>Lease until <x-display-time :value="$step->lease_until" unit="seconds" /></small></td>
                        <td>{{ $step->worker_host ?? 'Unassigned' }}<small>{{ $step->elapsed_ms ?? '—' }} ms · {{ $step->peak_memory_mib ?? '—' }} MiB</small><small><x-display-time :value="$step->started_at_ms" unit="milliseconds" /></small></td>
                        <td><details><summary>Step provenance &amp; attempts</summary>
                            <small>Variant <code>{{ $step->variant_id ?? '—' }}</code></small><small>Split <code>{{ $step->split_sha256 ?? '—' }}</code></small>
                            <small>Result digest <code>{{ $step->result_sha256 ?? 'Not committed' }}</code></small>
                            @forelse((json_decode($step->attempt_history ?? '[]',true) ?: []) as $attempt)
                                <small>Dispatch {{ $attempt['dispatch'] ?? '—' }} · attempt {{ $attempt['attempt'] ?? '—' }} · {{ $attempt['state'] ?? '—' }} · {{ $attempt['worker_host'] ?? 'No execution host' }} · {{ $attempt['elapsed_ms'] ?? '—' }} ms · {{ $fmt::reason($attempt['reason'] ?? null) }} · <x-display-time :value="$attempt['finished_at_ms'] ?? null" unit="milliseconds" /></small>
                            @empty<small>No terminal attempt history.</small>@endforelse
                        </details></td>
                    </tr>
                @empty<tr><td colspan="5">No matching steps.</td></tr>@endforelse
            </tbody></table></div>
            {{ $steps->fragment('progress')->links() }}
        </section>
    @endif
    @if($cohortError)<div class="owner-notice owner-warning">Frozen cohort could not be verified; recorded report metrics remain historical only.</div>@endif
    @if($cohort)
        <section class="owner-panel">
            <h2>Frozen comparison cohort</h2>
            <dl class="owner-details">
                <dt>Source / sampled / window rows</dt><dd>{{ $cohort['source_rows'] }} / {{ $cohort['sampled_rows'] }} / {{ $cohort['window_rows'] }}</dd>
                <dt>Scoring window</dt><dd><x-display-time :value="$cohort['history_from_ms']" unit="milliseconds" /> → <x-display-time :value="$cohort['history_as_of_ms']" unit="milliseconds" /></dd>
                @if ($cohort['version'] === \App\Domain\Intelligence\DailyTournamentWindows::VERSION)
                    <dt>Validation</dt><dd>Three consecutive 30-day periods immediately before scoring. Earlier trades do not count toward profit.</dd>
                @endif
                <dt>Training history</dt>
                <dd>{{ isset($cohort['training_policy']) ? 'All eligible history before each test, using only labels already known at that time.' : 'Sampled rows from the scoring window only.' }}</dd>
                <dt>Feature contract</dt><dd>{{ $cohort['schema'] }} · {{ $cohort['feature_version'] }} · {{ $cohort['normalization'] }}<br>{{ implode(', ', $cohort['feature_keys']) }}</dd>
                <dt>Outcome horizon / lookback</dt><dd>{{ $cohort['label_definition']['horizon'] ?? '—' }} / {{ $cohort['label_definition']['lookback'] ?? '—' }}</dd>
                <dt>Sampling</dt><dd>{{ $cohort['sample_policy'] }}</dd>
            </dl>
            @foreach($cohort['targets'] as $target => $t)
                @continue($selectedTarget && $target !== $selectedTarget)
                <h3>{{ ucfirst($target) }} · {{ $t['eligible_rows'] }} eligible rows in the scoring sample</h3>
                @if(isset($t['training_from_ms']))
                    <p class="owner-muted">Earliest training decision <x-display-time :value="$t['training_from_ms']" unit="milliseconds" /></p>
                @endif
                <p class="owner-muted">Exclusions: {{ $fmt::value($t['excluded']) }} · Legacy shared Action maturity timestamps: {{ $t['legacy_action_times'] }}</p>
                <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Split</th><th>Train / test</th><th>Purged</th><th>Test start / end</th><th>Training labels available by</th><th>Digest</th></tr></thead><tbody>
                @foreach($t['splits'] as $split)
                    <tr><td>{{ $split['name'] }}</td><td>{{ $split['train'] }} / {{ $split['test'] }}</td><td>{{ $split['purged'] }}</td><td><x-display-time :value="$split['test_from_ms']" unit="milliseconds" /> → <x-display-time :value="$split['test_until_ms']" unit="milliseconds" /></td><td><x-display-time :value="$split['train_labels_available_by_ms']" unit="milliseconds" /></td><td><code>{{ $split['split_sha256'] }}</code></td></tr>
                @endforeach
                </tbody></table></div>
            @endforeach
        </section>
    @endif
    @if($detail['kind'] === 'legacy')
        <section class="owner-panel"><p class="owner-notice owner-warning">Legacy evaluator or archived snapshot — not comparable to fair runs or eligible for fair-shadow publication.</p>
            @if($report)@include('owner.tournaments.legacy-metrics',['report'=>$report])@else<p>No terminal report.</p>@endif
        </section>
    @elseif($report)
        @foreach($selectedTarget ? [$selectedTarget] : ['outcome','action'] as $target)
            @include('owner.tournaments.target', ['task'=>$report['tasks'][$target], 'target'=>$target, 'manifest'=>$m, 'fits'=>$fits, 'cohortError'=>$cohortError])
        @endforeach
    @else
        <section class="owner-panel"><h2>Rankings pending</h2><p>No verified terminal report. A running or failed attempt cannot supply a confirmed research leader.</p>
            @foreach($selectedTarget ? [$selectedTarget] : ['outcome','action'] as $target)
                <h3>{{ ucfirst($target) }} frozen search plan</h3>
                @include('owner.tournaments.shadow-requirement',['requirement'=>$requirements[$target] ?? null])
                @foreach($m['candidates'][$target] ?? [] as $algorithm => $variants)
                    <p>{{ $fmt::label($algorithm) }} · {{ count($variants) }} frozen configurations</p>
                @endforeach
            @endforeach
        </section>
    @endif
    <section class="owner-panel" id="shadow-sessions">
        <h2>Prospective shadow sessions</h2>
        <p class="owner-muted">Weekly and manual sessions are shown. A retained fit pointer or a confirmed research leader does not by itself authorize publication.</p>
        @include('owner.tournaments.sessions',['sessions'=>$sessions])
        {{ $sessions->fragment('shadow-sessions')->links() }}
    </section>
</x-owner.layout>
