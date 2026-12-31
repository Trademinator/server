<x-owner.layout title="Server settings" :wide="true">
    <div class="settings-workspace" x-data="{ term: '', changed: false, category: '', matches(el) { return (!this.changed || el.dataset.changed === 'yes') && (!this.category || this.category === el.dataset.group) && el.dataset.search.includes(this.term.trim().toLowerCase()) } }">
        <div class="settings-tools">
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
        <p class="owner-muted">Save or reset one setting at a time across all nodes. Restart long-running workers after edits and follow the usual platform release checks. Manage worker and training limits in <a href="{{ route('owner.queue-backlog') }}">Queue backlog</a>.</p>
        <p class="owner-notice" style="display:none" x-show="!Array.from($root.querySelectorAll('[data-search]')).some(el => matches(el))">No settings match these filters.</p>
        @foreach($sections as $group => $fields)
            <section class="settings-section" x-show="Array.from($el.querySelectorAll('[data-search]')).some(el => matches(el))">
                <h2>{{ $group }}</h2>
                <div class="settings-grid">
                    @foreach($fields as $key => $field)
                        @php($news = $key === 'NEWS_BASELINE')
                        <form id="option-{{ $key }}" method="POST" autocomplete="off"
                            @class(['settings-card', 'is-changed' => $field['changed']])
                            data-changed="{{ $field['changed'] ? 'yes' : 'no' }}" data-group="{{ $group }}"
                            data-search="{{ strtolower($field['label'].' '.$field['description'].' '.$key.' '.$group) }}" x-show="matches($el)"
                            action="{{ route($news ? 'owner.news' : 'owner.server-settings.update') }}">
                            @csrf
                            @if($news)
                                <input type="hidden" name="operation" value="baseline">
                            @else
                                @method('PUT')
                                <input type="hidden" name="key" value="{{ $key }}">
                                <input type="hidden" name="revision" value="{{ $revision }}">
                            @endif
                            <div class="settings-title">
                                <label for="setting-{{ $key }}">{{ $field['label'] }}</label>
                                @if($field['changed'])<span class="settings-badge">Changed</span>@endif
                            </div>
                            <p class="owner-muted" id="help-{{ $key }}">{{ $field['description'] }}</p>
                            <code>{{ $key }}</code>
                            <div class="settings-editor">
                                <div class="settings-meta owner-muted" id="limit-{{ $key }}">
                                    <span>Default <strong>{{ $field['default'] === '' ? ($key === 'REVERSE_PROXY_ENABLED' ? 'automatic' : 'unset') : $field['default'] }}</strong></span>
                                    @if($field['bounds'])
                                        <span>{{ $field['step'] === '1' ? 'Integer' : 'Number' }} · {{ $field['bounds'][0] }} to {{ $field['bounds'][1] }}</span>
                                    @endif
                                </div>
                                @if($field['outside'])
                                    <strong class="settings-warning">Imported value outside the allowed range</strong>
                                @endif
                                @if($field['choices'])
                                    <select id="setting-{{ $key }}" name="{{ $news ? 'enabled' : 'value' }}" required aria-describedby="help-{{ $key }} limit-{{ $key }}">
                                        @if(!in_array($field['value'], $field['choices'], true))
                                            <option value="" selected disabled>{{ $field['value'] ?: 'Choose a value' }}</option>
                                        @endif
                                        @foreach($field['choices'] as $choice)
                                            <option @selected($field['value'] === $choice) value="{{ $news ? (int) ($choice === 'true') : $choice }}">{{ match ($choice) { 'true' => 'Enabled', 'false' => 'Disabled', default => $choice } }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input id="setting-{{ $key }}" name="value" required aria-describedby="help-{{ $key }} limit-{{ $key }}"
                                        @if($field['private']) type="password" autocomplete="new-password" placeholder="{{ $field['changed'] ? 'Value hidden · enter a replacement' : 'Enter a value' }}"
                                        @elseif($field['bounds']) type="number" min="{{ $field['bounds'][0] }}" max="{{ $field['bounds'][1] }}" step="{{ $field['step'] }}"
                                        @else type="text" @endif
                                        @if($field['pattern']) pattern="{{ $field['pattern'] }}" @endif
                                        maxlength="8192" value="{{ $field['value'] }}">
                                @endif
                                <div class="settings-actions">
                                    <button type="submit" @if(!$news) name="operation" value="save" @endif aria-label="Save {{ $field['label'] }}">Save</button>
                                    <button class="settings-secondary" type="submit" formnovalidate
                                        @if($news) form="stop-news-baseline" @else name="operation" value="reset" @endif
                                        @disabled($news ? ! $field['changed'] : ! $field['saved'])
                                        aria-label="Reset {{ $field['label'] }} to default">Reset to default</button>
                                </div>
                                @if(session('editing') === $key)
                                    <p role="status" class="owner-muted">{{ $errors->first() ?: session('status') }}</p>
                                @endif
                            </div>
                        </form>
                    @endforeach
                </div>
            </section>
        @endforeach
        <form id="stop-news-baseline" action="{{ route('owner.news') }}" method="POST" hidden>
            @csrf
            <input type="hidden" name="operation" value="baseline">
            <input type="hidden" name="enabled" value="0">
        </form>
    </div>
</x-owner.layout>
