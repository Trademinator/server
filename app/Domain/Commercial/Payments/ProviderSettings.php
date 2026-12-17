<?php

namespace App\Domain\Commercial\Payments;

use App\Domain\Commercial\CommercialSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ProviderSettings
{
    public function __construct(private readonly CommercialSettings $commercial) {}

    public function update(string $provider, string $environment, array $data, string $actor): void
    {
        $this->validateName($provider, $environment);
        $this->commercial->change((int) ($data['revision'] ?? $this->commercial->current()->revision), 'payment_provider.updated', $actor, function () use ($provider, $environment, $data): array {
            $id = $provider.':'.$environment;
            $existing = DB::table('commercial_payment_providers')->where('id', $id)->first();
            $credentials = $existing ? json_decode(Crypt::decryptString($existing->credentials), true, flags: JSON_THROW_ON_ERROR) : [];
            $keys = $provider === 'stripe' ? ['secret_key', 'webhook_secret'] : ['client_id', 'client_secret', 'webhook_id', 'merchant_id'];
            foreach ($keys as $key) {
                if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                    $credentials[$key] = $data[$key];
                }
                if (empty($credentials[$key])) {
                    throw new InvalidArgumentException('Complete the provider credentials before saving.');
                }
            }
            if ($provider === 'stripe' && (! preg_match('/^(sk|rk)_'.($environment === 'live' ? 'live' : 'test').'_[A-Za-z0-9]+$/D', $credentials['secret_key'])
                || ! str_starts_with($credentials['webhook_secret'], 'whsec_'))) {
                throw new InvalidArgumentException('Stripe keys must match the selected test or live environment.');
            }
            $currencies = array_values(array_unique($data['currencies'] ?? []));
            if (! $currencies || array_diff($currencies, DB::table('commercial_currencies')->where('enabled', true)->pluck('code')->all())) {
                throw new InvalidArgumentException('Select enabled commercial currencies.');
            }
            if ($data['enabled'] ?? false) {
                DB::table('commercial_payment_providers')->where('provider', $provider)->update(['enabled' => false]);
            }
            DB::table('commercial_payment_providers')->updateOrInsert(['id' => $id], [
                'provider' => $provider, 'environment' => $environment, 'enabled' => (bool) ($data['enabled'] ?? false),
                'recurring_enabled' => (bool) ($data['recurring_enabled'] ?? false), 'currencies' => json_encode($currencies, JSON_THROW_ON_ERROR),
                'credentials' => Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR)),
                'created_at' => $existing?->created_at ?? now('UTC'), 'updated_at' => now('UTC'),
            ]);

            return ['provider' => $provider, 'environment' => $environment,
                'enabled' => (bool) ($data['enabled'] ?? false), 'recurring_enabled' => (bool) ($data['recurring_enabled'] ?? false),
                'currencies' => $currencies, 'credentials_changed' => array_values(array_intersect($keys, array_keys(array_filter($data))))];
        });
    }

    public function selected(string $provider, string $currency, bool $recurring): object
    {
        $row = DB::table('commercial_payment_providers')->where('provider', $provider)->where('enabled', true)->first();
        if (! $row || ! in_array($currency, json_decode($row->currencies, true), true) || ($recurring && ! $row->recurring_enabled)) {
            throw new InvalidArgumentException('This payment provider is unavailable for the selected purchase.');
        }

        return $row;
    }

    public function mayCharge(string $provider, string $environment, string $currency): bool
    {
        try {
            return $this->selected($provider, $currency, true)->environment === $environment;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function credentials(string $provider, string $environment): array
    {
        $this->validateName($provider, $environment);
        $row = DB::table('commercial_payment_providers')->where('id', $provider.':'.$environment)->first();
        if (! $row) {
            throw new InvalidArgumentException('Payment provider credentials are not configured.');
        }

        return json_decode(Crypt::decryptString($row->credentials), true, flags: JSON_THROW_ON_ERROR);
    }

    public function choices(string $currency): array
    {
        return DB::table('commercial_payment_providers')->where('enabled', true)->orderBy('provider')->get()
            ->filter(fn (object $row): bool => in_array($currency, json_decode($row->currencies, true), true))
            ->map(fn (object $row): array => ['provider' => $row->provider, 'environment' => $row->environment, 'recurring' => (bool) $row->recurring_enabled])->values()->all();
    }

    private function validateName(string $provider, string $environment): void
    {
        if (! in_array($provider, ['stripe', 'paypal'], true) || ! in_array($environment, ['sandbox', 'live'], true)) {
            throw new InvalidArgumentException('Unknown payment provider or environment.');
        }
    }
}
