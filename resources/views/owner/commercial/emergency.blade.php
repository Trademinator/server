<x-owner.layout title="Emergency controls">
<nav class="owner-nav"><a href="{{ route('owner.commercial.index') }}">Commercial settings</a></nav>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<section class="owner-panel">
<h2>Issue a restriction</h2>
<p>Use an account UUID or explicitly select all accounts. Market actions require an exchange and pair. Exchange actions require the exchange alone. Instance suspension requires an account and instance UUID.</p>
<p>Account suspension also issues a separate managed-order cancellation. Release each restriction separately. Payment dispute controls follow provider resolution. Cancellation cannot be undone.</p>
<form method="POST">@csrf<input type="hidden" name="operation" value="issue">
<div class="owner-grid">
<label>Action<select name="action" required><option value="">Select action</option>@foreach($actions as $action)<option>{{ $action }}</option>@endforeach</select></label>
<label>Reason<select name="reason" required><option value="">Select reason</option>@foreach($reasons as $reason)<option>{{ $reason }}</option>@endforeach</select></label>
@foreach(['user_id'=>'Account UUID','instance_id'=>'Instance UUID','exchange'=>'Exchange ID','symbol'=>'Spot pair','minutes'=>'Minutes until automatic release, if allowed'] as $key=>$label)
<label>{{ $label }}<input name="{{ $key }}" value="{{ old($key) }}"></label>
@endforeach
</div>
<label><input type="checkbox" name="global" value="1"> Apply to all accounts</label>
<label><input type="checkbox" name="confirm" value="1" required> I verified the scope and consequences</label>
<button type="submit">Issue restriction</button></form></section>
<section class="owner-panel"><h2>Restrictions</h2>
<div class="owner-scroll"><table class="owner-table"><thead><tr><th>Action and ID</th><th>Scope</th><th>Reason</th><th>Issued</th><th>Release</th></tr></thead><tbody>
@foreach($controls as $r)
<tr><td>{{ $r->action }}<small>{{ $r->id }}</small></td><td>{{ $r->user_id ?? 'All accounts' }} {{ $r->exchange }} {{ $r->symbol }} {{ $r->instance_id }}</td><td>{{ $r->reason }}</td><td>{{ $r->created_at }}</td>
<td>@if($r->released_at)Released {{ $r->released_at }}@elseif($r->expires_at && now()->gte($r->expires_at))Expired
@elseif($r->source==='owner'){{ $r->expires_at }}<form method="POST">@csrf<input type="hidden" name="operation" value="release"><input type="hidden" name="id" value="{{ $r->id }}"><button>Release</button></form>@else{{ $r->source }}@endif</td></tr>
@endforeach</tbody></table></div>{{ $controls->links() }}</section>
<section class="owner-panel"><h2>Client reports</h2><p>Reports cannot release restrictions or prove exchange cancellation.</p>
<div class="owner-scroll"><table class="owner-table"><thead><tr><th>Instruction</th><th>Account</th><th>Instance</th><th>State</th><th>Updated</th></tr></thead><tbody>
@foreach($receipts as $r)<tr><td>{{ $r->control_id }}</td><td>{{ $r->user_id }}</td><td>{{ $r->instance_id }}</td><td>{{ $r->state }}</td><td>{{ $r->updated_at }}</td></tr>@endforeach
</tbody></table></div></section>
<section class="owner-panel"><h2>Requests per minute</h2><p>For general requests, inference and paper decisions, the quota is the base plus the per-market allowance, capped at the maximum. Emergency requests have an independent account ceiling.</p>
<form method="POST">@csrf<input type="hidden" name="operation" value="limits"><div class="owner-grid">
@foreach($limits as $key=>$value)<label>{{ ucfirst(str_replace('_',' ',$key)) }}<input required type="number" min="1" max="100000" name="limits[{{ $key }}]" value="{{ $value }}"></label>@endforeach
</div><button>Save quotas</button></form></section>
<section class="owner-panel"><h2>Recent administrative changes</h2>
@foreach($audit as $row)<p>{{ $row->created_at }} · {{ $row->actor }} · {{ $row->event }} · {{ $row->details }}</p>@endforeach</section>
</x-owner.layout>
