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
        return Cache::remember("commercial:currencies:v1:{$settings->revision}", 300, fn (): array => DB::table('commercial_currencies')
            ->where('enabled', true)->orderBy('code')->pluck('code')->all());
    }

    /**
     * Cache only the current public definitions. Slugs, filters and request hosts
     * never enter cache keys. Every committed commercial edit advances revision.
     *
     * @return array<string, array<string, mixed>>
     */
    public function plans(object $settings, string $currency, string $language = 'en', string $period = 'both'): array
    {
        if (! in_array($currency, $this->currencies($settings), true)) {
            return [];
        }

        $rows = Cache::remember("commercial:plans:v1:{$settings->revision}", 300, fn (): array => DB::table('commercial_plans as plans')
            ->join('commercial_plan_versions as versions', function (JoinClause $join): void {
                $join->on('versions.plan_id', '=', 'plans.id')->on('versions.version', '=', 'plans.current_version');
            })
            ->where('plans.is_public', true)->where('plans.status', 'active')
            ->orderBy('plans.sort_order')->orderBy('plans.slug')
            ->get(['plans.slug', 'plans.translations', 'plans.purchasable', 'versions.version', 'versions.market_slots',
                'versions.monthly_onboardings', 'versions.prices', 'versions.paper_trading', 'versions.live_trading'])
            ->map(static fn (object $row): array => (array) $row)->all());

        $plans = [];
        foreach ($rows as $row) {
            $prices = json_decode($row['prices'], true, flags: JSON_THROW_ON_ERROR)[$currency] ?? null;
            if (! isset($prices['monthly'], $prices['annual'])) {
                continue;
            }
            $pricing = ['currency' => $currency, 'tax_inclusive' => (bool) $settings->tax_inclusive];
            foreach (['monthly', 'annual'] as $interval) {
                if ($period === 'both' || $period === $interval) {
                    $pricing[$interval] = (string) $prices[$interval];
                }
            }
            $translations = json_decode($row['translations'], true, flags: JSON_THROW_ON_ERROR);
            $text = array_filter($translations[$language] ?? [], static fn (mixed $field): bool => filled($field)) + $translations['en'];
            $plans[$row['slug']] = [
                'slug' => $row['slug'],
                'version' => (int) $row['version'],
                'name' => $text['name'],
                'description' => $text['description'] ?? '',
                'feature_descriptions' => array_values($text['features'] ?? []),
                'market_slots' => (int) $row['market_slots'],
                'monthly_onboardings' => (int) $row['monthly_onboardings'],
                'pricing' => $pricing,
                'features' => ['paper_trading' => (bool) $row['paper_trading'], 'live_trading' => (bool) $row['live_trading']],
                'purchasable' => (bool) $row['purchasable'],
            ];
        }

        return $plans;
    }
}
