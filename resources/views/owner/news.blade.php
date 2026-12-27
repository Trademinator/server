<x-owner.layout title="News Intelligence">
    <section class="owner-panel">
        <h2>Rollout · {{ config('news.mode') }}</h2>
        <p>News can request an additional check. Action Intelligence evaluates the current market. Regular checks continue.</p>
        @forelse($snapshot['warnings'] ?? [] as $warning)
            <p class="owner-warning">{{ $warning }}</p>
        @empty
            @unless($snapshot)<p>No measurements yet. Run the baseline before starting observation.</p>@endunless
        @endforelse
        @if($snapshot)
            <p>{{ $snapshot['profiles'] }} profiled workers · {{ $snapshot['models'] }} promoted models · {{ $snapshot['pilots'] }} pilot subscriptions</p>
            <h3>Last 24 hours</h3>
            <p>@foreach($snapshot['funnel'] as $key=>$n) {{ $n }} {{ $key }} · @endforeach
                {{ $snapshot['delivery']['checked'] }} checks completed</p>
            <details><summary>Delivery, rollout days and platform measurements</summary>
                <pre>{{ json_encode($snapshot, JSON_PRETTY_PRINT) }}</pre>
            </details>
        @endif
        <details><summary>Start and monitor a pilot</summary>
            <p>Start the worker baseline below while News is off. After a full day, review coverage with <code>trademinator:news-baseline --report</code> and save it with <code>trademinator:news-baseline --freeze</code>. Run <code>trademinator:news-benchmark --algorithm=naive_bayes</code> and repeat for softmax, weighted_knn, decision_tree, random_forest and neural_network on tournament workers.</p>
            <p>Start with NEWS_MODE=observe. Review feed health, add reviewed negative sources and use <code>trademinator:news-outcomes estimate</code> before enabling NEWS_DOWNLOADS. Set NEWS_PARTIAL_HISTORY=true only if incomplete coverage is acceptable for training. Rebuild eligibility after coverage changes.</p>
            <p>Review seven days in shadow, then 30 days in paper and an extended 90-day pilot. Only subscriptions listed in NEWS_PILOTS can receive requests. Live checks also require Client opt-in. Refresh cached configuration and restart workers after changes. Set NEWS_MODE=off to stop.</p>
        </details>
    </section>
    <section class="owner-panel">
        <h2>Worker resources</h2>
        @if($measurement['baseline'] || $measurement['mode'] === 'off')
            <form method="POST" action="{{ route('owner.news.review') }}">
                @csrf
                <input type="hidden" name="operation" value="baseline">
                <button type="submit" name="enabled" value="{{ $measurement['baseline'] ? 0 : 1 }}">
                    {{ $measurement['baseline'] ? 'Stop baseline' : 'Start baseline' }} on all workers
                </button>
            </form>
        @endif
        @if($measurement['mode'] !== 'off')
            <p>Resource monitoring runs automatically while News is active.</p>
        @elseif($measurement['baseline'])
            <p>Collecting a baseline across all workers. News remains off.</p>
        @endif
        @if($measurement['workers'])
            <p>Last sample · {{ gmdate('Y-m-d H:i', $measurement['sampled_at']) }} UTC
                @if($measurement['sampled_at'] < now()->timestamp - 180) · <strong>Stale</strong> @endif
            </p>
            <div class="owner-scroll"><table class="owner-table">
                <thead><tr><th>Worker</th><th>CPU</th><th>Memory used / total (MiB)</th><th>Disk used / total (GiB)</th></tr></thead>
                <tbody>
                @foreach($measurement['workers'] as $host => $sample)
                    <tr><td>{{ $host }}</td>
                    @if($sample === null)
                        <td colspan="3">No sample</td>
                    @else
                        <td>{{ isset($sample['cpu_pct']) ? $sample['cpu_pct'].'%' : '—' }}</td>
                        <td>{{ isset($sample['memory_pct']) ? number_format($sample['memory_used_mib']).' / '.number_format($sample['memory_total_mib']).' ('.$sample['memory_pct'].'%)' : '—' }}</td>
                        <td>{{ isset($sample['disk_pct']) ? number_format($sample['disk_used_mib'] / 1024, 1).' / '.number_format($sample['disk_total_mib'] / 1024, 1).' ('.$sample['disk_pct'].'%)' : '—' }}</td>
                    @endif
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p>CPU needs two consecutive readings. Disk usage covers the filesystem holding each worker’s local framework storage.</p>
        @else
            <p>No worker samples yet.</p>
        @endif
    </section>
    <section class="owner-panel">
        <h2>Latest tournaments</h2>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Run</th><th>Period</th><th>Target</th><th>State</th><th>Leader</th><th>Reason</th></tr></thead>
            <tbody>@foreach($runs as $run)<tr>@foreach($run as $field)<td>{{ $field }}</td>@endforeach</tr>@endforeach</tbody>
        </table></div>
    </section>
    <section class="owner-panel">
        <h2>Source health</h2>
        <form class="owner-filters" method="POST" action="{{ route('owner.news.review') }}">
            @csrf<input type="hidden" name="operation" value="add">
            <label>Feed URL <input type="url" name="url" required></label>
            <label>Family <select name="family">@foreach(['project','exchange','publication','negative'] as $family)<option>{{ $family }}</option>@endforeach</select></label>
            <label><input type="checkbox" name="trusted" value="1"> Use reviewed source labels for training</label>
            <button type="submit">Add feed</button>
        </form>
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Publisher</th><th>Family</th><th>Health</th><th>Failures</th><th>Collection</th></tr></thead>
        <tbody>@foreach($sources as $source)
            <tr><td>{{ parse_url($source->url,PHP_URL_HOST) }} · {{ $source->id }}</td><td>{{ $source->family }} · {{ $source->kind }}</td><td>{{ $source->status }}</td>
                <td>{{ $source->failures }}</td><td><form method="POST" action="{{ route('owner.news.review') }}">@csrf
                    <input type="hidden" name="operation" value="source"><input type="hidden" name="id" value="{{ $source->id }}">
                    <button name="enabled" value="{{ $source->enabled ? 0 : 1 }}">{{ $source->enabled ? 'Pause' : 'Enable' }}</button>
                </form></td></tr>
        @endforeach</tbody></table></div>{{ $sources->links() }}
    </section>
    <section class="owner-panel">
        <h2>Article review</h2>
        <p><a href="{{ route('owner.news') }}">All reports</a> · <a href="{{ route('owner.news',['label'=>'unknown']) }}">Unlabelled</a></p>
        <p>Select a group to review its articles. Leave the event field empty to match again, enter an event UUID to merge or type new to split.</p>
        @foreach($articles as $article)
            <p><a target="_blank" rel="noopener noreferrer" href="{{ $article->url }}">{{ $article->title }}</a>
                @if($article->event_id)<a href="{{ route('owner.news',['event'=>$article->event_id]) }}">{{ $article->event_id }}</a>@endif</p>
            <form class="owner-filters" action="{{ route('owner.news.review') }}" method="POST">
                @csrf<input type="hidden" name="operation" value="article"><input type="hidden" name="id" value="{{ $article->id }}">
                <label>Relevance <select name="label">@foreach(['unknown','relevant','irrelevant'] as $label)<option @selected($article->label===$label)>{{ $label }}</option>@endforeach</select></label>
                <label>Event <input name="event" maxlength="36"></label><button type="submit">Save correction</button>
            </form>
        @endforeach
        {{ $articles->links() }}
    </section>
</x-owner.layout>
