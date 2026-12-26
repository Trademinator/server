<x-owner.layout title="Queue backlog">
    @if(config('platform.distributed'))
        <section class="owner-panel" id="release-integrity">
            <h2>Release integrity</h2>
            <p>Published release <code>{{ $published ? substr($published, 0, 12) : 'Unpublished' }}</code>. Checks older than three minutes are stale.</p>
            <div class="owner-scroll">
                <table class="owner-table">
                    <thead><tr><th>Node</th><th>Status</th><th>Local</th><th>Last verified</th><th>Last success (UTC)</th><th>Checked (UTC)</th><th>Duration</th></tr></thead>
                    <tbody>
                    @foreach($platform['nodes'] as $hostname => $node)
                        @php
                            $check = $verifications->get($hostname);
                            $state = $check->reason ?? 'PENDING';
                            if ($state === 'OK' && $check->verified_digest !== $published) {
                                $state = 'RELEASE_CHANGED';
                            }
                            $stale = $check && now()->subMinutes(3)->gt($check->checked_at);
                        @endphp
                        <tr><td>{{ $hostname }}</td>
                            <td>@if($state !== 'OK' || $stale)<strong role="status">{{ $stale ? 'STALE · ' : '' }}{{ $state }}</strong>@else OK @endif</td>
                            <td>{{ substr($check->local_digest ?? '—', 0, 12) }}</td>
                            <td>{{ substr($check->verified_digest ?? '—', 0, 12) }}</td>
                            <td>{{ $check->verified_at ?? '—' }}</td><td>{{ $check->checked_at ?? '—' }}</td>
                            <td>{{ $check ? $check->duration_ms.' ms' : '—' }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <details><summary>Recent SQL publications</summary>
                <ol>@foreach($publications as $item)
                    <li>{{ $item->created_at }} UTC · {{ $item->hostname }} · <code>{{ substr($item->digest, 0, 12) }}</code></li>
                @endforeach</ol>
            </details>
        </section>
    @endif
    <section class="owner-panel" id="queue-backlog"><h2>Queue backlog</h2>
        <p class="owner-muted">Configured queue connection: {{ $queueDriver }}. Monitored connections: {{ implode(', ', $queueBacklog['connections']) ?: 'None' }}.</p>
        @foreach($queueBacklog['notices'] as $notice)<p class="owner-muted">{{ $notice }}</p>@endforeach
        @foreach($queueBacklog['errors'] as $error)<p role="status">{{ $error }} Backlog counts may be incomplete.</p>@endforeach
        <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Connection / backend</th><th>Queue</th><th>Waiting</th><th>Delayed</th><th>Reserved</th><th>Total</th><th>Oldest waiting job</th></tr></thead><tbody>
            @forelse($queueBacklog['rows'] as $queue)
                <tr>
                    <td>{{ $queue['connection'] }} / {{ $queue['driver'] }}</td>
                    <td>@if($queue['driver'] === 'redis')<a href="{{ route('owner.queue-jobs.index', ['connection' => $queue['connection'], 'queue' => $queue['queue']]) }}">{{ $queue['queue'] }}</a>@else{{ $queue['driver'] === 'sqs' ? basename($queue['queue']) : $queue['queue'] }}@endif</td>
                    @foreach(['waiting', 'delayed', 'reserved'] as $state)
                        <td>@if($queue['driver'] === 'redis')<a href="{{ route('owner.queue-jobs.index', ['connection' => $queue['connection'], 'queue' => $queue['queue'], 'state' => $state]) }}">{{ $queue[$state] }}</a>@else{{ $queue[$state] }}@endif</td>
                    @endforeach
                    <td>{{ $queue['total'] }}</td>
                    <td>@if($queue['oldest'] !== null)<x-display-time :value="$queue['oldest']" unit="seconds" />@else—@endif</td>
                </tr>
            @empty
                <tr><td colspan="7">{{ $queueBacklog['errors'] === [] ? 'No queued jobs in the monitored connections.' : 'Queue backlog could not be fully read.' }}</td></tr>
            @endforelse
        </tbody></table></div>
        <p class="owner-muted">Reserved jobs have been claimed by a worker. Oldest-job times are shown when available.@if(collect($queueBacklog['rows'])->contains('driver', 'sqs')) SQS counts are approximate.@endif</p>
        <section id="workers">
            <h3>Workers</h3>
                @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
                @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
            @include('owner.worker-policy')
            <h4>Shared training limits</h4>
            <p class="owner-muted">All values are in seconds. Each algorithm run has its own budget. A minimum of zero uses the calculated limit. Changes leave existing reservations intact.</p>
            <form method="POST" action="{{ route('owner.queue-training') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="revision" value="{{ $platform['revision'] }}">
                @foreach(\App\Domain\Operations\TrainingSettings::FIELDS as $key => $label)
                    <label>{{ $label }} <input type="number" name="{{ $key }}" min="{{ str_ends_with($key,'_floor') ? 0 : 60 }}" required value="{{ $platform['training'][$key] }}"></label>
                @endforeach
                <button type="submit">Save training limits</button>
            </form>
            @php $limits = \App\Domain\Operations\TrainingSettings::limits($platform['training']); @endphp
            <p class="owner-muted">Maximum runs {{ array_sum($limits['runs']) }} · Job timeout {{ number_format($limits['job_timeout']) }} s · Redis retry {{ number_format($limits['redis_retry_after']) }} s</p>
            @if($platform['nodes'])
                <h4>Node settings · {{ $platform['workers'] }} registered workers · {{ $platform['workers'] > 1 ? 'Distributed' : 'Standalone' }}</h4>
                <p class="owner-muted">Scheduler ranks are automatic. Only intermittent workers use the predicted duration limit. Clear all roles to retire a node. Changing the worker count across the standalone boundary requires a coordinated cutover.</p>
                @foreach($platform['nodes'] as $profile)
                    @if(in_array('worker', explode(',', $profile['roles']), true))
                        @php $sample = $benchmarks[$profile['hostname']] ?? null; @endphp
                        <details>
                            <summary>{{ $profile['hostname'] }} · {{ !$sample ? 'Awaiting calibration' : ($sample['provisional'] ? 'Provisional' : 'Calibrated') }} @if($profile['benchmark_request'] ?? null) · Requested @endif</summary>
                            @if($sample)
                                <p>Reference v{{ $sample['version'] }} · <x-display-time :value="$sample['at']" unit="seconds" /> · Automatic grade {{ $sample['grade'] }} · Single {{ $sample['speed'] }}× · Parallel {{ $sample['parallel'] ?? 'pending' }} ({{ $sample['width'] }} processes)</p>
                                <p>Redis {{ number_format($sample['redis_ms'], 3) }} ms · Storage marker {{ isset($sample['storage_ms']) ? number_format($sample['storage_ms'], 3).' ms' : 'unavailable' }} · Median deviation up to {{ number_format(100*$sample['probe']['noise'],1) }}%</p>
                                <ul>@foreach($sample['probe']['milliseconds'] as $operation=>$duration)<li>{{ ucfirst($operation) }} · {{ $duration }} ms</li>@endforeach</ul>
                            @endif
                            <form method="POST" action="{{ route('owner.worker-benchmark') }}">
                                @csrf
                                <input type="hidden" name="host" value="{{ $profile['hostname'] }}">
                                <button type="submit">Request benchmark for {{ $profile['hostname'] }}</button>
                            </form>
                        </details>
                    @endif
                    <form method="POST" action="{{ route('owner.queue-profile') }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="host" value="{{ $profile['hostname'] }}">
                        <input type="hidden" name="revision" value="{{ $platform['revision'] }}">
                        <fieldset>
                            <legend>{{ $profile['hostname'] }} @if($profile['scheduler_rank']) · Scheduler #{{ $profile['scheduler_rank'] }} @endif</legend>
                            @foreach(\App\Domain\Operations\PlatformRegistry::ROLES as $roleName)
                                <label><input type="checkbox" name="roles[]" value="{{ $roleName }}" @checked(in_array($roleName,explode(',',$profile['roles']),true))> {{ $roleName }}</label>
                            @endforeach
                            <label>Availability <select name="availability">
                                @foreach(['stable','intermittent'] as $availability)
                                    <option @selected($profile['availability']===$availability)>{{ $availability }}</option>
                                @endforeach
                            </select></label>
                            <label>Max predicted seconds <input name="max_seconds" type="number" min="1" max="99999" required value="{{ $profile['max_seconds'] }}"></label>
                            <label>Capacity <select name="grade">
                                @foreach(['auto','1','2','3','4','5'] as $grade)
                                    <option @selected($profile['grade']===$grade)>{{ $grade }}</option>
                                @endforeach
                            </select></label>
                            <button type="submit">Save profile</button>
                        </fieldset>
                    </form>
                @endforeach
            @endif
            @if(config('platform.distributed'))
                <h4>Worker queue permissions</h4>
                <p class="owner-muted">Each host checks every pool. Changes apply on the next poll. Active jobs finish normally. Clear every box to disable new claims on a host.</p>
                <div class="owner-scroll"><table class="owner-table">
                    <thead><tr><th>Host</th>@foreach($pools as $name)<th>{{ $name }}</th>@endforeach<th>Action</th></tr></thead>
                    <tbody>
                    @foreach($roles as $role)
                        @php $formId = 'worker-role-'.$loop->index; @endphp
                        <tr>
                            <th scope="row">{{ $role['host'] }}</th>
                            @foreach($pools as $pool => $name)
                                <td><input form="{{ $formId }}" type="checkbox" name="queues[]" value="{{ $pool }}"
                                    aria-label="{{ $role['host'] }} {{ $name }}" @checked(in_array($pool,$role['queues'],true))></td>
                            @endforeach
                            <td><form id="{{ $formId }}" method="POST" action="{{ route('owner.queue-assignments') }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="host" value="{{ $role['host'] }}">
                                <input type="hidden" name="revision" value="{{ $role['revision'] }}">
                                <button type="submit">Save {{ $role['host'] }}</button>
                            </form></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <h4>Scheduler preference</h4>
                @foreach($schedulers as $rank => $scheduler)
                    <p>{{ $rank }} · {{ $scheduler['host'] ?? 'No heartbeat' }}
                        @if(isset($scheduler['seen']))
                            · {{ now()->timestamp - $scheduler['seen'] > 120 ? 'Overdue' : 'Online' }}
                            · Release {{ $scheduler['release'] }}
                            · Last poll <x-display-time :value="$scheduler['seen']" unit="seconds" />
                            @if(isset($scheduler['last_start'])) · Last shared task start <x-display-time :value="$scheduler['last_start']" unit="seconds" />@endif
                        @endif
                    </p>
                @endforeach
                <p>Draining pauses new claims on all queues for one hour. Active work keeps its reservation.</p>
                @foreach($drains as $host => $draining)
                    <form method="POST" action="{{ route('owner.queue-host') }}">
                        @csrf
                        <input type="hidden" name="host" value="{{ $host }}">
                        <button type="submit" name="action" value="{{ $draining ? 'resume' : 'drain' }}">{{ $draining ? 'Resume' : 'Drain' }} {{ $host }}</button>
                    </form>
                @endforeach
                @if($metrics)
                    <p>Request processing and enqueue-to-start delay in milliseconds, up to 256 latest samples per series</p>
                    <table class="owner-table"><thead><tr><th>Series</th><th>Samples</th><th>Median</th><th>95th percentile</th></tr></thead><tbody>
                    @foreach($metrics as $series => $values)
                        <tr><td>{{ $series }}</td><td>{{ $values['n'] }}</td><td>{{ $values['p50'] }}</td><td>{{ $values['p95'] }}</td></tr>
                    @endforeach
                    </tbody></table>
                @endif
            @endif
            <p class="owner-muted">Heartbeats show worker contact. Progress shows the last reported job checkpoint; a busy algorithm may continue between checkpoints. Lost contact does not requeue or cancel a running job.</p>
            @if($workerError)<p role="status">{{ $workerError }}</p>@endif
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Host / IP</th><th>Worker / slot</th><th>Queues</th><th>Status</th><th>Current job</th><th>Last heartbeat</th><th>Last progress</th></tr></thead><tbody>
                @forelse($workers as $worker)
                    <tr>
                        <td>{{ $worker['hostname'] }}<br>{{ $worker['ip'] }}
                            @if($capacity = $worker['capacity'] ?? null)
                                <br>E{{ $capacity['grade'] }} · {{ $capacity['speed'] }}× · {{ $capacity['cores'] }} CPUs @if(isset($capacity['available'])) · {{ $capacity['available'] }} MiB free · {{ $capacity['busy'] ? 'Busy' : 'Normal load' }} @endif
                                <br>{{ $capacity['availability'] }} @if($capacity['limit'] ?? null) ≤ {{ $capacity['limit'] }}s @endif
                                <br>Release {{ $capacity['release'] ?? 'unknown' }}
                            @endif
                        </td>
                        <td><code>{{ $worker['worker_id'] }}</code><br>PID {{ $worker['pid'] ?? '—' }} · Slot {{ $worker['slot'] }}</td>
                        <td>{{ $worker['connection'] }}<br>{{ is_array($worker['queues']) ? implode(', ', $worker['queues']) : $worker['queues'] }}</td>
                        <td>{{ ucfirst(str_replace('_', ' ', $worker['status'])) }}<br>{{ ucfirst(str_replace('_', ' ', $worker['state'])) }}</td>
                        <td>@if($worker['job'] ?? null)
                            {{ class_basename($worker['job']['name'] ?? 'Job') }}<br>
                            @if(isset($worker['job']['effort'])) E{{ $worker['job']['effort'] }} · predicted {{ $worker['job']['seconds'] }}s · elapsed {{ max(0, now()->timestamp - $worker['job']['started_at']) }}s<br>@endif
                            @if(($worker['job']['uuid'] ?? null) && ($worker['job']['queue'] ?? null))
                                <a href="{{ route('owner.queue-jobs.show', ['job' => $worker['job']['uuid'], 'connection' => $worker['job']['connection'] ?? $worker['connection'], 'queue' => $worker['job']['queue']]) }}"><code>{{ $worker['job']['uuid'] }}</code></a>
                            @else<code>{{ $worker['job']['uuid'] ?? '—' }}</code>@endif
                            @if($worker['job']['started_at'] ?? null)<br>Started <x-display-time :value="$worker['job']['started_at']" unit="seconds" />@endif
                        @else—@endif</td>
                        <td>@if($worker['heartbeat_at'] ?? null)<x-display-time :value="$worker['heartbeat_at']" unit="seconds" />@else—@endif</td>
                        <td>{{ $worker['last_stage'] ?? '—' }}@if($worker['last_progress_at'] ?? null)<br><x-display-time :value="$worker['last_progress_at']" unit="seconds" />@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7">{{ $workerError ? 'Worker records could not be read.' : 'No managed worker activity recorded yet.' }}</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
        <h3>Recent recorded job failures</h3><div class="owner-scroll"><table class="owner-table"><thead><tr>
            @foreach (['uuid' => 'Job UUID', 'connection' => 'Connection / queue', 'exception' => 'Exception', 'failed_at' => 'Failed at'] as $column => $label)
                @php
                    $nextDirection = $failedSort === $column ? ($failedDirection === 'asc' ? 'desc' : 'asc') : ($column === 'failed_at' ? 'desc' : 'asc');
                    $url = route('owner.queue-backlog', array_replace($failedFilters, ['failed_sort' => $column, 'failed_direction' => $nextDirection])).'#queue-backlog';
                @endphp
                <th scope="col" @if ($failedSort === $column) aria-sort="{{ $failedDirection === 'asc' ? 'ascending' : 'descending' }}" @endif>
                    <a href="{{ $url }}"
                       aria-label="Sort by {{ $label }}, {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}"
                       title="Sort by {{ $label }}">
                        {{ $label }} <span aria-hidden="true">{{ $failedSort === $column ? ($failedDirection === 'asc' ? '↑' : '↓') : '↕' }}</span>
                    </a>
                </th>
            @endforeach
            <th scope="col">Exchange</th><th scope="col">Market</th><th scope="col">Period</th>
            <th scope="col">Actions</th>
        </tr></thead><tbody>
            @forelse($failed as $job)
                <tr>
                    <td><code>{{ $job->uuid }}</code></td>
                    <td>{{ $job->connection }} / {{ $job->queue }}</td>
                    <td><code>{{ $job->exception_name }}</code></td>
                    <td><x-display-time :value="$job->failed_at" /></td>
                    <td>{{ $job->market_exchange ?? '—' }}</td>
                    <td>{{ $job->market_symbol ?? '—' }}</td>
                    <td>{{ $job->market_period ?? '—' }}</td>
                    <td><x-owner.failed-job-actions :job="$job->uuid" :view="true" /></td>
                </tr>
            @empty
                <tr><td colspan="8">No recorded failures.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>
</x-owner.layout>
