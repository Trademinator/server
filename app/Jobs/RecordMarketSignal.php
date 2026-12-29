<?php

namespace App\Jobs;

use App\Domain\Commercial\MarketReadiness;
use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalJournal;
use App\Models\Market;
use App\Models\MarketFeature;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class RecordMarketSignal implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    // Keep one pending recording until processing succeeds or fails terminally.
    public int $uniqueFor = 0;

    public array $backoff = [60];

    public function __construct(public string $marketId)
    {
        $this->onQueue((string) config('intelligence.signals.queue', 'signals'));
        $this->onConnection(config('intelligence.signals.connection') ?: null);
    }

    public function uniqueId(): string
    {
        return $this->marketId;
    }

    public static function wake(string $exchange, string $symbol, string $period): void
    {
        if (! config('dashboard.signals_enabled') || ! config('intelligence.enabled')
            || in_array(config('queue.default'), ['sync', 'null'], true)) {
            return;
        }
        $id = Market::query()->where('symbol', $symbol)->whereHas('exchange', fn ($q) => $q->where('class', $exchange))
            ->whereHas('feed', fn ($q) => $q->where('selected_period', $period))
            ->whereHas('subscriptions', fn ($q) => $q->where('active', true))->value('market_id');
        if ($id) {
            self::dispatch($id)->afterCommit();
        }
    }

    public static function inputs(Market $market, string $period): array
    {
        $exchange = $market->exchange->class;
        $latest = MarketFeature::query()->where('exchange', $exchange)->where('symbol', $market->symbol)
            ->where('period', $period)->where('version', FeatureEngine::VERSION)
            ->where('available_at_ms', '<=', now()->getTimestampMs())->max('available_at_ms');
        $revision = DB::table('market_history_backfills')->where('market_id', $market->market_id)
            ->where('period', $period)->value('feature_revision');
        $key = ModelStore::marketKey($exchange, $market->symbol, $period);
        $model = DB::table('intelligence_heads')->where('market_key', $key)->value('model_id');
        $ready = $model && app(MarketReadiness::class)->ready($market->market_id);

        // A failed training run can change the waiting reason without advancing the head.
        $forecast = DB::table('intelligence_outcome_heads')->where('market_key', $key)->value('outcome_id');
        $modelInput = $model;
        if (! $model) {
            $attempt = DB::table('intelligence_models')->where('market_key', $key)
                ->orderByDesc('created_at')->orderByDesc('model_id')->value('model_id');
            $modelInput = $attempt ? 'candidate:'.$attempt : null;
        }

        return [hash('sha256', json_encode([$period, $latest, (int) $revision, $modelInput, $forecast, $ready,
            FeatureEngine::VERSION], JSON_THROW_ON_ERROR)), $latest];
    }

    public function handle(SignalJournal $journal): void
    {
        $market = Market::query()->with('feed', 'exchange')->find($this->marketId);
        if ($market !== null && config('dashboard.signals_enabled') && config('intelligence.enabled')) {
            $period = $market->feed?->selected_period;
            if (! $period || ! $market->subscriptions()->where('active', true)->exists()) {
                return;
            }
            [$hash, $latest] = self::inputs($market, $period);
            if ($hash === $market->feed->signal_input_hash) {
                return;
            }
            $journal->recordPending($market);
            $signal = $market->latestSignal()->first();
            if ($signal && $signal->period === $period && $signal->reason !== 'model_unavailable'
                && ($latest === null || in_array($signal->reason, ['no_model', ...ModelStore::ACTION_REJECTIONS], true) || (int) $signal->decision_at_ms >= (int) $latest)) {
                $market->feed()->where('selected_period', $period)->update(['signal_input_hash' => $hash]);
            }
        }
    }
}
