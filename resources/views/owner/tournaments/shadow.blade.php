<x-owner.layout title="Paired shadow evidence">
    @php
        $fmt=\App\Domain\Intelligence\OwnerTournamentReport::class;
        $m=$detail['manifest']; $counts=$detail['counts']; $paper=$detail['paper']; $expected=$m['expected_candles'];
        $balanced = $paper['basis'] === \App\Domain\Intelligence\FairShadowPaper::EXECUTION;
        $policy = $paper['assumptions'];
        $comparison = $paper['comparison'] ?? null;
        $actionOnlyPaper=$balanced || ($paper['basis'] ?? null)==='automatic_action_only_next_future_open_close_mark';
    @endphp
    @include('owner.tournaments.nav',['active'=>'shadow', 'selectedTarget' => $m['target']])
    <section class="owner-panel">
        <h2>{{ $m['exchange'] }} · {{ $m['symbol'] }} · {{ $m['period'] }} · {{ ucfirst($m['target']) }}</h2>
        <p><span class="owner-badge">{{ $detail['status'] }}</span> · @isset($m['weekly_cycle'])<a href="{{ route('owner.tournaments.category', ['category' => 'market-action', 'scope' => 'weekly', 'q' => $m['weekly_cycle']]) }}">Saturday decision</a>@else Research only, no production approval @endisset</p>
        <p class="owner-actions"><a href="{{ route('owner.tournaments.show',['run'=>$m['run_id'], 'target'=>$m['target']]) }}">Source tournament</a><a href="{{ request()->fullUrl() }}">Refresh evidence</a></p>
        @if($detail['closed_incomplete'])
            <p class="owner-notice owner-warning">Closed with incomplete evidence. The incumbent stays in place. This session has released its slot and the recorded evidence is preserved.</p>
        @endif
        @if(!$detail['history_integrity_current'])<p class="owner-notice owner-warning" role="alert">History revision invalidated collected evidence. Recorded metrics are historical and not qualification evidence.</p>@endif
        <dl class="owner-details">
            <dt>Session</dt><dd><code>{{ $detail['session_id'] }}</code></dd>
            <dt>Challenger</dt><dd>{{ isset($m['algorithm']) ? $fmt::label($m['algorithm']) : 'Unrecorded' }} · variant <code>{{ $m['variant_id'] ?? 'Unrecorded' }}</code></dd>
            <dt>Exact evaluated fit</dt><dd><code>{{ $m['fit']['sha256'] ?? 'Unrecorded' }}</code></dd>
            <dt>Pinned incumbent</dt><dd><code>{{ $m['incumbent']['model_id'] ?? 'Unrecorded' }}</code> · {{ isset($m['incumbent']['algorithms'][$m['target']]) ? $fmt::label($m['incumbent']['algorithms'][$m['target']]) : 'Unrecorded' }}<br>Artifact <code>{{ $m['incumbent']['artifact_sha256'] ?? 'Unrecorded' }}</code></dd>
            <dt>Incumbent identity now</dt><dd>{{ $detail['incumbent_still_current'] ? 'Pinned head still current' : 'Pinned head has changed or is unavailable — historical paired evidence only' }}</dd>
            <dt>Publication / observation grid</dt><dd><x-display-time :value="$m['published_at_ms']" unit="milliseconds" /> · <x-display-time :value="$m['first_decision_ms']" unit="milliseconds" /> → <x-display-time :value="$m['last_decision_ms']" unit="milliseconds" /></dd>
            @if($balanced)<dt>Observation plan</dt><dd>{{ $expected }} decisions · seven-day deadline from publication, including time for fills and labels</dd>@endif
            <dt>Scoring deadline</dt><dd><x-display-time :value="$m['score_until_ms']" unit="milliseconds" /></dd>
            <dt>History integrity</dt><dd>{{ $detail['history_integrity_current'] ? 'Verified against current revision' : 'Invalidated' }}</dd>
            <dt>Qualification</dt><dd>{{ $detail['complete_paired_evidence'] ? 'Complete paired evidence' : 'Incomplete paired evidence' }} · {{ isset($m['weekly_cycle']) ? 'Weekly Action review' : 'Manual research' }}</dd>
        </dl>
    </section>
    <div class="owner-grid">
        <div class="owner-stat"><span>Fresh pairs</span><strong>{{ $counts['paired'] }}/{{ $expected }}</strong><span>{{ $fmt::percentage($detail['capture_completeness']) }}</span><progress max="{{ $expected }}" value="{{ $counts['paired'] }}" aria-label="Capture completeness"></progress></div>
        <div class="owner-stat"><span>Independently scored</span><strong>{{ $counts['scored'] }}/{{ $expected }}</strong><span>{{ $fmt::percentage($detail['label_completeness']) }}</span><progress max="{{ $expected }}" value="{{ $counts['scored'] }}" aria-label="Label completeness"></progress></div>
        <div class="owner-stat"><span>Contiguous paper marks</span><strong>{{ $paper['marked_candles'] }}/{{ $expected }}</strong><span>{{ $paper['status'] }}</span></div>
    </div>
    <section class="owner-panel">
        <h2>Completeness and freshness</h2>
        <dl class="owner-details">
            @foreach($counts as $key=>$value)<dt>{{ ucfirst(str_replace('_',' ',$key)) }}</dt><dd>{{ $value }}</dd>@endforeach
            <dt>Capture lag mean / maximum</dt><dd>{{ $detail['capture_lag_ms']['mean'] === null ? 'Unavailable' : number_format($detail['capture_lag_ms']['mean'],1).' ms' }} / {{ $detail['capture_lag_ms']['maximum'] ?? 'Unavailable' }} ms</dd>
            <dt>Pending labels</dt><dd>{{ $detail['closed_incomplete'] ? 'Scoring ended' : $fmt::reason($detail['pending_label_basis']) }}</dd>
            <dt>Action label refresh</dt><dd>Cutoff <x-display-time :value="$detail['label_refresh']['in_progress_as_of_ms']" unit="milliseconds" /> · next <x-display-time :value="$detail['label_refresh']['next_due_ms'] ?: null" unit="milliseconds" /></dd>
        </dl>
    </section>
    <section class="owner-panel">
        <h2>Paired classification</h2>
        <p class="owner-muted">Both arms use the same independently finalized labels. Missing windows and invalid labels are not classified as successful HOLD predictions.</p>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Metric</th><th>Incumbent</th><th>Challenger</th></tr></thead><tbody>
            @foreach(['score'=>($m['target']==='action'?'Directional precision':'Macro F1'),'macro_f1'=>'Macro F1','coverage'=>'Coverage','accuracy_all_rows'=>'Accuracy all scored rows','directional_recall'=>'Directional recall','directional_wilson_lower_95'=>'Directional Wilson lower bound','calibration_error'=>'Calibration error'] as $key=>$label)
                <tr><th scope="row">{{ $label }}</th>@foreach(['incumbent','challenger'] as $arm)<td>{{ $fmt::percentage($detail['paired_metrics'][$arm][$key] ?? null) }}</td>@endforeach</tr>
            @endforeach
            @foreach(['evaluated','supported','abstained','correct','directional_predictions','directional_correct'] as $key)
                <tr><th scope="row">{{ ucfirst(str_replace('_',' ',$key)) }}</th>@foreach(['incumbent','challenger'] as $arm)<td>{{ $detail['paired_metrics'][$arm][$key] ?? '—' }}</td>@endforeach</tr>
            @endforeach
        </tbody></table></div>
        <p>Challenger minus incumbent score: {{ $fmt::percentage($detail['score_delta']) }} (percentage-point difference).</p>
        @include('owner.tournaments.relative-quality',['quality'=>$detail['relative_quality'] ?? null,'note'=>'Equal or better prediction quality satisfies this check. Paper results and production approval remain separate.'])
        <dl class="owner-details">@foreach($detail['paired_counts'] as $key=>$value)<dt>{{ str_replace('_',' ',$key) }}</dt><dd>{{ $value }}</dd>@endforeach</dl>
        @foreach(['incumbent','challenger'] as $arm)
            <details class="owner-tournament-details"><summary>{{ ucfirst($arm) }} class metrics and calibration</summary>
                @include('owner.tournaments.metrics',['metrics'=>$detail['paired_metrics'][$arm],'target'=>$m['target']])
            </details>
        @endforeach
    </section>
    <section class="owner-panel">
        <h2>Paired paper-trading results</h2>
        @if($balanced)
            <h3>Realized profit from completed sales</h3>
            <p>Each model starts with {{ $policy['initial_quote'] }} {{ $policy['quote_asset'] }} and zero {{ $policy['base_asset'] }}.
                Only an exact profit tie uses the larger {{ $policy['base_asset'] }} balance. Total value includes open positions, which can lose value.</p>
            <p class="owner-muted">Simulated Main and Backup limits · BUY risk {{ $fmt::percentage((float) $policy['rules']['risk_factor']) }}
                · fee {{ $fmt::percentage((float) $policy['rules']['fee']) }} ({{ ['quote'=>'quote asset', 'base'=>'base asset', 'get'=>'asset received', 'give'=>'asset spent'][$policy['rules']['fee_side']] }})
                · {{ $policy['slippage_bps'] }} bps modeled slippage. Future candle ranges and volume approximate fills under the tournament’s frozen order limits.</p>
            @foreach($policy['rules']['assumptions'] ?? [] as $note)
                <p class="owner-notice owner-warning"><strong>Research assumption</strong> · {{ $note }}</p>
            @endforeach
            @if($m['target'] === 'action')
                @if($comparison === null)
                    <p class="owner-notice owner-warning">No final profit comparison. The session needs complete, current paired evidence. Keep the incumbent.</p>
                @elseif($comparison['leader'] === null)
                    <p class="owner-notice">Profit and remaining inventory are tied. Keep the incumbent.</p>
                @else
                    <p class="owner-notice"><strong>{{ ucfirst($comparison['leader']) }} leads on {{ $comparison['basis'] === 'base' ? 'remaining inventory after a profit tie' : 'realized profit after fees' }}.</strong> Prediction quality and production approval remain separate.</p>
                @endif
            @endif
        @else
            <p class="owner-notice owner-warning">Legacy all-in simulation. This session uses its original balance, fees and slippage without exchange size or liquidity checks.</p>
        @endif
        @if($actionOnlyPaper)
            <p>Action Intelligence alone determines paper BUY, HOLD and SELL decisions. Outcome forecasts are informational.</p>
            @if($m['target']==='outcome')<p>Both arms retain the same incumbent Action predictions, so their paper actions are identical by design. Compare Outcome forecasts using the paired classification metrics above.</p>@endif
        @else
            <p>Historical decision matrix policy: the substituted target and the same other incumbent target determined these recorded paper actions.</p>
        @endif
        @unless($balanced)
        <p>Initial quote balance per arm: {{ $paper['assumptions']['initial_quote'] }} · fee {{ $paper['assumptions']['fee_bps'] }} bps · slippage {{ $paper['assumptions']['slippage_bps'] }} bps per fill.</p>
        @endunless
        @if($paper['accounts'] === null)<p>No contiguous paper price evidence yet.</p>@else
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Metric</th><th>Incumbent</th><th>Challenger</th></tr></thead><tbody>
                @if($balanced)
                    @foreach(['realized_profit'=>'Realized profit after fees', 'base'=>'Remaining '.$policy['base_asset'], 'quote'=>'Cash '.$policy['quote_asset'], 'equity'=>'Total value '.$policy['quote_asset'], 'fees_quote'=>'Fees in '.$policy['quote_asset'], 'buys'=>'Buys', 'sells'=>'Completed sales', 'backup_fills'=>'Backup fills'] as $key=>$label)
                        <tr><th scope="row">{{ $label }}</th>
                            @foreach(['incumbent','challenger'] as $arm)
                                @php $amount = $paper['accounts'][$arm][$key]; @endphp
                                <td title="{{ $amount }}">{{ is_int($amount) ? $amount : \App\Helpers\Decimal::format($amount, $key === 'base' ? 10 : 4, '.', ',') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endif
                @foreach(['net_return'=>'Net return','drawdown'=>'Maximum close-mark drawdown'] as $key=>$label)
                    <tr><th scope="row">{{ $label }}</th>@foreach(['incumbent','challenger'] as $arm)<td>{{ $fmt::percentage($paper['accounts'][$arm][$key]) }}</td>@endforeach</tr>
                @endforeach
                @unless($balanced)
                @foreach(['equity'=>'Quote-equivalent equity','quote'=>'Quote balance','base'=>'Base balance','fees_quote'=>'Fees in quote','slippage_quote'=>'Slippage in quote','trades'=>'Fills'] as $key=>$label)
                    <tr><th scope="row">{{ $label }}</th>@foreach(['incumbent','challenger'] as $arm)<td>{{ $paper['accounts'][$arm][$key] }}</td>@endforeach</tr>
                @endforeach
                @endunless
            </tbody></table></div>
            @if($balanced)
                <p>Challenger minus incumbent realized profit · {{ \App\Helpers\Decimal::format($paper['realized_profit_delta'], 4, '.', ',') }} {{ $policy['quote_asset'] }}</p>
            @endif
            <p>Return delta {{ $fmt::percentage($paper['net_return_delta']) }} · drawdown delta {{ $fmt::percentage($paper['drawdown_delta']) }} (challenger minus incumbent, percentage points).</p>
        @endif
        @if($paper['first_unmarked_decision_ms'] !== null)<p class="owner-muted">First unmarked decision: <x-display-time :value="$paper['first_unmarked_decision_ms']" unit="milliseconds" />. No prices are bridged across gaps.</p>@endif
    </section>
    <section class="owner-panel" id="observations">
        <h2>Observation, label and price history</h2>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Decision / recorded</th><th>Capture</th><th>Incumbent</th><th>Challenger</th><th>Independent label</th><th>Paper prices</th></tr></thead><tbody>
            @forelse($observations as $observation)
                <?php $o=$observation['row']; ?> <?php $p=$observation['point']; ?> <?php $l=$observation['label']; ?> <?php $b=$observation['bar']; ?>
                <tr><td><x-display-time :value="$o->decision_at_ms" unit="milliseconds" /><small><x-display-time :value="$o->recorded_at_ms" unit="milliseconds" /></small></td>
                    @if($p === null)<td colspan="5">Evidence unavailable — checksum or identity mismatch.</td>@else
                        <td>{{ $p['status'] }}<small>{{ $fmt::reason($p['reason'] ?? null) }}</small></td>
                        @foreach(['incumbent','challenger'] as $arm)
                            <td>{{ $p[$arm]['predicted'] ?? ($p['status']==='paired'?'Abstained':'Unavailable') }}<small>{{ $fmt::percentage($p[$arm]['confidence'] ?? null) }} · {{ $fmt::reason($p[$arm]['reason'] ?? null) }}</small><small>Paper {{ $p['paper_actions'][$arm] ?? 'HOLD / missing pair' }}</small></td>
                        @endforeach
                        <td>{{ $l['status'] ?? 'Pending' }} · {{ $l['actual'] ?? '—' }}<small>{{ $fmt::reason($l['reason'] ?? null) }}</small><small>Available <x-display-time :value="$l['available_at_ms'] ?? null" unit="milliseconds" /></small></td>
                        <td>@if($b)Open {{ $b['open'] }} · close {{ $b['close'] }}@if($balanced)<small>Low {{ $b['low'] }} · high {{ $b['high'] }} · volume {{ $b['volume'] }}</small>@endif<small><x-display-time :value="$b['fill_open_ms']" unit="milliseconds" /></small>@else Pending price evidence @endif</td>
                    @endif
                </tr>
            @empty<tr><td colspan="6">No observations recorded yet.</td></tr>@endforelse
        </tbody></table></div>
        {{ $observations->fragment('observations')->links() }}
    </section>
</x-owner.layout>
