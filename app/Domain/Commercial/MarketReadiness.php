<?php

namespace App\Domain\Commercial;

use App\Domain\Intelligence\ModelStore;
use App\Domain\MarketData\CandleTimeframe;
use App\Models\MarketFeed;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarketReadiness
{
    public function __construct(private readonly ModelStore $models) {}

    /** Only an explicit terminal marker can release a slot automatically. */
    public function delisted(string $marketId): bool
    {
        return DB::table('market_feeds')->where('market_id', $marketId)->where('status', 'delisted')->exists();
    }

    /** Use the actual published Action head, including its compatibility and artifact checksum. */
    public function ready(string $marketId): bool
    {
        $feed = DB::table('market_feeds as f')
            ->join('markets as m', 'm.market_id', '=', 'f.market_id')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('f.market_id', $marketId)->whereNotIn('f.status', MarketFeed::UNAVAILABLE)
            ->first(['e.class', 'm.symbol', 'f.selected_period']);
        if ($feed === null || ! in_array($feed->selected_period, CandleTimeframe::SUPPORTED, true)) {
            return false;
        }

        $key = ModelStore::marketKey($feed->class, $feed->symbol, $feed->selected_period);

        return $this->usable($this->heads()->where('h.market_key', $key)->first());
    }

    /** @return array<string,string> Public display options only. Mutations always recheck the exact market. */
    public function choices(): array
    {
        $choices = [];
        $query = DB::table('market_feeds as f')->join('markets as m', 'f.market_id', '=', 'm.market_id')
            ->join('exchanges as e', 'm.exchange_id', '=', 'e.exchange_id')
            ->whereNotIn('f.status', MarketFeed::UNAVAILABLE)->whereIn('f.selected_period', CandleTimeframe::SUPPORTED)
            ->select('f.market_id', 'e.class', 'm.symbol', 'f.selected_period');
        $query->chunkById(40, function ($rows) use (&$choices): void {
            $markets = [];
            foreach ($rows as $row) {
                $markets[ModelStore::marketKey($row->class, $row->symbol, $row->selected_period)] = $row;
            }
            foreach ($this->heads()->whereIn('h.market_key', array_keys($markets))->get() as $head) {
                if ($this->usable($head)) {
                    $row = $markets[$head->market_key];
                    $choices[$row->market_id] = $row->class.' · '.$row->symbol;
                }
            }
        }, 'f.market_id', 'market_id');
        asort($choices, SORT_STRING);

        return $choices;
    }

    private function heads(): Builder
    {
        return DB::table('intelligence_heads as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
            ->whereColumn('h.market_key', 'm.market_key')
            ->select(['h.market_key', 'm.model_id', 'm.sha256'])
            ->selectRaw(ModelStore::readinessReportSql('m.report').' as report');
    }

    private function usable(?object $head): bool
    {
        if ($head === null || ! Str::isUuid($head->model_id)) {
            return false;
        }
        $report = json_decode($head->report, true);

        return is_array($report)
            && ($report['trained_as_of_ms'] ?? 0) <= now()->getTimestampMs()
            && $this->models->currentUnavailableReason($head->model_id, $head->sha256, $report) === null;
    }
}
