@php
    $policy = $platform['policy'];
    $grants = collect($roles)->keyBy('host');
@endphp
<details id="worker-policy">
    <summary>Worker settings · revision {{ $platform['revision'] }}</summary>
    <p>Changes apply to new processes. Running jobs retain their original limits. Each queue timeout must leave at least 300 seconds before retry.</p>
    <form method="POST" action="{{ route('owner.worker-policy') }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="revision" value="{{ $platform['revision'] }}">
        <input type="hidden" name="scope" value="global">
        <div class="owner-scroll"><table class="owner-table">
            <thead><tr><th>Shared setting</th><th>Configured</th><th>Effective on this server</th></tr></thead>
            <tbody>
            @foreach(\App\Domain\Operations\WorkerPolicy::SETTINGS as $key => [$path,$label,$min,$max])
                @php
                    $effective = $key === 'retention' ? max(config($path),2*config('queue_management.workers.lease_seconds')) : (int)config($path);
                @endphp
                <tr>
                    <th><label for="policy-{{ $key }}">{{ $label }}</label></th>
                    <td>
                        @if($key === 'priority')
                            <select id="policy-priority" name="policy[settings][priority]">
                                <option value="1" @selected($policy['settings'][$key])>Enabled</option>
                                <option value="0" @selected(!$policy['settings'][$key])>Disabled</option>
                            </select>
                        @else
                            <input type="number" id="policy-{{ $key }}" required min="{{ $min }}" max="{{ $max }}" name="policy[settings][{{ $key }}]" value="{{ $policy['settings'][$key] }}">
                        @endif
                    </td>
                    <td>{{ $key === 'priority' ? ($effective ? 'Enabled' : 'Disabled') : $effective }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        <p>Archive imports accept up to {{ number_format($policy['archive_read_rows']) }} rows per part so older archives remain readable.</p>
        <h4>Queue defaults</h4>
        <div class="owner-scroll"><table class="owner-table">
            <thead><tr><th>Queue</th>@foreach(\App\Domain\Operations\WorkerPolicy::OPTIONS as [$label])<th>{{ $label }}</th>@endforeach<th>Effective retry (s)</th></tr></thead>
            <tbody>
            @foreach($policy['pools'] as $name=>$pool)
                <tr><th>{{ $name }}</th>
                @foreach(\App\Domain\Operations\WorkerPolicy::OPTIONS as $key=>[$label,$min,$max])
                    <td>
                    @if($key === 'empty')
                        <select aria-label="{{ $name }} {{ $label }}" name="policy[pools][{{ $name }}][empty]">
                            <option value="1" @selected($pool[$key])>Yes</option><option value="0" @selected(!$pool[$key])>No</option>
                        </select>
                    @else
                        <input type="number" aria-label="{{ $name }} {{ $label }}" required min="{{ $min }}" max="{{ $max }}" name="policy[pools][{{ $name }}][{{ $key }}]" value="{{ $pool[$key] }}">
                    @endif
                    </td>
                @endforeach
                <td>{{ config('queue.connections.'.\App\Domain\Operations\WorkerPolicy::connection($name).'.retry_after') }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        <button type="submit">Save shared worker settings</button>
    </form>
    @foreach($platform['nodes'] as $host=>$node)
        @php
            $resources = $policy['hosts'][$host] ?? \App\Domain\Operations\WorkerPolicy::defaults();
            $enabled = in_array('worker',explode(',',$node['roles']),true);
        @endphp
        <details>
            <summary>{{ $host }} · Process limits</summary>
            <form method="POST" action="{{ route('owner.worker-policy') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="revision" value="{{ $platform['revision'] }}">
                <input type="hidden" name="scope" value="host">
                <input type="hidden" name="host" value="{{ $host }}">
                <label>PHP memory per process (MiB) <input type="number" required min="64" max="1048576" name="policy[php]" value="{{ $resources['php'] }}"></label>
                <label>Reporting IP override <input name="policy[ip]" placeholder="Automatic" value="{{ $resources['ip'] }}"></label>
                <p>Zero processes disables a pool on this host. The effective count applies queue permissions before capacity and job checks.</p>
                <div class="owner-scroll"><table class="owner-table">
                    <thead><tr><th>Queue</th>@foreach(\App\Domain\Operations\WorkerPolicy::RESOURCES as [$label])<th>{{ $label }}</th>@endforeach<th>Effective count</th></tr></thead>
                    <tbody>
                    @foreach($resources['queues'] as $name=>$limits)
                        <tr><th>{{ $name }}</th>
                            @foreach(\App\Domain\Operations\WorkerPolicy::RESOURCES as $key=>[$label,$min,$max])
                                <td><input type="number" aria-label="{{ $host }} {{ $name }} {{ $label }}" required min="{{ $min }}" max="{{ $max }}" name="policy[queues][{{ $name }}][{{ $key }}]" value="{{ $limits[$key] }}"></td>
                            @endforeach
                            <td>{{ $enabled && ($platform['workers'] <= 1 || in_array($name,$grants[$host]['queues'] ?? [],true)) ? $limits['count'] : 0 }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <button type="submit">Save process limits for {{ $host }}</button>
            </form>
        </details>
    @endforeach
</details>
