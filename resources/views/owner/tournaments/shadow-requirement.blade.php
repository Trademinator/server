@if(is_array($requirement ?? null))
    <div class="owner-shadow-requirement">
        <span class="owner-badge owner-shadow-{{ $requirement['state'] }}">{{ $requirement['label'] }}</span>
        <small>{{ $requirement['reason'] }}</small>
        @if(!empty($requirement['incumbent']['algorithm']))
            <small>Current automatic incumbent: {{ \App\Domain\Intelligence\OwnerTournamentReport::label($requirement['incumbent']['algorithm']) }}{{ $requirement['incumbent']['ready'] ? ' (recorded ready)' : ' (readiness unverified)' }}</small>
        @endif
        @if($requirement['session_id'])
            <small><a href="{{ route('owner.tournaments.shadow',$requirement['session_id']) }}">Open active shadow session</a></small>
        @endif
    </div>
@endif
