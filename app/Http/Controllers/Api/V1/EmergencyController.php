<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Commercial\Emergency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class EmergencyController
{
    public function heartbeat(Request $request): JsonResponse
    {
        $request->validate(['instance_id' => 'required|uuid']);
        abort_unless($request->input('instance_id') === $request->header('X-Trademinator-Instance'), 403);

        return response()->json(['api_version' => 1, 'emergency' => true]);
    }

    public function ack(Request $request): JsonResponse
    {
        $data = $request->validate(['instance_id' => 'required|uuid', 'id' => 'required|uuid', 'state' => ['required', Rule::in(array_slice(Emergency::STATES, 1))]]);
        $user = $request->user()->getKey();
        abort_unless($data['instance_id'] === $request->header('X-Trademinator-Instance'), 403);
        DB::transaction(function () use ($data, $user) {
            $rule = DB::table('emergency_controls')->where('id', $data['id'])->lockForUpdate()->first();
            abort_if(! $rule || ($rule->user_id && $rule->user_id !== $user) || ($rule->instance_id && $rule->instance_id !== $data['instance_id']), 404);
            $key = ['control_id' => $data['id'], 'instance_id' => $data['instance_id'], 'user_id' => $user];
            $old = DB::table('emergency_receipts')->where($key)->value('state');
            if ($old === 'COMPLETED' || $old === $data['state']) {
                return;
            }
            abort_unless(DB::table('commercial_client_instances')->where('user_id', $user)->where('instance_id', $data['instance_id'])->exists(), 403);
            abort_if($rule->released_at && ! $old, 409);
            if ($old && $old !== 'PENDING' && $data['state'] === 'DELIVERED') {
                return;
            }
            DB::table('emergency_receipts')->updateOrInsert($key, ['state' => $data['state'], 'updated_at' => now()]);
        });

        return response()->json(['api_version' => 1, 'acknowledged' => $data['id'], 'state' => $data['state']]);
    }
}
