@props([
    'ariaLabel' => 'Candlestick chart',
    'canvasClass' => 'dashboard-chart',
    'status' => 'Loading chart…',
    'legend' => '',
    'showStatus' => true,
    'showLegend' => true,
    'refresh' => false,
    'fit' => false,
    'earliest' => false,
    'serverSignals' => false,
    'humanTraining' => false,
    'clientActivity' => false,
    'autoRefresh' => false,
    'actionDecisions' => false,
    'outcomeDecisions' => false,
    'newsIntelligence' => false,
])

<div {{ $attributes }}>
    @if ($refresh || $fit || $earliest || $serverSignals || $humanTraining || $clientActivity || $autoRefresh || $actionDecisions || $outcomeDecisions || $newsIntelligence)
        <div class="flex flex-wrap items-center gap-4 my-3">
            @if ($refresh)<button type="button" class="dashboard-button" data-refresh>Refresh chart</button>@endif
            @if ($fit)<button type="button" class="dashboard-button" data-fit>Fit candles</button>@endif
            @if ($earliest)<button type="button" class="dashboard-button" data-earliest>Earliest data</button>@endif
            @if ($serverSignals)<label><input type="checkbox" data-markers checked> Show Server decisions</label>@endif
            @if ($actionDecisions)<label><input type="checkbox" data-action-decisions> Show Action decisions</label>@endif
            @if ($outcomeDecisions)<label><input type="checkbox" data-outcome-decisions> Show Outcome decisions</label>@endif
            @if ($newsIntelligence)<label><input type="checkbox" data-news-intelligence checked> Show news intelligence</label>@endif
            @if ($humanTraining)<label><input type="checkbox" data-human-training> Show my Action Training labels</label>@endif
            @if ($clientActivity)<label><input type="checkbox" data-client-activity checked> Show Client activity</label>@endif
            @if ($autoRefresh)<label><input type="checkbox" data-auto checked> Refresh every minute</label>@endif
        </div>
    @endif

    @if ($showStatus)<p class="guide-help" role="status" aria-live="polite" data-status>{{ $status }}</p>@endif
    @if ($showLegend)<p class="guide-help" data-legend>{{ $legend }}</p>@endif

    @if ($newsIntelligence)
        <details data-scheduled-panel hidden><summary>📅 Scheduled events · shadow forecasts</summary><section data-event-calendar aria-label="Scheduled events"></section></details>
        <div class="dashboard-chart-wrap">
            <div class="{{ $canvasClass }}" data-canvas role="img" aria-label="{{ $ariaLabel }}"></div>
            <div class="dashboard-news-tooltip" data-news-tooltip role="status" hidden></div>
        </div>
    @else
        <div class="{{ $canvasClass }}" data-canvas role="img" aria-label="{{ $ariaLabel }}"></div>
    @endif
    {{ $slot }}

    @if ($earliest)
        <p class="guide-help" data-history-status role="status" aria-live="polite"></p>
        <button type="button" class="dashboard-button" data-history-retry hidden>Retry loading candles</button>
    @endif
</div>
