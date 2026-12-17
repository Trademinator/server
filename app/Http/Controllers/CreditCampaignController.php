<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreditCampaignController
{
    private const CODE = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{3,64}\z/'];

    private const REASON = ['required', 'string', 'max:500'];

    private const AMOUNT = ['required', 'integer', 'between:1,1000000000'];

    public function create(Request $request)
    {
        $data = $request->validate(['code' => self::CODE, 'name' => 'required|string|max:100', 'reason' => self::REASON,
            'credits' => self::AMOUNT, 'global_limit' => self::AMOUNT, 'user_limit' => [...self::AMOUNT, 'lte:global_limit'],
            'starts_at' => 'required|date_format:Y-m-d\\TH:i', 'ends_at' => 'required|date_format:Y-m-d\\TH:i|after:starts_at', 'new_only' => 'sometimes|boolean']);
        $data['code'] = strtoupper($data['code']);
        $data['new_only'] = $request->boolean('new_only');
        foreach (['starts_at', 'ends_at'] as $key) {
            $data[$key] = str_replace('T', ' ', $data[$key]).':00';
        }
        if (! DB::table('commercial_campaigns')->insertOrIgnore($data + ['id' => Str::uuid7()->toString(), 'actor_id' => $request->user()->getKey(), 'created_at' => now('UTC')])) {
            throw ValidationException::withMessages(['code' => 'Code already in use.']);
        }

        return back()->with('status', 'Campaign created.');
    }

    public function disable(Request $request, string $campaign)
    {
        $data = $request->validate(['reason' => self::REASON]);
        DB::table('commercial_campaigns')->where('id', $campaign)->whereNull('disabled_at')->update(['disabled_at' => now('UTC'), 'disabled_by' => $request->user()->getKey(), 'disable_reason' => $data['reason']]);

        return back()->with('status', 'Campaign disabled.');
    }

    public function grant(Request $request, CreditLedger $ledger)
    {
        $data = $request->validate(['recipients' => 'required|string|max:26000', 'credits' => self::AMOUNT, 'reason' => self::REASON, 'request_id' => 'required|uuid']);
        $emails = array_unique(preg_split('/[\s,]+/', trim($data['recipients']), -1, PREG_SPLIT_NO_EMPTY));
        if (! $emails || count($emails) > 100) {
            throw ValidationException::withMessages(['recipients' => 'Enter 1 to 100 registered email addresses.']);
        }
        $actor = $request->user()->getKey();
        try {
            DB::transaction(function () use ($emails, $actor, $data, $ledger) {
                $users = User::whereIn('email', $emails)->orderBy('user_id')->lockForUpdate()->get();
                if ($users->count() !== count($emails)) {
                    throw ValidationException::withMessages(['recipients' => 'Check all email addresses. No credits were issued.']);
                }
                foreach ($users as $user) {
                    $ref = 'grant:'.$actor.':'.$data['request_id'].':'.$user->getKey();
                    $ledger->issue($user, $ref, (int) $data['credits'], ['origin' => 'owner_grant', 'reference' => $ref], $data['reason'], $actor);
                }
            }, 3);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['credits' => $e->getMessage()]);
        }

        return back()->with('status', 'Grant recorded for '.count($emails).' accounts.');
    }

    public function redeem(Request $request, CreditLedger $ledger)
    {
        $data = $request->validate(['code' => self::CODE, 'request_id' => 'required|uuid']);
        $user = $request->user();
        $id = $user->getKey();
        $invalid = fn () => throw ValidationException::withMessages(['code' => 'This code is unavailable for your account.']);
        try {
            DB::transaction(function () use ($data, $user, $id, $ledger, $invalid) {
                // Serialize all uses of this campaign, including the first use on a new account.
                $campaign = DB::table('commercial_campaigns')->where('code', strtoupper($data['code']))->lockForUpdate()->first() ?? $invalid();
                $uses = DB::table('commercial_redemptions')->where('campaign_id', $campaign->id);
                $mine = (clone $uses)->where('user_id', $id);
                if ((clone $mine)->where('request_id', $data['request_id'])->exists()) {
                    return;
                }
                $now = now('UTC')->toDateTimeString();
                if ($campaign->disabled_at || $now < $campaign->starts_at || $now >= $campaign->ends_at ||
                ($campaign->new_only && (! $user->created_at || $user->created_at->copy()->utc()->toDateTimeString() < $campaign->starts_at)) ||
                $mine->count() >= $campaign->user_limit || $uses->count() >= $campaign->global_limit) {
                    $invalid();
                }
                $ref = 'promo:'.$campaign->id.':'.$id.':'.$data['request_id'];
                $entry = $ledger->issue($user, $ref, (int) $campaign->credits, ['origin' => 'promotion', 'reference' => $ref], 'Campaign '.$campaign->name, $id);
                DB::table('commercial_redemptions')->insert(['campaign_id' => $campaign->id, 'user_id' => $id, 'request_id' => $data['request_id'], 'entry_id' => $entry->id, 'created_at' => $now]);
            }, 3);
        } catch (InvalidArgumentException) {
            $invalid();
        }

        return back()->with('status','Promotion redeemed.');
    }
}
