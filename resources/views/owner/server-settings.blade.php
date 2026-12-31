<x-owner.layout title="Server settings" :wide="true">
    <div class="settings-workspace" x-data="{
        term: '', changed: false, category: '',
        matches(el) {
            return (!this.changed || el.dataset.changed === 'yes')
                && (!this.category || this.category === el.dataset.group)
                && el.dataset.search.includes(this.term.trim().toLowerCase())
        },
        hasMatches(container) {
            return Array.from(container.querySelectorAll('[data-search]')).some(el => this.matches(el))
        }
    }">
        <div class="owner-panel">
            <div class="owner-filters settings-tools">
                <label>Find a setting
                    <input type="search" x-model.debounce.150ms="term" placeholder="Search names, descriptions or keys">
                </label>
                <label>Purpose
                    <select x-model="category">
                        <option value="">All {{ count($sections) }} groups</option>
                        @foreach($sections as $group => $fields)
                            <option value="{{ $group }}">{{ $group }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="button" class="settings-filter" :aria-pressed="changed" @click="changed = !changed">Changed only · {{ $changedCount }} of {{ $total }}</button>
                <button type="button" class="settings-secondary" @click="term = ''; changed = false; category = ''">Clear filters</button>
            </div>
            <p class="owner-muted">Save or reset one setting at a time. After changes, restart long-running workers and run the platform release checks. Manage worker and training limits in <a href="{{ route('owner.queue-backlog') }}">Queue backlog</a>.</p>
        </div>
        <p class="owner-panel" role="status" style="display:none" x-show="!hasMatches($root)">No settings match these filters.</p>

        @foreach($sections as $group => $fields)
            <section class="owner-panel settings-section" x-show="hasMatches($el)">
                <h2 id="group-{{ $loop->index }}">{{ $group }}</h2>
                <table class="owner-table settings-table" aria-labelledby="group-{{ $loop->index }}">
                    <thead>
                        <tr>
                            <th scope="col">Setting</th>
                            <th scope="col" class="settings-value">Current value</th>
                            <th scope="col" class="settings-default">Default</th>
                            <th scope="col" class="settings-controls">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($fields as $key => $field)
                            @php
                                $news = $key === 'NEWS_BASELINE';
                                $bounds = $field['bounds'];
                                $slider = $bounds && ! $field['outside'] && (
                                    ($field['step'] === '1' && $bounds[1] - $bounds[0] <= 100)
                                    || ($field['step'] === 'any' && $bounds === [0, 1])
                                );
                                $default = match ($field['default']) {
                                    '' => $key === 'REVERSE_PROXY_ENABLED' ? 'Automatic' : 'Unset',
                                    'true' => 'Enabled',
                                    'false' => 'Disabled',
                                    default => $field['default'],
                                };
                            @endphp
                            <tr id="option-{{ $key }}" @class(['settings-row', 'is-changed' => $field['changed']])
                                data-changed="{{ $field['changed'] ? 'yes' : 'no' }}" data-group="{{ $group }}"
                                data-search="{{ strtolower($field['label'].' '.$field['description'].' '.$key.' '.$group) }}" x-show="matches($el)">
                                <td>
                                    <label for="setting-{{ $key }}" title="{{ $key }}">
                                        {{ $field['label'] }}
                                        @if($field['changed'])<span class="owner-badge owner-warning">Changed</span>@endif
                                    </label>
                                    <p class="owner-muted" id="help-{{ $key }}">{{ $field['description'] }}</p>
                                    @if(session('editing') === $key)
                                        <p role="status">{{ $errors->first() ?: session('status') }}</p>
                                    @endif
                                </td>
                                <td>
                                    <form id="edit-{{ $key }}" method="POST" autocomplete="off" @if($slider) x-data @endif
                                        action="{{ route($news ? 'owner.news' : 'owner.server-settings.update') }}">
                                        @csrf
                                        @if($news)
                                            <input type="hidden" name="operation" value="baseline">
                                        @else
                                            @method('PUT')
                                            <input type="hidden" name="key" value="{{ $key }}">
                                            <input type="hidden" name="revision" value="{{ $revision }}">
                                        @endif
                                        @if($field['choices'])
                                            <select id="setting-{{ $key }}" name="{{ $news ? 'enabled' : 'value' }}" required aria-describedby="help-{{ $key }} default-{{ $key }}">
                                                @if(!in_array($field['value'], $field['choices'], true))
                                                    <option value="" selected disabled>{{ $field['value'] ?: $default }}</option>
                                                @endif
                                                @foreach($field['choices'] as $choice)
                                                    <option @selected($field['value'] === $choice) value="{{ $news ? (int) ($choice === 'true') : $choice }}">{{ match ($choice) { 'true' => 'Enabled', 'false' => 'Disabled', default => $choice } }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input id="setting-{{ $key }}" name="value" required
                                                aria-describedby="help-{{ $key }} default-{{ $key }}{{ $bounds ? ' limit-'.$key : '' }}"
                                                @if($field['private'])
                                                    type="password" autocomplete="new-password" placeholder="{{ $field['changed'] ? 'Enter a replacement' : 'Enter a value' }}"
                                                @elseif($bounds)
                                                    type="number" min="{{ $bounds[0] }}" max="{{ $bounds[1] }}" step="{{ $field['step'] }}"
                                                    @if($slider) x-ref="number" @input="if ($el.validity.valid) $refs.slider.value = $el.value" @endif
                                                @elseif($key === 'APP_REPOSITORY_URL')
                                                    type="url" pattern="https://.+" placeholder="https://"
                                                @else
                                                    type="text" @if($key === 'CLIENT_PAPER_INITIAL_QUOTE') inputmode="decimal" @endif
                                                @endif
                                                @if($field['pattern']) pattern="{{ $field['pattern'] }}" @endif
                                                maxlength="8192" value="{{ $field['value'] }}">
                                            @if($slider)
                                                <input type="range" x-ref="slider" aria-label="Adjust {{ $field['label'] }}"
                                                    min="{{ $bounds[0] }}" max="{{ $bounds[1] }}" step="{{ $field['step'] === '1' ? 1 : '0.01' }}"
                                                    value="{{ $field['value'] }}" @input="$refs.number.value = $el.value">
                                            @endif
                                            @if($bounds)
                                                <small id="limit-{{ $key }}">
                                                    {{ $field['step'] === '1' ? 'Integer' : 'Number' }} · {{ $bounds[0] }} to {{ $bounds[1] }}
                                                    @if($field['outside'])<strong class="owner-warning">Imported value outside the allowed range</strong>@endif
                                                </small>
                                            @endif
                                        @endif
                                    </form>
                                </td>
                                <td id="default-{{ $key }}"><span class="settings-default-label">Default </span>{{ $default }}</td>
                                <td>
                                    <div class="owner-actions">
                                        <button form="edit-{{ $key }}" type="submit" @if(!$news) name="operation" value="save" @endif aria-label="Save {{ $field['label'] }}">Save</button>
                                        <button class="settings-secondary" type="submit" formnovalidate
                                            @if($news) form="stop-news-baseline" @else form="edit-{{ $key }}" name="operation" value="reset" @endif
                                            @disabled($news ? ! $field['changed'] : ! $field['saved'])
                                            aria-label="Reset {{ $field['label'] }} to default">Reset to default</button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach
        <form id="stop-news-baseline" action="{{ route('owner.news') }}" method="POST" hidden>
            @csrf
            <input type="hidden" name="operation" value="baseline">
            <input type="hidden" name="enabled" value="0">
        </form>
    </div>
</x-owner.layout>
