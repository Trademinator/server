@php
    $policy = $task['balance_policy'];
    $daily = isset($task['profit_rank']);
    $stages = $daily ? ['holdout' => '30-day profit ranking'] : ['validation' => 'Walk-forward validation', 'holdout' => 'Independent holdout'];
    $quote = $policy['quote_asset'];
    $base = $policy['base_asset'];
    $money = static fn ($amount) => \App\Helpers\Decimal::format($amount, 4, '.', ',');
@endphp
<h3>Realized profit from completed sales</h3>
<p class="owner-muted">
    Each learner starts with {{ $policy['initial_quote'] }} {{ $quote }} and zero {{ $base }}.
    @if ($daily)
        Each of the three preceding 30-day periods tests prediction quality. The selected settings are locked before the last 30 days.
        Only completed sales in the scoring window contribute to realized profit after fees.
    @else
        Qualified learners rank by validation profit after fees.
    @endif
    Only an exact profit tie uses the larger {{ $base }} balance.
    Cash and total value are shown for context. An unsold position can lose value.
</p>
@if ($task['balance_tie'] ?? [])
    <p class="owner-notice owner-warning">No unique winner. Both profit and {{ $base }} holdings match for {{ implode(', ', array_map($fmt::label(...), $task['balance_tie'])) }}.</p>
@endif
@if ($policy['status'] !== 'ready')
    <p class="owner-notice owner-warning">Profit comparison unavailable. The market fee, minimums or precision could not be verified. A new run needs complete market rules.</p>
@else
    <p class="owner-muted">Replay settings · BUY risk {{ $fmt::percentage((float) $policy['rules']['risk_factor']) }} · fee {{ $fmt::percentage((float) $policy['rules']['fee']) }} · {{ $policy['slippage_bps'] }} bps modeled slippage. The replay uses market candles to approximate Main and Backup limit fills.</p>
    @foreach ($policy['rules']['assumptions'] ?? [] as $note)
        <p class="owner-notice owner-warning"><strong>Research assumption</strong> · {{ $note }}</p>
    @endforeach
    @foreach ($stages as $stage => $heading)
        <h4>{{ $heading }}</h4>
        @if ($daily)
            <p class="owner-muted">Every learner starts with a fresh balance. The replay includes decisions with pending labels when their execution candles are complete.</p>
        @else
            <p class="owner-muted">{{ $stage === 'validation' ? 'Each learner carries one balance through the validation periods.' : 'New starting balances. The holdout cannot change the validation order.' }}</p>
        @endif
        <div class="owner-scroll"><table class="owner-table">
            <thead><tr><th>Learner</th><th>Realized {{ $quote }}</th><th>{{ $base }} held</th><th>Cash {{ $quote }}</th><th>Total {{ $quote }}</th><th>Fees {{ $quote }}</th><th>Buys / sales</th></tr></thead>
            <tbody>
            @foreach (($task['profit_rank'] ?? $task['validation_rank']) as $name)
                @php $wallet = $task['candidates'][$name][$stage]['balance'] ?? []; @endphp
                <tr><td>{{ $fmt::label($name) }}
                    @if (! $task['candidates'][$name]['validation']['validation_eligible'])<small>Did not qualify</small>
                    @elseif ($daily && $task['research_leader'] === $name)<small>Confirmed profit winner</small>
                    @elseif ($daily && $task['profit_leader'] === $name)<small>Profit leader · final checks failed</small>
                    @elseif (! $daily && $task['validation_leader'] === $name)<small>Validation winner</small>@endif
                </td>
                @if (($wallet['status'] ?? null) === 'evaluated')
                    <td title="{{ $wallet['realized_profit'] }}"><strong>{{ $money($wallet['realized_profit']) }}</strong></td>
                    <td title="{{ $wallet['base'] }}">{{ \App\Helpers\Decimal::format($wallet['base'], 8, '.', ',') }}</td>
                    <td>{{ $money($wallet['quote']) }}</td>
                    <td>{{ $money($wallet['equity']) }}<small>Net change {{ $money($wallet['net_profit']) }}</small></td>
                    <td>{{ $money($wallet['fees_quote']) }}</td>
                    <td>{{ $wallet['buys'] }} / {{ $wallet['sells'] }}<small>{{ $wallet['decisions'] }} decisions · {{ $wallet['backup_fills'] }} backup fills</small></td>
                @else
                    <td colspan="6">Unavailable · {{ $fmt::reason($wallet['reason'] ?? 'incomplete_balance_path') }}</td>
                @endif
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endforeach
@endif
