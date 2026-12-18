@php
    $choices = array_flip($active);
    $rows = [];
    foreach ($commercialMarkets as $market) {
        $label = $market->exchange_class.' · '.$market->symbol;
        $rows[$label] = $market->id;
    }
    foreach ($eligible as $label) {
        $rows[$label] ??= null;
    }
    $pinned = $active[$account->fallback_market_id] ?? null;
    if ($pinned !== null) {
        $rows = [$pinned => $rows[$pinned] ?? null] + $rows;
    }
    $position = 0;
@endphp
<style>
    #renewals { scroll-margin-top:5rem }
    #renewals ol { list-style:none; padding:0; margin:1rem 0 }
    #renewals li,.renew-heading { display:grid; grid-template-columns:3rem minmax(0,1fr) 5rem 5rem; align-items:center; text-align:center; padding:.3rem 0; border-bottom:1px solid #8884 }
    #renewals strong { text-align:left; overflow-wrap:anywhere }
    #renewals li[draggable] { cursor:grab }
    #renewals li button { width:2.4rem; height:2.6rem; font-size:1.3rem; cursor:pointer; border-radius:.4rem }
    #renewals li button:hover,#renewals li button:focus-visible { background:#8882 }
    #renewals li button:disabled { cursor:default; opacity:.3 }
    #renewals li[data-pinned] { background:#eab30812 }
    #renewals li[data-pinned] button { color:#ffd22d; opacity:1; text-shadow:0 0 2px #754a00 }
    #renewals .moving { opacity:.5 }
    .renew-heading { font-size:.8rem; font-weight:600 }
    @media(max-width:480px) {
        #renewals li,.renew-heading { grid-template-columns:1.6rem minmax(0,1fr) 4rem 4.8rem; font-size:.8rem }
    }
</style>
<section class="guide-panel" id="renewals">
    <h2>{{ __('Credits') }} · {{ $creditBalance }}</h2>
    <p class="guide-help">{{ __('Paid market hours remain valid when the balance reaches zero. Paper and live markets use the same hourly credits.') }}</p>
    <h3>{{ __('Renewal priority') }}</h3>
    <p>{{ __('Fallback market: select a star to save your choice and move it to priority 1. It stays available in Free mode. With zero credits you can change it once every 24 hours.') }}</p>
    @if ($rows)
        <p class="guide-help">{{ __('Drag the other markets or use the arrows, then save. A dash means the Client has yet to claim the market.') }}</p>
        <form method="post" action="{{ route('subscription.priority') }}">
            @csrf
            <div class="renew-heading" aria-hidden="true"><span>#</span><strong>{{ __('Market') }}</strong><span>{{ __('Fallback') }}</span><span>{{ __('Move') }}</span></div>
            <ol id="renew-list">
                @foreach ($rows as $label => $accessId)
                    @php
                        $id = $choices[$label] ?? null;
                        $selected = $label === $pinned;
                    @endphp
                    <li @if ($selected) data-pinned @elseif ($accessId) draggable="true" @endif>
                        <span data-position>{{ $selected || $accessId ? ++$position : '–' }}</span>
                        <strong>{{ $label }}
                            @if ($accessId)
                                <input type="hidden" name="order[]" value="{{ $accessId }}">
                            @else
                                <small>{{ __('Unclaimed') }}</small>
                            @endif
                        </strong>
                        <span>
                            <button type="submit" formaction="{{ route('subscription.fallback') }}" name="market_id" value="{{ $id }}"
                                aria-label="{{ __('Fallback market') }} · {{ $label }}" aria-pressed="{{ $selected ? 'true' : 'false' }}"
                                @disabled($selected || !isset($eligible[$id]))>{{ $selected ? '★' : '☆' }}</button>
                        </span>
                        <span>@if ($accessId && !$selected)<button type="button" data-step="-1" aria-label="{{ __('Move :market up', ['market' => $label]) }}">↑</button><button type="button" data-step="1" aria-label="{{ __('Move :market down', ['market' => $label]) }}">↓</button>@endif</span>
                    </li>
                @endforeach
            </ol>
            @if ($commercialMarkets->isNotEmpty())
                <button class="guide-button">{{ __('Save credit priority') }}</button>
            @endif
        </form>
    @else
        <p>{{ __('Follow a ready market to choose a fallback.') }}</p>
    @endif
</section>
<script>
(() => {
    const list = document.getElementById('renew-list');
    if (!list) return;
    const movable = row => row?.matches('li[draggable="true"]');
    function refresh() {
        Array.from(list.children).forEach((row, index) => {
            if (!movable(row)) return;
            row.querySelector('[data-position]').textContent = index + 1;
            row.querySelector('[data-step="-1"]').disabled = !movable(row.previousElementSibling);
            row.querySelector('[data-step="1"]').disabled = !movable(row.nextElementSibling);
        });
    }
    refresh();
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-step]');
        if (!button) return;
        const row = button.closest('li');
        if (button.dataset.step === '-1') row.previousElementSibling.before(row);
        else row.nextElementSibling.after(row);
        refresh();
        (button.disabled ? row.querySelector('[data-step]:enabled') : button)?.focus();
    });
    let dragged;
    list.addEventListener('dragstart', event => {
        const row = event.target.closest('li');
        if (!movable(row)) return event.preventDefault();
        dragged = row;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', row.querySelector('strong').textContent);
        row.classList.add('moving');
    });
    list.addEventListener('dragover', event => {
        if (dragged && movable(event.target.closest('li'))) event.preventDefault();
    });
    list.addEventListener('drop', event => {
        if (!dragged) return;
        event.preventDefault();
        const target = event.target.closest('li');
        if (!movable(target) || target === dragged) return;
        if (dragged.offsetTop < target.offsetTop) target.after(dragged);
        else target.before(dragged);
        refresh();
    });
    list.addEventListener('dragend', () => {
        dragged?.classList.remove('moving');
        dragged = null;
    });
})();
</script>
