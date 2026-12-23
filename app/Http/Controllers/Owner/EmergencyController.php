<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\ClientQuota;
use App\Domain\Commercial\Emergency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class EmergencyController
{
    public function index()
    {
        return view('owner.commercial.emergency', [
            'limits' => ClientQuota::limits(Emergency::version()),
            'actions' => array_diff(array_keys(Emergency::ACTIONS), ['CLOSE_ACCOUNT']),
            'reasons' => Emergency::REASONS,
            'controls' => DB::table('emergency_controls')->orderByRaw('released_at IS NULL DESC')->orderByDesc('id')->paginate(30),
            'receipts' => DB::table('emergency_receipts')->latest('updated_at')->limit(100)->get(),
            'audit' => DB::table('emergency_audit')->latest('id')->limit(30)->get()]);
    }

    public function save(Request $request)
    {
        $actor = $request->user()->getKey();
        $op = $request->validate(['operation' => ['required', Rule::in(['limits', 'issue', 'release'])]])['operation'];
        DB::transaction(function () use ($request, $op, $actor) {
            if ($op === 'limits') {
                $rules = [];
                foreach (ClientQuota::DEFAULTS as $key => $value) {
                    $rules["limits.$key"] = ['required', 'integer', 'between:1,100000'];
                }
                $limits = array_map('intval', array_intersect_key($request->validate($rules)['limits'], ClientQuota::DEFAULTS));
                foreach (['general', 'paper', 'inference'] as $key) {
                    if ($limits[$key] > $limits[$key.'_max']) {
                        throw ValidationException::withMessages(['limits' => 'Base quota exceeds maximum.']);
                    }
                }
                DB::table('emergency_config')->where('id', 1)->update(['limits' => json_encode($limits, JSON_THROW_ON_ERROR)]);
                Emergency::change(null);
                $details = $limits;
            } elseif ($op === 'release') {
                $id = $request->validate(['id' => 'required|uuid'])['id'];
                $rule = DB::table('emergency_controls')->where('id', $id)->where('source', 'owner')->whereNull('released_at')->lockForUpdate()->first();
                abort_unless($rule, 409);
                DB::table('emergency_controls')->where('id', $id)->update(['released_at' => now(), 'released_by' => $actor]);
                Emergency::change($rule->user_id);
                $details = ['id' => $id];
            } else {
                $v = $request->validate(['action' => ['required', Rule::in(array_diff(array_keys(Emergency::ACTIONS), ['CLOSE_ACCOUNT']))],
                    'reason' => ['required', Rule::in(Emergency::REASONS)], 'user_id' => 'nullable|uuid|exists:users,user_id', 'instance_id' => 'nullable|uuid',
                    'exchange' => ['nullable', 'regex:/^[a-z][a-z0-9]{1,40}$/D', 'exists:exchanges,class'], 'symbol' => ['nullable', 'regex:~^[A-Z0-9._-]{1,32}/[A-Z0-9._-]{1,32}$~D'],
                    'minutes' => 'nullable|integer|between:1,43200', 'confirm' => 'required|accepted', 'global' => 'sometimes|accepted']);
                $action = $v['action'];
                $user = $v['user_id'] ?? null;
                $exchange = $v['exchange'] ?? null;
                $symbol = $v['symbol'] ?? null;
                $instance = $v['instance_id'] ?? null;
                $market = in_array($action, ['SUSPEND_MARKET', 'CANCEL_MARKET_ORDERS', 'DELIST_MARKET', 'REVOKE_MARKET_OWNERSHIP'], true);
                $venue = $market || in_array($action, ['SUSPEND_EXCHANGE', 'CANCEL_EXCHANGE_ORDERS'], true);
                if ((! $user && ! $request->boolean('global')) || ($user && $request->boolean('global')) || (bool) $exchange !== $venue || (bool) $symbol !== $market || (bool) $instance !== ($action === 'SUSPEND_INSTANCE') || ($instance && (! $user || ! DB::table('commercial_client_instances')->where('instance_id', $instance)->where('user_id', $user)->exists())) || (! $user && in_array($action, ['SUSPEND_ACCOUNT', 'FREEZE_CREDITS', 'REQUIRE_PAYMENT_REVIEW', 'REVOKE_MARKET_OWNERSHIP'], true))) {
                    throw ValidationException::withMessages(['action' => 'Check account, global confirmation and the exact scope required for this action.']);
                }
                if ($symbol && ! DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')->where('e.class', $exchange)->where('m.symbol', $symbol)->exists()) {
                    throw ValidationException::withMessages(['symbol' => 'Unknown exchange and pair.']);
                }
                if (($v['minutes'] ?? null) && in_array($action, [...Emergency::CANCEL, 'SUSPEND_ACCOUNT', 'FREEZE_CREDITS', 'REQUIRE_PAYMENT_REVIEW'], true)) {
                    throw ValidationException::withMessages(['minutes' => 'This action requires explicit release.']);
                }
                if ($action === 'REVOKE_MARKET_OWNERSHIP') {
                    DB::table('users')->where('user_id', $user)->lockForUpdate()->firstOrFail();
                    $updated = DB::table('commercial_market_access')->where('user_id', $user)
                        ->where('exchange_class', $exchange)->where('symbol', $symbol)->whereNotNull('instance_id')
                        ->update(['instance_id' => null, 'state' => 'stopped', 'updated_at' => now('UTC')]);
                    if (! $updated) {
                        throw ValidationException::withMessages(['symbol' => 'There is no current owner for this market.']);
                    }
                }
                $id = Emergency::issue($user, $action, $v['reason'], $actor, $exchange, $symbol, $instance, $v['minutes'] ?? null);
                if ($action === 'SUSPEND_ACCOUNT') {
                    Emergency::issue($user, 'CANCEL_MANAGED_ORDERS', $v['reason'], $actor);
                }
                $details = ['id' => $id, 'action' => $action, 'reason' => $v['reason']];
            }
            DB::table('emergency_audit')->insert(['actor' => $actor, 'event' => $op, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        });

        return back()->with('status', 'Emergency settings saved.');
    }
}
