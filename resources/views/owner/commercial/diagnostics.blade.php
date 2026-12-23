<x-owner.layout title="Commercial diagnostics">
<div class="commerce">
<h2>Service health</h2>
<p>Times are UTC. The summary may lag by one minute.</p>
@foreach($beats as $beat)<span>{{ ucfirst($beat->name) }} · {{ $beat->seen_at }} &nbsp;</span>@endforeach
@foreach($health as $h)<p>{{ $h['code'] }} · {{ $h['ref'] }} · {{ $h['severity'] }} · {{ $h['action'] }}</p>@endforeach
<h2>Account checks</h2>
<p>Payment recovery runs automatically. Review lists cases that still need attention.</p>
@foreach($summary as $s)<a href="?status={{ $s->status }}">{{ ucfirst($s->status) }} · {{ $s->severity }} ({{ $s->total }})</a> &nbsp;@endforeach
<form method="get">
<label>Account UUID <input name="user" value="{{ request('user') }}"></label>
<label>Category <select name="category"><option value="">All</option>
@foreach($groups as $g)<option @selected(request('category')===$g)>{{ $g }}</option>@endforeach</select></label>
<label>Status <select name="status">@foreach(['review','retrying','warning','unverifiable','resolved'] as $s)<option @selected($status===$s)>{{ $s }}</option>@endforeach</select></label>
<button>Filter</button>
</form>
<div class="owner-scroll"><table class="owner-table">
<thead><tr><th>Finding</th><th>Account and reference</th><th>Expected / actual</th><th>Recommendation</th><th>History</th></tr></thead><tbody>
@forelse($rows as $row)
@php($item=json_decode($row->details,true))
<tr><td>{{ $row->code }} · {{ $row->severity }}<br>{{ $row->category }}</td><td>{{ $row->user_id }}<br>{{ $row->reference }}</td>
<td>{{ json_encode($item['expected']) }} / {{ json_encode($item['actual']) }}</td><td>{{ $item['action'] }}</td>
<td>{{ $row->created_at }} – {{ $row->updated_at }}<br>{{ $row->occurrences }} observations · {{ $row->attempts }} attempts
@if($row->status==='retrying')<br>Retry eligible {{ $row->retry_at }}@endif</td></tr>
@empty<tr><td colspan="5">No matching findings.</td></tr>@endforelse
</tbody></table></div>
{{ $rows->links() }}
<details><summary>Latest completed checks</summary>
@forelse($audits as $a)<p>{{ $a->seen_at }} · {{ $a->name }} · {{ $a->value }} findings</p>
@empty<p>No recorded checks for this account.</p>@endforelse
</details>
<h2>Recent recovery activity</h2>
@forelse($repairs as $r)<p>{{ $r->created_at }} · {{ $r->user_id }} · {{ $r->action }} · {{ $r->reference }} · {{ $r->details }}</p>
@empty<p>No recovery activity recorded.</p>@endforelse
</div>
</x-owner.layout>
