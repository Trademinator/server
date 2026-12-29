<x-owner.layout :title="$title.' tournaments'">
    @include('owner.tournaments.nav', ['active' => $filters['scope']])
    <section class="owner-panel">
        @if ($filters['scope'] === 'weekly')
            <p class="owner-notice">On Saturdays in Toronto, automatic Action switches begin at 06:00, rebuilds start at 06:30 and new tournaments start from 08:00. Both models start with 1,000 quote units and face the same candles, fees and order rules. The challenger must match or beat the incumbent’s directional precision. Realized profit decides first, then remaining base units. There is no minimum sale count. An exact tie or incomplete comparison keeps the incumbent.</p>
        @else
            <p class="owner-muted">{{ $selectedTarget === 'action' ? 'Action rankings evaluate trading decisions.' : 'Outcome rankings evaluate future market movement.' }} Manual sessions remain research only.</p>
        @endif
        <form class="owner-filters" method="GET" action="{{ route('owner.tournaments.category', $category) }}">
            <input type="hidden" name="scope" value="{{ $filters['scope'] }}">
            @if ($filters['market_key'] !== '')<input type="hidden" name="market_key" value="{{ $filters['market_key'] }}">@endif
            @if ($filters['cohort_sha256'] !== '')<input type="hidden" name="cohort_sha256" value="{{ $filters['cohort_sha256'] }}">@endif
            <label>Search<input name="q" type="search" value="{{ $filters['q'] }}" maxlength="120" placeholder="Exchange, pair, period or UUID"></label>
            @if (in_array($filters['scope'], ['latest', 'history'], true))
                <label>Run status<select name="status"><option value="">All statuses</option>@foreach (['running','completed','failed','cancelled','legacy'] as $state)<option value="{{ $state }}" @selected($filters['status'] === $state)>{{ ucfirst($state) }}</option>@endforeach</select></label>
                @if ($filters['scope'] === 'history')
                    <label>Evaluator<select name="kind"><option value="">All recorded attempts</option><option value="fair" @selected($filters['kind'] === 'fair')>Fair</option><option value="legacy" @selected($filters['kind'] === 'legacy')>Legacy</option></select></label>
                @endif
            @elseif ($filters['scope'] === 'shadow')
                <label>Session status<select name="shadow_status"><option value="">All statuses</option>@foreach (['collecting','draining','closed','cancelled'] as $state)<option value="{{ $state }}" @selected($filters['shadow_status'] === $state)>{{ ucfirst($state) }}</option>@endforeach</select></label>
            @endif
            @if ($filters['scope'] !== 'shadow')
                <label>Order<select name="direction"><option value="desc" @selected($filters['direction'] === 'desc')>Newest first</option><option value="asc" @selected($filters['direction'] === 'asc')>Oldest first</option></select></label>
            @endif
            <button type="submit">Filter</button>
            <a href="{{ route('owner.tournaments.category', ['category' => $category, 'scope' => $filters['scope']]) }}">Clear filters</a>
            <a href="{{ request()->fullUrl() }}">Refresh</a>
        </form>
        @if ($filters['cohort_sha256'] !== '')<p>Frozen cohort: <code>{{ $filters['cohort_sha256'] }}</code></p>@endif
        @if ($filters['market_key'] !== '')<p>Filtered to market key: <code>{{ $filters['market_key'] }}</code></p>@endif
        <p class="owner-muted">{{ $page->total() }} matching {{ $filters['scope'] === 'shadow' ? 'sessions' : 'records' }} · {{ $page->perPage() }} per page</p>
        @if ($filters['scope'] === 'shadow')
            @include('owner.tournaments.sessions', ['sessions' => $page])
        @elseif ($filters['scope'] === 'weekly')
            <div class="owner-scroll"><table class="owner-table">
                <thead><tr><th>Week and market</th><th>Decision</th><th>Production models</th><th>Evidence</th></tr></thead>
                <tbody>
                @forelse ($page as $row)
                    <tr>
                        <td><strong>{{ $row->exchange }} {{ $row->symbol }} {{ $row->period }}</strong>
                            <small>{{ $row->week_start }} · Toronto</small><code>{{ $row->cycle_id }}</code></td>
                        <td><span class="owner-badge">{{ ucfirst($row->state) }}</span>
                            <small>{{ str_replace('_', ' ', $row->reason) }}</small><x-display-time :value="$row->updated_at" /></td>
                        <td>Incumbent <code>{{ $row->incumbent_id }}</code>
                            @if ($row->activated_id)<small>Activated <code>{{ $row->activated_id }}</code></small>
                                <small class="{{ in_array($row->health, ['verified', 'superseded'], true) ? 'owner-muted' : 'owner-warning' }}">
                                    {{ ucfirst(str_replace('_', ' ', $row->health)) }} · <x-display-time :value="$row->checked_at" />
                                </small>
                            @endif</td>
                        <td>
                            @if ($row->run_id)<a href="{{ route('owner.tournaments.show', ['run' => $row->run_id, 'target' => $selectedTarget]) }}">Tournament</a>@endif
                            @if ($row->session_id)<a href="{{ route('owner.tournaments.shadow', $row->session_id) }}">Paired shadow</a>@endif
                            <details><summary>Decision history</summary>
                            @foreach ($row->history as $event)
                                <p><x-display-time :value="$event['at']" /> · {{ str_replace('_', ' ', $event['reason']) }}</p>
                                @if ($event['detail'] === null)
                                    <strong>Evidence verification failed</strong>
                                @else
                                    @if (isset($event['detail']['algorithm']))
                                        <small>{{ \App\Domain\Intelligence\OwnerTournamentReport::label($event['detail']['algorithm']) }} vs {{ \App\Domain\Intelligence\OwnerTournamentReport::label($event['detail']['baseline']) }}</small>
                                    @endif
                                    @foreach ($event['detail']['balances'] ?? [] as $arm => $account)
                                        <small>{{ ucfirst($arm) }} · realized {{ $account['realized_profit'] }} · base {{ $account['base'] }} · {{ $account['sells'] }} sales</small>
                                    @endforeach
                                    <small>SHA-256 <code>{{ $event['hash'] }}</code></small>
                                @endif
                            @endforeach
                            </details>
                        </td>
                    </tr>
                @empty<tr><td colspan="4">No weekly decisions match.</td></tr>@endforelse
                </tbody>
            </table></div>
        @elseif ($filters['scope'] === 'legacy')
            <p class="owner-notice owner-warning">Legacy compatibility projections are mutable latest reports, not immutable fair rankings. Archived snapshots and recorded legacy attempts are in Run history.</p>
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Market</th><th>Evaluator</th><th>Updated</th><th>Dataset / report</th></tr></thead><tbody>
                @forelse ($page as $row)
                    <tr><td>{{ $row->exchange ?? 'Unknown' }} · {{ $row->symbol ?? 'Unknown' }} · {{ $row->period ?? 'Unknown' }}</td>
                        <td>{{ $row->version ?? 'Unrecorded' }}</td><td><x-display-time :value="$row->updated_at" /></td>
                        <td><a href="{{ route('owner.tournaments.legacy', ['dataset' => $row->dataset_id, 'target' => $selectedTarget]) }}"><code>{{ $row->dataset_id }}</code></a></td></tr>
                @empty<tr><td colspan="4">No legacy reports match.</td></tr>@endforelse
            </tbody></table></div>
        @else
            <?php $fmt = \App\Domain\Intelligence\OwnerTournamentReport::class; ?>
            @if($filters['scope']==='history' && $filters['cohort_sha256']!=='')
                <?php $comparable=$page->getCollection()->filter(fn ($r)=>$r['kind']==='fair' && $r['status']==='completed' && $r['integrity']==='recorded checksums verified'); ?>
                @if($comparable->count()>1)
                    <form class="owner-filters" method="GET" action="{{ route('owner.tournaments.compare') }}">
                        <input type="hidden" name="target" value="{{ $selectedTarget }}">
                        <label>First attempt<select name="left" required>@foreach($comparable as $r)<option value="{{ $r['run_id'] }}">{{ $r['created_at'] }} · {{ $r['run_id'] }}</option>@endforeach</select></label>
                        <label>Second attempt<select name="right" required>@foreach($comparable as $r)<option value="{{ $r['run_id'] }}" @selected($loop->iteration===2)>{{ $r['created_at'] }} · {{ $r['run_id'] }}</option>@endforeach</select></label>
                        <button type="submit">Compare attempts</button>
                    </form>
                    <p class="owner-muted">Choose two completed fair attempts on this page. A comparison requires matching frozen evaluation contracts.</p>
                @endif
            @endif
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Market / run</th><th>Run state</th><th>{{ $selectedTarget === 'action' ? 'Action · BUY/SELL precision' : 'Outcome · macro F1' }}</th><th>History</th></tr></thead><tbody>
                @forelse ($page as $run)
                    <tr>
                        <td><strong>{{ $run['market']['exchange'] ?? 'Unknown' }} · {{ $run['market']['symbol'] ?? 'Unknown' }}</strong><small>{{ $run['market']['period'] ?? 'Unknown' }} · {{ $run['kind'] }}{{ $run['mode'] ? ' · '.$run['mode'] : '' }}</small>
                            <a href="{{ route('owner.tournaments.show', ['run' => $run['run_id'], 'target' => $selectedTarget]) }}"><code>{{ $run['run_id'] }}</code></a><small><x-display-time :value="$run['created_at']" /></small></td>
                        <td><span class="owner-badge">{{ $run['status'] }}</span><small>{{ $run['integrity'] }}</small>
                            @if ($p = $run['progress'])
                                <small>{{ $p['phase'] }} · {{ $p['terminal'] }}/{{ $p['total'] }} scheduled steps terminal</small>
                                <progress max="{{ max(1,$p['total']) }}" value="{{ $p['terminal'] }}" aria-label="Terminal scheduled steps"></progress>
                                <small>{{ $p['failed'] }} failed · {{ $p['retries'] }} retries</small>
                            @endif
                        </td>
                        @foreach ([$selectedTarget] as $target)
                            <td>
                                @if (isset($run['leaders'][$target]))
                                    <?php $leader = $run['leaders'][$target]; ?>
                                    <strong>{{ $fmt::label($leader['confirmed']) }}</strong>
                                    @if ($leader['daily_profit'])<small>30-day profit ranking · three earlier validation periods</small>@endif
                                    <small>Validation leader: {{ $leader['validation'] === null ? 'None' : $fmt::label($leader['validation']) }}</small>
                                    @if ($leader['confirmed'] !== null)
                                        <small>Holdout {{ $fmt::percentage($leader['score']) }} · coverage {{ $fmt::percentage($leader['coverage']) }}</small>
                                        <small>{{ $leader['fit_pointer'] ? 'Retained fit pointer recorded' : 'No retained fit pointer' }}</small>
                                    @elseif (!$leader['complete'])
                                        <small>Incomplete evaluation</small>
                                    @endif
                                    @if(isset($leader['balance_policy']))
                                        @if(!empty($leader['balance_policy']['rules']['assumptions']))
                                            <small class="owner-warning">Uses research assumptions · see run details</small>
                                        @endif
                                        @if(isset($leader['validation_balance']['realized_profit']))
                                            <small>Realized profit {{ \App\Helpers\Decimal::format($leader['validation_balance']['realized_profit'], 4) }} {{ $leader['balance_policy']['quote_asset'] }} · {{ \App\Helpers\Decimal::format($leader['validation_balance']['base'], 8) }} {{ $leader['balance_policy']['base_asset'] }} held</small>
                                        @elseif($leader['balance_tie'])
                                            <small>Tied profit and holdings</small>
                                        @else
                                            <small>No qualified profit winner</small>
                                        @endif
                                    @else
                                    @include('owner.tournaments.relative-quality',['quality'=>$leader['relative_holdout'] ?? null,'note'=>'Research holdout comparison only.'])
                                    @endif
                                    @include('owner.tournaments.shadow-requirement',['requirement'=>$leader['shadow_requirement']])
                                @else
                                    <small>{{ $run['kind'] === 'legacy' ? 'Legacy — not a fair ranking' : 'No verified terminal ranking' }}</small>
                                    @include('owner.tournaments.shadow-requirement',['requirement'=>$run['requirements'][$target] ?? null])
                                @endif
                            </td>
                        @endforeach
                        <td><a href="{{ route('owner.tournaments.category', ['category'=>$category,'scope'=>'history','market_key'=>$run['market_key']]) }}">Market history</a>
                            @if ($run['cohort_sha256'])<small><a href="{{ route('owner.tournaments.category', ['category'=>$category,'scope'=>'history','cohort_sha256'=>$run['cohort_sha256']]) }}">Same frozen cohort</a></small>@endif
                            <small>Production promotion not authorized</small>
                        </td>
                    </tr>
                @empty<tr><td colspan="4">No tournament attempts match.</td></tr>@endforelse
            </tbody></table></div>
        @endif
        {{ $page->links() }}
    </section>
</x-owner.layout>
