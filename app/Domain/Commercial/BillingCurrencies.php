<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class BillingCurrencies
{
    public function __construct(private readonly CommercialAccounts $accounts) {}

    /** Trusted verification boundary for COM5. No customer request may call this directly. */
    public function recordVerifiedCountry(User $user, string $country, string $source, string $reference): void
    {
        if (! preg_match('/^[A-Z]{2}$/D', $country) || ! in_array($source, ['stripe', 'paypal', 'owner_review'], true)
            || ! preg_match('/^[A-Za-z0-9_.:\/-]{1,180}$/D', $reference)) {
            throw new InvalidArgumentException('A verified billing country and evidence reference are required.');
        }
        $this->accounts->locked($user, function () use ($user, $country, $source, $reference): void {
            DB::table('commercial_billing_profiles')->updateOrInsert(['user_id' => $user->getKey()], [
                'country' => $country, 'verification_source' => $source, 'verification_reference' => $reference, 'verified_at' => now('UTC'),
            ]);
            $this->accounts->event($user, 'billing.country_verified', ['country' => $country, 'source' => $source, 'reference' => $reference]);
        });
    }

    /** @return list<string> */
    public function eligible(User $user): array
    {
        $country = DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->value('country');

        return DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->get()
            ->filter(fn (object $currency): bool => $currency->code === 'USD'
                || ($country !== null && in_array($country, json_decode($currency->billing_countries ?? '[]', true, flags: JSON_THROW_ON_ERROR), true)))
            ->pluck('code')->all();
    }

    public function requireEligible(User $user, string $currency): void
    {
        if (! in_array($currency, $this->eligible($user), true)) {
            throw new InvalidArgumentException('This currency is unavailable for your verified billing country. USD is available internationally.');
        }
    }
}
