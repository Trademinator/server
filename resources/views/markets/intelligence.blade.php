<x-layouts.app :title="'Intelligence · '.$item->market->symbol">
    @include('markets.guide-styles')
    @include('markets.review-styles')
    @include('markets.intelligence-styles')
    <section class="pair-guide pair-review">
        <nav class="review-topline" aria-label="Intelligence navigation">
            <a href="{{ route('markets.index') }}">← Your markets</a>
            <a href="{{ route('markets.suggestions.review', ['exchange' => $item->market->exchange->class, 'symbol' => $item->market->symbol]) }}">Review pair</a>
        </nav>
        <header class="guide-hero">
            <p class="review-eyebrow">{{ $item->market->exchange->name }} · {{ $period ?? 'Period pending' }}</p>
            <h1 class="review-title">{{ $item->market->symbol }} intelligence</h1>
            <p>Market signals learned from genuinely closed historical candles.</p>
        </header>
        <section class="guide-panel">
            <h2>Latest recorded signal</h2>
            <p class="guide-notice">{{ $explanation }}</p>
            @php
                $outcomeLabel = \App\View\IntelligencePresentation::targetLabel($report, 'outcome');
                $actionLabel = \App\View\IntelligencePresentation::targetLabel($report, 'action');
                $actionOnly = \App\View\IntelligencePresentation::actionOnly($signal);
                $displayAction = \App\Domain\Intelligence\SignalJournal::hasDecision($signal['action'], $signal['reason'])
                    ? ($signal['action'] === 'hodl' ? 'HOLD' : strtoupper($signal['action']))
                    : 'WAITING';
                $displayMode = match ($signal['reason']) {
                    'degraded_action_only' => 'degraded mode · '.$actionLabel.' only',
                    'degraded_outcome_only' => 'degraded mode · '.$outcomeLabel.' only',
                    default => null,
                };
                $displayGate = null;
                $signalMemory = $signal['scoring']['signal_memory'] ?? null;

                if ($signal['reason'] === 'awaiting_price_displacement' && is_array($signalMemory)) {
                    $rawAction = $signalMemory['raw_action'] ?? null;
                    $rawReason = $signalMemory['raw_reason'] ?? null;

                    if (in_array($rawAction, ['buy', 'hodl', 'sell'], true)) {
                        $displayAction = $rawAction === 'hodl' ? 'HOLD' : strtoupper($rawAction);
                        $displayMode = match ($rawReason) {
                            'degraded_action_only' => 'degraded mode · '.$actionLabel.' only',
                            'degraded_outcome_only' => 'degraded mode · '.$outcomeLabel.' only',
                            default => null,
                        };
                        $displayGate = 'awaiting price displacement';
                    }
                }
            @endphp
            <div class="review-metrics">
                <div class="review-metric">Action<strong>{{ $displayAction }}</strong>
                    @if ($displayMode || $displayGate)
                        <small class="intelligence-signal-mode">{{ collect([$displayMode, $displayGate])->filter()->implode(' · ') }}</small>
                    @endif
                </div>
                <div class="review-metric">{{ $actionOnly ? 'Action confidence' : 'Recorded confidence' }}<strong>{{ \App\Helpers\Decimal::format($signal['confidence'] * 100, 1) }}%</strong></div>
                <div class="review-metric">Outcome forecast · informational<strong>{{ \App\View\IntelligencePresentation::outcomeForecast($signal, $report) }}</strong></div>

            </div>
            @if (isset($signal['decision_at_ms']))
                <p>Closed-candle decision time: <x-display-time :value="$signal['decision_at_ms']" unit="milliseconds" /></p>
            @endif
            <p class="guide-help">Signals are calculated by background workers. This page shows a recorded observation only for the selected period and current model; expired directional or Action-only observations are not reused. The CLI computes a new prediction and can differ until the next recorder run.</p>
            @if ($signal['reason'] === 'degraded_action_only')
                <p class="guide-notice">Historical Action-only fallback: {{ $actionLabel }} supplied a supported BUY/HOLD/SELL prediction without Outcome confirmation under the policy recorded at that time.</p>
            @endif
            <p class="guide-help">Current recommendations and their confidence come from Action Intelligence. Outcome and CoinGecko are informational and do not change the action or its confidence. Confidence is an evidence score, not a calibrated probability of profit. The Client still applies trading fees, balances and execution rules.</p>
            @if (! $actionOnly && \App\Domain\Intelligence\SignalJournal::hasDecision($signal['action'], $signal['reason']))
                <p class="guide-help">This historical observation keeps the result and confidence from its recorded decision policy.</p>
            @endif
            @if ($progress['evidence_evaluated'] && $report)
                <p class="guide-help">Evidence below is recorded for the published model and may rise or fall with market state. It is not training progress.</p>
            @endif
        </section>
        @include('markets.intelligence-readiness')
        @include('markets.intelligence-lead-lag')
        @if($report)
            <section class="guide-panel"><h2>Action decisions and market forecasts</h2>
                <p class="guide-help">Recorded scoring from published model <code>{{ $report['model_id'] ?? 'Not recorded' }}</code>.</p>
                <p><strong>{{ $actionLabel }}</strong> supplies the BUY, HOLD or SELL recommendation. <strong>{{ $outcomeLabel }}</strong> provides an informational forecast of SUPER BEAR, BEAR, NEUTRAL, BULL or SUPER BULL over the market-derived horizon. Each component combines algorithmic training and eligible Human Training. A validated human source can support its component when algorithmic validation is unavailable.</p>
                <p class="guide-help">Latest training validation is separate from the recorded production candle.</p>
                <div class="review-table-wrap"><table>
                    <thead><tr><th scope="col">Target / learner</th><th scope="col">Prediction</th><th scope="col">Reason</th><th scope="col">Confidence</th><th scope="col">Algorithmic weight</th><th scope="col">Human weight</th></tr></thead>
                    <tbody>
                        @foreach(['action', 'outcome'] as $target)
                            @php $predictionComponent = \App\View\IntelligencePresentation::component($signal, $target, $report); @endphp
                            <tr>
                                <th scope="row">{{ \App\View\IntelligencePresentation::targetLabel($report, $target) }}<br><small>{{ $target === 'action' ? 'Trading recommendation' : 'Informational forecast' }}</small></th>
                                @if ($predictionComponent !== null)
                                    <td>{{ ($predictionComponent['reason'] ?? null) === 'supported' ? strtoupper(str_replace('_', ' ', ($predictionComponent[$target] ?? 'unknown') === 'hodl' ? 'hold' : ($predictionComponent[$target] ?? 'unknown'))) : 'Unavailable' }}</td>
                                    <td>{{ ucwords(str_replace('_', ' ', $predictionComponent['reason'] ?? 'unknown')) }}</td>
                                    <td>{{ \App\View\IntelligencePresentation::value(['format' => 'percent', 'value' => $predictionComponent['confidence'] ?? null]) }}</td>
                                    <td>{{ \App\View\IntelligencePresentation::value(['format' => 'percent', 'value' => $predictionComponent['sources']['effective_weights']['algorithmic'] ?? null]) }}</td>
                                    <td>{{ \App\View\IntelligencePresentation::value(['format' => 'percent', 'value' => $predictionComponent['sources']['effective_weights']['human'] ?? null]) }}</td>
                                @else
                                    <td>Not recorded</td><td>—</td><td>—</td><td>—</td><td>—</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
                @php
                    $contextPrediction = $signal['scoring']['coingecko_insight'] ?? $signal['coingecko_insight'] ?? null;
                @endphp
                @if (is_array($contextPrediction))
                    <p>CoinGecko forecast (informational): <strong>{{ ($contextPrediction['reason'] ?? null) === 'supported' ? ucwords(str_replace('_', ' ', $contextPrediction['outcome'] ?? 'unknown')) : 'Unavailable' }}</strong>.
                        @if (($contextPrediction['reason'] ?? null) === 'supported')
                            Forecast confidence: {{ \App\View\IntelligencePresentation::value(['format' => 'percent', 'value' => $contextPrediction['confidence'] ?? null]) }}.
                        @endif
                    </p>
                @endif
                <x-algorithm-prediction-evidence :signal="$signal" :report="$report" show-thresholds />
                <details>
                    <summary>Published model parameters</summary>
                    @foreach (['outcome', 'action'] as $target)
                        <h3>{{ \App\View\IntelligencePresentation::targetLabel($report, $target) }}</h3>
                        <x-algorithm-diagnostics :diagnostics="\App\View\IntelligencePresentation::diagnostics($report, $target)" :feature-keys="$report['keys'] ?? []" :validation="false" :statistics="false" />
                    @endforeach
                </details>
                @if(\App\View\IntelligencePresentation::component($signal, 'action', $report) !== null)
                    <p>{{ $actionOnly ? 'Action recommendation' : (($signal['scoring']['decision_mode'] ?? null) === 'degraded_action_only' ? 'Action-only fallback result' : 'Historical decision matrix result') }}: <strong>{{ \App\Domain\Intelligence\SignalJournal::hasDecision($signal['action'], $signal['reason']) ? strtoupper($signal['action'] === 'hodl' ? 'hold' : $signal['action']) : 'No supported recommendation' }}</strong>.</p>
                @else
                    <p class="guide-help">No current recorded Action prediction is available. Informational forecasts cannot supply a trading recommendation.</p>
                @endif
                @if(isset($report['outcome']['schema_selection']))
                    <p>Outcome input schema: <strong>{{ $report['outcome']['schema_selection']['effective_schema'] }}</strong>
                        (requested: {{ $report['outcome']['schema_selection']['requested_schema'] }}).
                        {{ ucwords(str_replace('_', ' ', $report['outcome']['schema_selection']['reason'])) }}.</p>
                @endif
                <p class="guide-help">Human influence follows W_H = min(60%, 60% × √(N_H / 750)). An unavailable human source contributes zero. A supported Action BUY/HOLD/SELL determines the recommendation even when Outcome disagrees or is unavailable. Without supported Action evidence, the Server abstains.</p>
                @can('train-intelligence')<a href="{{ route('human-training.index', ['exchange' => $item->market->exchange->class, 'symbol' => $item->market->symbol, 'period' => $period]) }}">Open Human Training</a>@endcan
            </section>
        @endif
        <section class="guide-panel">
            <h2>Emerging patterns</h2>
            @if ($signal['patterns'] === [])
                <p>{{ ($signal['patterns_evaluated'] ?? false) ? 'No supported partial pattern is present in the latest closed candles.' : 'Pattern analysis is not available yet.' }}</p>
            @else
                <div class="review-table-wrap">
                    <table>
                        <thead><tr><th scope="col">Pattern</th><th scope="col">Progress</th><th scope="col">Completion probability</th></tr></thead>
                        <tbody>
                        @foreach ($signal['patterns'] as $pattern)
                            <tr>
                                <td>{{ ucwords(str_replace('_', ' ', $pattern['type'])) }}</td>
                                <td><x-intelligence-progress label="Pattern candles" :value="$pattern['stage']" :target="$pattern['length']" /></td>
                                <td>{{ $pattern['completion_probability'] === null ? 'Insufficient validated history' : \App\Helpers\Decimal::format($pattern['completion_probability'] * 100, 1).'%' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="guide-help">Completion means the remaining candles meet the stated pattern definition. It does not establish a profitable trade.</p>
            @endif
        </section>
        @if ($trainingReport)
            <section class="guide-panel">
                <h2>Model validation · latest training</h2>
                <dl>
                    <dt>Intelligence readiness</dt><dd><x-intelligence-readiness :report="$trainingReport" :coingecko="$coingecko" /></dd>
                    @if (isset($trainingReport['knowledge_rows']))
                        <dt>Shared knowledge rows</dt><dd>{{ \App\Helpers\Decimal::format($trainingReport['knowledge_rows']) }} retained examples</dd>
                    @endif
                    @if (isset($trainingReport['training_data']['window']))
                        <dt>History window</dt><dd>
                            @if (($trainingReport['training_data']['window']['policy'] ?? null) === \App\Domain\Intelligence\KnowledgeWindow::TRAINING_POLICY)
                                All available eligible history
                            @else
                                {{ \App\Helpers\Decimal::format($trainingReport['training_data']['window']['days']) }} days, starting <x-display-time :value="$trainingReport['training_data']['window']['from_ms']" unit="milliseconds" />
                            @endif
                        </dd>
                    @endif
                    <dt>Training cutoff</dt><dd><x-display-time :value="$trainingReport['trained_as_of_ms']" unit="milliseconds" /></dd>
                </dl>
                @foreach (['outcome', 'action'] as $target)
                    @php $diagnostics = \App\View\IntelligencePresentation::diagnostics($trainingReport, $target); @endphp
                    <h3>{{ \App\View\IntelligencePresentation::targetLabel($trainingReport, $target) }} · training diagnostics</h3>
                    <x-algorithm-diagnostics :diagnostics="$diagnostics" :feature-keys="$trainingReport['keys'] ?? []" />
                @endforeach
                <p class="guide-help">Training uses all eligible examples within the configured history window. The validation minimum is not a history cap.</p>
                @if ($progress['source'])
                    <p>Dataset schema: <strong>{{ $progress['source']['schema'] }}</strong>. Labeled source rows: <strong>{{ isset($progress['source']['source_rows']) ? \App\Helpers\Decimal::format($progress['source']['source_rows']) : 'Not recorded' }}</strong>.</p>
                    @if (isset($progress['source']['action_rows']) && $progress['requirements_available'])
                        <x-intelligence-progress label="Finalized Action training rows" :value="$progress['source']['action_rows']" :target="$progress['minimum']" native />
                    @elseif (isset($progress['source']['usable_rows']) && $progress['requirements_available'])
                        <x-intelligence-progress label="Usable history at last training" :value="$progress['source']['usable_rows']" :target="$progress['minimum']" native />
                    @elseif (!$progress['requirements_available'])
                        <p>Training requirements are unavailable for this learner.</p>
                    @else
                        <p>Usable history after pattern exclusions was not recorded by this older model. Rebuild once to see the exact count.</p>
                    @endif
                    @if (($progress['source']['pattern_excluded_rows'] ?? 0) > 0)
                        <p>{{ \App\Helpers\Decimal::format($progress['source']['pattern_excluded_rows']) }} earlier rows were excluded to keep pattern predictions chronological.</p>
                    @endif
                    @if (($progress['source']['lead_lag_excluded_rows'] ?? 0) > 0)
                        <p>{{ \App\Helpers\Decimal::format($progress['source']['lead_lag_excluded_rows']) }} earlier rows were excluded so lead/lag evidence was validated before every downstream training decision.</p>
                    @endif
                    @if ($progress['requirements_available'])<p class="guide-help">With these model settings, {{ \App\Helpers\Decimal::format($progress['minimum']) }} contiguous, complete, usable rows permit the minimum validation sample; {{ \App\Helpers\Decimal::format($progress['full_fold_minimum']) }} permit a full tuning block. These estimates include label purging and the separate 20% holdout. Validation must still pass.</p>@endif
                    @if (array_sum($progress['source']['skipped'] ?? []) > 0)
                        <details><summary>Rows excluded from the last dataset</summary>
                            <ul class="intelligence-issues">
                                @foreach ($progress['source']['skipped'] as $reason => $count)
                                    @if ($count > 0)
                                        <li>{{ ucwords(str_replace('_', ' ', $reason)) }}: {{ \App\Helpers\Decimal::format($count) }}</li>
                                    @endif
                                @endforeach
                            </ul>
                        </details>
                    @endif
                @endif
                @if (\App\View\IntelligencePresentation::algorithm($trainingReport, 'outcome') === 'weighted_knn' && $progress['requirements_available'])
                    <h3>Informational Outcome K selection requirements</h3>
                    <p class="guide-help">These checks qualify the Outcome forecast independently. They do not block Action readiness or a trading recommendation.</p>
                    @if ($progress['tuning'])
                        <p>{{ ($trainingReport['outcome']['algorithmic']['k'] ?? $trainingReport['k'] ?? null) === null ? 'Closest candidate by number of passed checks' : 'Selected candidate' }}: K = {{ $progress['tuning']['k'] }}. All checks must pass for the same candidate.</p>
                        @include('markets.intelligence-gates', ['gates' => $progress['tuning']['gates']])
                    @else
                        <p>No tuning results are available yet.</p>
                    @endif
                    <h3>Outcome separate later-period validation</h3>
                    @if ($progress['holdout'])
                        @include('markets.intelligence-gates', ['gates' => $progress['holdout']])
                    @else
                        <p>Not evaluated: K selection must pass first.</p>
                    @endif
                @endif
                @if (($trainingReport['patterns'] ?? []) !== [])
                    <h3>Pattern training history</h3>
                    @foreach ($trainingReport['patterns'] as $type => $patternReport)
                        <x-intelligence-progress :label="ucwords(str_replace('_', ' ', $type)).' samples'" :value="$patternReport['samples']" :target="$progress['pattern_minimum']" />
                        <p class="guide-help">{{ match ($patternReport['status']) {
                            'validated' => 'Validated. A calibrated pattern model is available.',
                            'insufficient_samples' => 'More examples of this pattern are needed.',
                            'insufficient_chronological_classes' => 'The chronological blocks need enough rows and both completed and failed examples.',
                            'no_improvement_over_prior' => 'Validation did not improve on the prior baseline. More samples do not guarantee a passing model.',
                            default => 'Pattern validation is pending.',
                        } }}</p>
                    @endforeach
                @endif
                <p class="guide-help">Tuned parameters use earlier chronological folds. Later-period results come from a separate held-out block. Models retrain weekly, after successful backfill, and daily for eligible overlapping markets when lead/lag refresh is enabled.</p>
            </section>
            @if (auth()->user()->isOwner() && isset($trainingReport['build_performance']))
                @php
                    $performance = $trainingReport['build_performance'];
                    $stageLabels = [
                        'dataset_ms' => 'Dataset construction / loading',
                        'patterns_ms' => 'Pattern models',
                        'lead_lag_ms' => 'Lead / lag',
                        'knn_tuning_ms' => 'Outcome training and tuning',
                        'action_knn_ms' => 'Action training and tuning',
                        'holdout_ms' => 'Holdout validation',
                        'human_guidance_ms' => 'Human Outcome Training',
                        'candle_guidance_ms' => 'Human Action Training',
                        'persistence_ms' => 'Model persistence',
                    ];
                @endphp
                <section class="guide-panel">
                    <details>
                        <summary><strong>Build performance</strong></summary>
                        <dl>
                            @if (! empty($performance['started_at']))
                                <dt>Last model build</dt><dd><x-display-time :value="$performance['started_at']" /></dd>
                            @endif
                            <dt>Total intelligence build</dt><dd>{{ \App\Helpers\Decimal::format(($performance['total_ms'] ?? 0) / 1000, 2) }} s</dd>
                            @foreach ($stageLabels as $key => $label)
                                @if (isset($performance['stages'][$key]))
                                    <dt>{{ $label }}</dt><dd>{{ \App\Helpers\Decimal::format($performance['stages'][$key] / 1000, 2) }} s</dd>
                                @endif
                            @endforeach
                            @if (isset($performance['feature_replay']))
                                <dt>Feature replay</dt><dd>{{ \App\Helpers\Decimal::format(($performance['feature_replay']['duration_ms'] ?? 0) / 1000, 2) }} s</dd>
                                <dt>Ticker rows processed</dt><dd>{{ \App\Helpers\Decimal::format($performance['feature_replay']['rows_processed'] ?? 0) }}</dd>
                                <dt>Replay chunks</dt><dd>{{ \App\Helpers\Decimal::format($performance['feature_replay']['chunks'] ?? 0) }}</dd>
                                <dt>Started from checkpoint</dt><dd>{{ ($performance['feature_replay']['checkpoint_used'] ?? false) ? 'Yes' : 'No' }}</dd>
                            @endif
                        </dl>
                        <p class="guide-help">OWNER-only diagnostics for the latest completed training build. Timings are persisted in the model report and also emitted to the action/syslog stream.</p>
                    </details>
                </section>
            @endif
        @endif
    </section>
</x-layouts.app>
