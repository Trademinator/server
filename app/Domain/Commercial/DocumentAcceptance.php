<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class DocumentAcceptance
{
    public const LIVE = ['terms', 'privacy', 'risk'];

    public const DOCUMENTS = [
        'terms' => 'OKay Inc. operates Trademinator. You are responsible for securing your account, Client, exchange accounts and API keys. You control your trading decisions. Service can be interrupted.',
        'privacy' => 'OKay Inc. processes account details, market subscriptions, payment references and access logs to provide, secure and bill the service. Payment providers process payments. Financial evidence and backups may remain after profile deletion. Local Client records remain under your control.',
        'risk' => 'Live trading submits real orders. You may lose your entire investment. OKay Inc. does not guarantee returns or take responsibility for trading outcomes. Orders can execute even when the Client or Server is offline. Monitor and manage outstanding orders directly at your exchanges.',
        'purchase' => 'I agree to the displayed price and taxes. Credits pay for market access. Exhaustion does not trigger a purchase. Unused credits are forfeited on deletion. I can evaluate one paper market for free before paying. All credit purchases are final. Only confirmed payment fraud qualifies for a voluntary refund. Mandatory legal rights remain unaffected.',
        'recurring' => 'I authorize recurring charges to my selected payment method on the displayed schedule until cancellation. Charges do not depend on my remaining credits. Failed payments may be retried on days 1, 3 and 7.',
    ];

    public static function digest(string $key): string
    {
        return hash('sha256', self::DOCUMENTS[$key]);
    }

    public static function current(User $user, array $keys): bool
    {
        $accepted = DB::table('commercial_acceptances')->where('user_id', $user->getKey())
            ->whereIn('document', $keys)->whereIn('digest', array_map(self::digest(...), $keys))->pluck('digest', 'document');

        foreach ($keys as $key) {
            if ($accepted->get($key) !== self::digest($key)) {
                return false;
            }
        }

        return true;
    }

    public static function record(Request $request, User $user, array $keys): void
    {
        $rows = [];
        foreach ($keys as $key) {
            $digest = self::digest($key);
            $request->validate(["accept.$key" => ['required', 'string', Rule::in([$digest])]]);
            $rows[] = ['id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'document' => $key,
                'checkout_id' => in_array('purchase', $keys, true) ? $request->input('request_id') : null,
                'version' => substr($digest, 0, 16), 'digest' => $digest, 'body' => self::DOCUMENTS[$key],
                'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'channel' => 'web', 'language' => 'en', 'accepted_at' => now('UTC')];
        }
        DB::table('commercial_acceptances')->insert($rows);
    }
}
