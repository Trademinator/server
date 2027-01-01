<?php

namespace App\Domain\Intelligence;

use App\Domain\Commercial\MarketDemand;
use App\Domain\Features\FeatureEngine;
use App\Jobs\TrainMarketIntelligence;
use App\Models\MarketFeed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class InitialMarketTraining
{
    public function __construct(private readonly ProductionTargetSelector $targets) {}

    /** Start the normal validated snapshot workflow as soon as a first fit is possible. */
    public function dispatch(string $exchange, string $symbol, string $period): void
    {
        if (! config('intelligence.enabled') || in_array(config('queue.default'), ['sync', 'null'], true)) {
            return;
        }

        $key = ModelStore::marketKey($exchange, $symbol, $period);
        if (DB::table('intelligence_heads')->where('market_key', $key)->exists()) {
            return;
        }

        $feed = MarketFeed::query()->where('selected_period', $period)
            ->whereNotIn('status', MarketFeed::UNAVAILABLE)
            ->whereHas('market', fn ($q) => $q->where('symbol', $symbol)
                ->whereHas('exchange', fn ($q) => $q->where('class', $exchange)))
            ->whereHas('market.subscriptions', fn ($q) => $q->where(MarketDemand::forPreparation(...))
                ->whereHas('user', fn ($user) => $user->whereNull('suspended_at')))->first();

        // An in-flight history rebuild owns its own feature and training chain.
        if (! $feed || DB::table('market_history_backfills')->where('market_id', $feed->market_id)
            ->where('period', $period)->whereColumn('history_revision', '>', 'trained_revision')->exists()) {
            return;
        }

        // A lower bound only. The snapshot builder still verifies source candles,
        // finalized labels, continuity and feature eligibility before training.
        $minimum = $this->targets->forTraining()->action->minimumRows((int) config('intelligence.horizon'));
        $available = DB::table('market_features')->where(compact('exchange', 'symbol', 'period'))
            ->where('version', FeatureEngine::VERSION)->where('available_at_ms', '<=', now()->getTimestampMs())
            ->offset(max(0, $minimum - 1))->value('microtimestamp');
        if ($available === null || DB::table('intelligence_models')->where('market_key', $key)->exists()) {
            return;
        }

        // Share the scheduled generation and its unique lock, including concurrent subscribers.
        $job = new TrainMarketIntelligence($exchange, $symbol, $period, now()->startOfWeek()->format('Y-m-d'));
        if (! Cache::has('trademinator:intelligence-week:'.$job->uniqueId())) {
            dispatch($job->onQueue((string) config('intelligence.queue'))->afterCommit());
        }
    }
}
