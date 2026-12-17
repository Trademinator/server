<?php

namespace App\Domain\Commercial;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreditPackages
{
    public const array QUANTITIES = ['starter' => 750, 'basic' => 3750, 'advanced' => 7500,
        'professional' => 18750, 'business' => 37500, 'enterprise' => 75000];

    public function __construct(private readonly CommercialSettings $settings) {}

    public function current(string $slug, bool $purchasable = true): object
    {
        $package = DB::table('commercial_credit_packages as p')->join('commercial_credit_prices as v', function (JoinClause $join): void {
            $join->on('p.slug', '=', 'v.package_slug')->on('p.current_version', '=', 'v.version');
        })->where('p.slug', $slug)->first(['v.*', 'p.credits', 'p.purchasable']);
        if (! $package || ! isset(self::QUANTITIES[$slug]) || (int) $package->credits !== self::QUANTITIES[$slug]
            || ($purchasable && ! $package->purchasable)) {
            throw new InvalidArgumentException('Choose an available credit package.');
        }

        return $package;
    }

    public function version(string $id): object
    {
        return DB::table('commercial_credit_prices as v')->join('commercial_credit_packages as p', 'p.slug', '=', 'v.package_slug')
            ->where('v.id', $id)->first(['v.*', 'p.credits', 'p.purchasable'])
            ?? throw new InvalidArgumentException('Unknown credit price revision.');
    }

    public function renewable(string $id): object
    {
        $price = $this->version($id);
        $superseded = DB::table('commercial_credit_prices')->where('package_slug', $price->package_slug)
            ->where('version', '>', $price->version)->where('grandfather_existing', false)->exists();

        return $superseded ? $this->current($price->package_slug, false) : $price;
    }

    public function amount(object $price, string $currency, string $kind): int
    {
        $value = json_decode($price->prices, true, flags: JSON_THROW_ON_ERROR)[$currency][$kind] ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException('This package has no price for that currency and purchase type.');
        }

        return self::minor($value);
    }

    public static function minor(string $amount): int
    {
        if (! preg_match('/^[0-9]{1,9}\.[0-9]{2}$/D', $amount)) {
            throw new InvalidArgumentException('Use a positive amount with two decimal places.');
        }
        $minor = (int) str_replace('.', '', $amount);
        if ($minor < 1) {
            throw new InvalidArgumentException('Credit packages require a positive price.');
        }

        return $minor;
    }

    public static function money(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param array<string,mixed> $data */
    public function update(string $slug, string $actorId, array $data): void
    {
        $this->settings->change((int) $data['revision'], 'credit_package.updated', $actorId, function (object $settings) use ($slug, $data): array {
            $current = $this->current($slug, false);
            $enabled = DB::table('commercial_currencies')->where('enabled', true)->pluck('code')->all();
            $prices = [];
            foreach ($data['prices'] as $currency => $pair) {
                if (! in_array($currency, $enabled, true)) {
                    throw ValidationException::withMessages(['prices' => 'Choose an enabled currency.']);
                }
                if (empty($pair['one_time']) && empty($pair['recurring'])) {
                    continue;
                }
                $once = self::minor($pair['one_time'] ?? '');
                $recurring = filled($pair['recurring'] ?? null) ? self::minor($pair['recurring'])
                    : max(1, intdiv($once * (10000 - (int) $settings->recurring_discount_bps) + 5000, 10000));
                $prices[$currency] = ['one_time' => self::money($once), 'recurring' => self::money($recurring)];
            }
            if (! isset($prices['USD'])) {
                throw ValidationException::withMessages(['prices' => 'Every credit package requires USD prices.']);
            }
            $previous = json_decode($current->prices, true, flags: JSON_THROW_ON_ERROR);
            $prices += array_diff_key($previous, array_flip($enabled));
            ksort($prices);
            $version = (int) $current->version;
            if ($prices != $previous) {
                DB::table('commercial_credit_prices')->insert(['id' => (string) Str::uuid7(), 'package_slug' => $slug,
                    'version' => ++$version, 'prices' => json_encode($prices, JSON_THROW_ON_ERROR),
                    'grandfather_existing' => $data['grandfather_existing'] ?? true, 'created_at' => now('UTC')]);
            }
            DB::table('commercial_credit_packages')->where('slug', $slug)->update([
                'current_version' => $version, 'purchasable' => $data['purchasable'], 'updated_at' => now('UTC'),
            ]);

            return ['package' => $slug, 'before' => ['prices' => $previous, 'purchasable' => (bool) $current->purchasable],
                'after' => ['prices' => $prices, 'purchasable' => (bool) $data['purchasable'], 'version' => $version,
                    'grandfather_existing' => (bool) ($data['grandfather_existing'] ?? true)]];
        });
    }
}
