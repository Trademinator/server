<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CommercialAccounts;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Taxes
{
    public function __construct(private readonly CommercialAccounts $accounts) {}

    public function profile(User $user): ?array
    {
        $value = DB::table('commercial_billing_addresses')->where('user_id', $user->getKey())->value('address');

        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function saveProfile(User $user, array $input): void
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:160'], 'country' => ['required', 'regex:/^[A-Z]{2}$/D'],
            'province' => ['required', 'string', 'max:80'], 'postal_code' => ['required', 'string', 'max:24'],
            'address' => ['required', 'string', 'max:500'], 'business_name' => ['nullable', 'string', 'max:160'],
            'tax_id' => ['nullable', 'string', 'max:100'],
        ])->validate();
        $this->accounts->locked($user, function () use ($user, $data): void {
            DB::table('commercial_billing_addresses')->updateOrInsert(['user_id' => $user->getKey()], [
                'address' => json_encode($data, JSON_THROW_ON_ERROR), 'updated_at' => now('UTC'),
            ]);
            // A changed address cannot inherit a previously approved tax exemption.
            DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->update(['exemption' => null]);
            $this->accounts->event($user, 'billing.address_updated', [], $user->getKey());
        });
    }

    public function quote(User $user, int $subtotal, string $currency): array
    {
        if ($subtotal < 0 || $subtotal > 1000000000000) {
            throw new InvalidArgumentException('Invalid invoice subtotal.');
        }
        $address = $this->profile($user);
        $settings = DB::table('commercial_invoice_settings')->where('id', 1)->firstOrFail();
        $profile = DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->first();
        $exemption = json_decode($profile?->exemption ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $exempt = $exemption && CarbonImmutable::parse($exemption['until'], 'UTC')->isFuture();
        $lines = [];
        if ($address && ! $exempt) {
            $rules = DB::table('commercial_tax_rules')->where('country', $address['country'])
                ->whereIn('province', ['', strtoupper($address['province'])])->where('effective_at', '<=', now('UTC'))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now('UTC')))
                ->orderByDesc('province')->orderByDesc('effective_at')->orderByDesc('id')->get()->unique('name');
            foreach ($rules as $rule) {
                $lines[] = ['rule_id' => $rule->id, 'name' => $rule->name, 'rate_ppm' => (int) $rule->rate_ppm,
                    'amount_minor' => intdiv($subtotal * (int) $rule->rate_ppm + 500000, 1000000)];
            }
        }
        $tax = array_sum(array_column($lines, 'amount_minor'));
        $snapshot = ['version' => 'COM6-1', 'currency' => $currency, 'subtotal_minor' => $subtotal,
            'tax_minor' => $tax, 'total_minor' => $subtotal + $tax, 'taxes' => $lines,
            'buyer' => $address ?? ['name' => $user->name, 'email' => $user->email, 'legacy_address_missing' => true],
            'issuer' => json_decode($settings->issuer, true, flags: JSON_THROW_ON_ERROR), 'settings_revision' => $settings->revision,
            'exemption' => $exempt ? $exemption : null];

        return [...$snapshot, 'hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))];
    }

    public function requireReady(User $user, string $environment): void
    {
        if ($environment === 'live' && (! $this->profile($user)
            || ! DB::table('commercial_invoice_settings')->where('id', 1)->value('live_ready'))) {
            throw new InvalidArgumentException('Complete the billing address and issuer/tax configuration before live payments.');
        }
    }

    public function verifyCountry(object $purchase, string $country, string $environment): void
    {
        $snapshot = json_decode($purchase->tax_snapshot ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $expected = $snapshot['buyer']['country'] ?? null;
        if (($environment === 'live' && (! $expected || $country === '')) || ($expected && $country !== '' && $expected !== $country)) {
            throw new InvalidArgumentException('The provider billing country does not match the tax snapshot. Review the payment.');
        }
    }

    public function settings(array $input, string $actor): void
    {
        $data = Validator::make($input, ['revision' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:160'], 'address' => ['required', 'string', 'max:500'],
            'tax_registration' => ['nullable', 'string', 'max:500'], 'live_ready' => ['required', 'boolean']])->validate();
        DB::transaction(function () use ($data, $actor): void {
            $row = DB::table('commercial_invoice_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if ((int) $row->revision !== (int) $data['revision']) {
                throw new InvalidArgumentException('Billing settings changed. Reload before saving.');
            }
            $issuer = array_intersect_key($data, array_flip(['name', 'address', 'tax_registration']));
            DB::table('commercial_invoice_settings')->where('id', 1)->update(['issuer' => json_encode($issuer, JSON_THROW_ON_ERROR),
                'live_ready' => (bool) $data['live_ready'], 'revision' => $row->revision + 1]);
            $this->accounts->event(User::findOrFail($actor), 'billing.settings_updated', ['before' => (array) $row, 'after' => $data], $actor);
        });
    }

    public function addRule(array $input, string $actor): void
    {
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:80'], 'country' => ['required', 'regex:/^[A-Z]{2}$/D'],
            'province' => ['nullable', 'string', 'max:80'], 'rate_ppm' => ['required', 'integer', 'between:0,1000000'],
            'effective_at' => ['required', 'date', 'after_or_equal:now'], 'ends_at' => ['nullable', 'date', 'after:effective_at']])->validate();
        $data['province'] = strtoupper($data['province'] ?? '');
        $data['effective_at'] = CarbonImmutable::parse($data['effective_at'], 'UTC')->utc();
        $data['ends_at'] = empty($data['ends_at']) ? null : CarbonImmutable::parse($data['ends_at'], 'UTC')->utc();
        DB::transaction(function () use ($data, $actor): void {
            $settings = DB::table('commercial_invoice_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            DB::table('commercial_tax_rules')->insert([...$data, 'id' => (string) Str::uuid7(), 'actor_id' => $actor, 'created_at' => now('UTC')]);
            DB::table('commercial_invoice_settings')->where('id', 1)->update(['revision' => $settings->revision + 1]);
            $this->accounts->event(User::findOrFail($actor), 'billing.tax_rule_added', $data, $actor);
        });
    }

    public function exemption(User $user, string $until, string $reason, string $actor): void
    {
        Validator::make(compact('until', 'reason'), ['until' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'max:1000']])->validate();
        $this->accounts->locked($user, function () use ($user, $until, $reason, $actor): void {
            if (! $this->profile($user) || ! DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->exists()) {
                throw new InvalidArgumentException('A billing address and verified country are required for an exemption.');
            }
            $evidence = ['until' => CarbonImmutable::parse($until, 'UTC')->utc()->toIso8601ZuluString(), 'reason' => $reason, 'actor_id' => $actor];
            DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->update(['exemption' => json_encode($evidence, JSON_THROW_ON_ERROR)]);
            $this->accounts->event($user, 'billing.exemption_approved', $evidence, $actor);
        });
    }
}
