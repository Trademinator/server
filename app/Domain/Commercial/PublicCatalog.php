<?php

declare(strict_types=1);

namespace App\Domain\Commercial;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class PublicCatalog
{
    /** @return list<string> */
    public function currencies(object $settings): array
    {
        return Cache::remember("commercial:currencies:com4:{$settings->revision}", 300, fn (): array => DB::table('commercial_currencies')
            ->where('enabled', true)->orderBy('code')->pluck('code')->all());
    }

    /** @return array<string,array<string,mixed>> */
    public function plans(object $settings, string $currency, string $language = 'en', string $period = 'both'): array
    {
        if (! in_array($currency, $this->currencies($settings), true)) {
            return [];
        }
        $rows = Cache::remember("commercial:packages:com4:{$settings->revision}", 300, fn (): array => DB::table('commercial_credit_packages as p')
            ->join('commercial_credit_prices as v', function (JoinClause $join): void {
                $join->on('p.slug', '=', 'v.package_slug')->on('p.current_version', '=', 'v.version');
            })->whereIn('p.slug', array_keys(CreditPackages::QUANTITIES))->orderBy('p.sort_order')->orderBy('p.slug')
            ->get(['p.slug', 'p.credits', 'p.translations', 'p.purchasable', 'v.id', 'v.version', 'v.prices'])
            ->map(static fn (object $row): array => (array) $row)->all());
        $plans = [];
        foreach ($rows as $row) {
            $prices = json_decode($row['prices'], true, flags: JSON_THROW_ON_ERROR)[$currency] ?? null;
            if (! isset($prices['one_time'], $prices['recurring'])) {
                continue;
            }
            $translations = json_decode($row['translations'], true, flags: JSON_THROW_ON_ERROR);
            $text = array_filter($translations[$language] ?? [], static fn (mixed $field): bool => filled($field)) + $translations['en'];
            $pricing = ['currency' => $currency, 'tax_inclusive' => (bool) $settings->tax_inclusive];
            foreach (['one_time', 'recurring'] as $type) {
                if ($period === 'both' || $period === $type) {
                    $pricing[$type] = $prices[$type];
                }
            }
            $plans[$row['slug']] = ['slug' => $row['slug'], 'version' => (int) $row['version'], 'price_id' => $row['id'],
                'name' => $text['name'], 'description' => $text['description'] ?? '', 'feature_descriptions' => array_values($text['features'] ?? []),
                'credits' => (int) $row['credits'], 'pricing' => $pricing, 'recurring_interval' => 'monthly',
                'purchasable' => (bool) $row['purchasable']];
        }

        return $plans;
    }
}
