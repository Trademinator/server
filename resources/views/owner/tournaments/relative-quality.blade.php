@if(is_array($quality ?? null))
    <?php
        $fmt = \App\Domain\Intelligence\OwnerTournamentReport::class;
        $state = $quality['status'] ?? 'unavailable';
        $label = match($state) {
            'better' => 'Relative quality passed — better',
            'equal' => 'Relative quality passed — equal',
            'worse' => 'Relative quality failed — worse',
            default => 'Relative quality pending / unavailable',
        };
        $style = match($state) {
            'better', 'equal' => 'owner-shadow-not_required',
            'worse' => 'owner-shadow-blocked',
            default => '',
        };
    ?>
    <div class="owner-shadow-requirement">
        <span class="owner-badge {{ $style }}">{{ $label }}</span>
        <p class="owner-muted">
            {{ ($quality['metric'] ?? '') === 'macro_f1' ? 'Five-class macro F1' : 'Directional BUY/SELL precision' }}:
            {{ $fmt::percentage($quality['challenger_score'] ?? null) }} versus {{ $fmt::percentage($quality['comparator_score'] ?? null) }}.
            @if(isset($quality['comparator_algorithm'])) Losing learner: {{ $fmt::label($quality['comparator_algorithm']) }}. @endif
            {{ $fmt::reason($quality['reason'] ?? null) }}
        </p>
        @if(!empty($quality['unavailable_comparators']))
            <small>Unmeasurable competitors (not treated as zero): {{ implode(', ', array_map($fmt::label(...), $quality['unavailable_comparators'])) }}.</small>
        @endif
        <p class="owner-muted">{{ $note ?? 'This is a quality gate only, not production qualification.' }}</p>
    </div>
@endif
