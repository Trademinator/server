<?php

namespace App\Domain\MarketData;

use Illuminate\Support\Facades\DB;

final class ExchangeAvailability
{
    public function __construct(private readonly ExchangeMetadata $metadata) {}

    public function report(): array
    {
        try {
            $entries = $this->metadata->all();
        } catch (MarketCatalogException $e) {
            return ['error' => $e->getMessage()];
        }

        $registered = DB::table('exchanges')->selectRaw('class, count(*) as registrations')->groupBy('class')->pluck('registrations', 'class');
        $subscriptions = DB::table('market_subscriptions as s')
            ->join('markets as m', 'm.market_id', '=', 's.market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->selectRaw('e.class, count(*) as total, count(case when s.active then 1 end) as active_count')
            ->groupBy('e.class')->get()->keyBy('class');

        $groups = array_fill_keys(['Available', 'Pending review', 'Unsupported', 'Removed', 'Registration required'], []);
        $affected = 0;
        $ids = array_unique([...array_keys($entries), ...$registered->keys()->all()]);
        sort($ids);
        foreach ($ids as $id) {
            $entry = $entries[$id] ?? null;
            $reason = $entry['access']['reason'] ?? '';
            $count = (int) ($registered[$id] ?? 0);
            [$status, $detail] = match (true) {
                $entry === null => ['Removed', 'Absent from installed CCXT'],
                in_array($reason, ['inspection_failed', 'source_changed', 'not_reviewed', 'invalid_review'], true) => ['Pending review', str_replace('_', ' ', $reason)],
                ! $entry['spot'] => ['Unsupported', 'No spot markets'],
                $entry['fetchOHLCV'] !== true => ['Unsupported', 'No native OHLCV'],
                ! array_intersect($entry['timeframes'], CandleTimeframe::SUPPORTED) => ['Unsupported', 'No supported candle period'],
                $reason === 'integration_unsupported' => ['Unsupported', $entry['access']['detail']],
                ! ExchangeMetadata::eligible($entry) => ['Pending review', 'Unconfirmed data access'],
                $count !== 1 => ['Registration required', $count === 0 ? 'Missing record' : 'Duplicate records'],
                default => ['Available', $entry['access']['state'] === 'public' ? 'Public' : 'Read-only credentials required'],
            };
            $active = (int) ($subscriptions[$id]->active_count ?? 0);
            $total = (int) ($subscriptions[$id]->total ?? 0);
            $groups[$status][] = compact('id', 'detail', 'active', 'total');
            if ($status !== 'Available') {
                $affected += $active;
            }
        }

        return compact('groups', 'affected');
    }
}
