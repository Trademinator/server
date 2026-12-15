<?php

namespace App\Domain\Intelligence;

use App\Domain\Operations\QueuePriority;
use App\Domain\Research\DatasetStore;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Bounded reads of subscribed, selected-period, ready published research sources. */
final class TournamentDispatchCandidates
{
    public function __construct(private QueuePriority $priority, private DatasetStore $datasets, private ModelStore $models) {}

    private function selectedMarkets(): Builder
    {
        return DB::table('markets as m')
            ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->join('market_feeds as f', 'f.market_id', '=', 'm.market_id')
            ->joinSub($this->priority->subscriberCountsQuery(), 'subscribers', 'subscribers.market_id', '=', 'm.market_id')
            ->whereNotNull('f.selected_period')->where('subscribers.subscriber_count', '>', 0);
    }

    public function stillSelected(array $source): bool
    {
        return $this->selectedMarkets()->where('e.class', $source['exchange'])->where('m.symbol', $source['symbol'])
            ->where('f.selected_period', $source['period'])->exists();
    }

    public function eligibleHeads(?string $week = null): Generator
    {
        $markets = $this->selectedMarkets()
            ->orderByDesc('subscribers.subscriber_count')->orderBy('m.market_id')
            ->select('m.market_id', 'e.class', 'm.symbol', 'f.selected_period')->lazy(100);
        foreach ($markets->chunk(100) as $batch) {
            $keys = $batch->map(fn ($market): string => ModelStore::marketKey($market->class, $market->symbol, $market->selected_period))->all();
            if ($week !== null) {
                $scheduled = DB::table('weekly_tournament_cycles')->whereIn('market_key', $keys)
                    ->where('week_start', $week)->pluck('market_key')->all();
                $keys = array_diff($keys, $scheduled);
            }
            $heads = DB::table('intelligence_heads as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
                ->whereIn('h.market_key', $keys)->select('h.market_key', 'm.model_id', 'm.dataset_id', 'm.sha256')
                ->selectRaw(ModelStore::readinessReportSql('m.report').' as report')->get()->keyBy('market_key');
            foreach ($keys as $key) {
                $head = $heads->get($key);
                if ($head === null) {
                    continue;
                }
                $report = json_decode($head->report, true);
                if (! ModelStore::isReadyReport($report) || $this->models->currentUnavailableReason($head->model_id, $head->sha256, $report) !== null) {
                    continue;
                }
                $files = $this->datasets->artifactFiles($head->dataset_id);
                if ($files['manifest'] && $files['rows']) {
                    $head->market_key = $key;
                    yield $head;
                }
            }
        }
    }

    /** Existing legacy shadow publisher only; fair run history is never consumed here. */
    public function unpublishedLegacyLeader(string $dataset): bool
    {
        $record = DB::table('intelligence_tournaments')->where('dataset_id', $dataset)->value('report');
        if ($record === null) {
            return false;
        }
        $report = json_decode($record, true);
        if (($report['version'] ?? null) !== ResearchTournament::VERSION) {
            return false;
        }
        $files = $this->datasets->artifactFiles($dataset);
        if (! $files['manifest'] || ! $files['rows']) {
            return false;
        }
        foreach (['outcome', 'action'] as $target) {
            $algorithm = $report['tasks'][$target]['research_leader'] ?? null;
            if (is_string($algorithm) && ($report['tasks'][$target]['candidates'][$algorithm]['eligible'] ?? false)
                && ! DB::table('tournament_shadow_models')->where('dataset_id', $dataset)->where('task', $target)->where('algorithm', $algorithm)->exists()) {
                return true;
            }
        }

        return false;
    }
}
