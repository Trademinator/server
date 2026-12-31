<x-owner.layout title="Server settings">
    <section class="owner-panel">
        <h2>Trademinator configuration</h2>
        <p>Each save changes one setting across the platform. Reset removes that override and restores the code default. Restart long-running workers after a change. Follow the platform publish and check procedure for release changes.</p>
        <p class="owner-muted">Worker pools, training budgets and queue limits are in <a href="{{ route('owner.queue-backlog') }}">Queue backlog</a>. Manage the news baseline in <a href="{{ route('owner.news') }}">News Intelligence</a>. Laravel connections and credentials stay in .env.</p>
    </section>
    @foreach($sections as $group => $fields)
        <details class="owner-panel" @if(isset($fields[session('editing')])) open @endif>
            <summary><strong>{{ str($group)->replace('_', ' ')->headline() }}</strong> · {{ count($fields) }} settings</summary>
            @if($group === 'intelligence')
                <p>The earlier of the period limit and the seconds limit sets the signal expiry, measured from the candle close. Model replacement is independent.</p>
            @elseif($group === 'operations')
                <p>Use comma-separated UUIDs for additional owners. Keep yourself as an owner. Enter explicit proxy IP addresses or CIDR ranges before enabling reverse proxy mode.</p>
            @elseif($group === 'scheduled')
                <p>Use HTTPS endpoints or enter false to disable a chain. Separate discovery URLs with commas.</p>
            @endif
            @foreach($fields as $key => $field)
                <form class="my-4 flex flex-wrap items-end gap-3 border-b border-current/10 pb-4" method="POST" action="{{ route('owner.server-settings.update') }}" autocomplete="off">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="key" value="{{ $key }}">
                    <input type="hidden" name="revision" value="{{ $revision }}">
                    <div class="min-w-0 grow">
                        <label for="setting-{{ $key }}" class="block font-semibold">{{ $field['label'] }}</label>
                        <span class="owner-muted break-all">{{ $key }} · {{ $field['saved'] ? 'Override' : 'Default' }}</span>
                        <div class="owner-muted break-all">Default {{ $field['default'] === '' ? ($key === 'REVERSE_PROXY_ENABLED' ? 'automatic' : 'unset') : $field['default'] }}</div>
                        @if($field['bounds'])
                            <div class="{{ $field['outside'] ? 'owner-warning' : 'owner-muted' }}">
                                {{ $field['outside'] ? 'Imported value outside editor limits. ' : '' }}{{ $field['step'] === '1' ? 'Whole number' : 'Number' }} from {{ $field['bounds'][0] }} to {{ $field['bounds'][1] }}
                            </div>
                        @endif
                        @if($field['choices'])
                            <select id="setting-{{ $key }}" name="value" class="mt-2 w-full rounded border p-2" required>
                                @if(!in_array($field['value'], $field['choices'], true))
                                    <option value="" selected disabled>{{ $field['value'] ?: 'Choose a value' }}</option>
                                @endif
                                @foreach($field['choices'] as $choice)
                                    <option @selected($field['value'] === $choice) value="{{ $choice }}">{{ $choice }}</option>
                                @endforeach
                            </select>
                        @else
                            <input id="setting-{{ $key }}" name="value" required class="mt-2 w-full rounded border p-2"
                                @if($field['private']) type="password" autocomplete="new-password" placeholder="Enter a replacement"
                                @elseif($field['bounds']) type="number" min="{{ $field['bounds'][0] }}" max="{{ $field['bounds'][1] }}" step="{{ $field['step'] }}"
                                @else type="text" @endif
                                @if($field['pattern']) pattern="{{ $field['pattern'] }}" @endif
                                maxlength="8192" value="{{ $field['value'] }}">
                        @endif
                    </div>
                    <button class="rounded bg-blue-700 px-4 py-2 font-semibold text-white" type="submit" name="operation" value="save">Save</button>
                    @if($field['saved'])
                        <button class="rounded border px-4 py-2" type="submit" formnovalidate name="operation" value="reset">Reset to default</button>
                    @endif
                </form>
            @endforeach
        </details>
    @endforeach
</x-owner.layout>
