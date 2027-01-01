<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\SignalFreshness;
use App\Domain\MarketData\CandleTimeframe;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class PredictMarketIntelligence extends Command
{
    protected $signature = 'trademinator:signal {exchange} {symbol} {period}
        {--raw : Compute a raw, unfiltered Action proposal without advancing signal memory}
        {--recorded : Read the latest recorded Server observation without running inference}
        {--expiry-at= : Explain current expiry limits for a recorded decision in Unix milliseconds (period may be auto)}';

    protected $description = 'Explain the recorded Server signal, or explicitly inspect a raw Action proposal';

    public function handle(MarketIntelligence $intelligence): int
    {
        try {
            if ($this->option('expiry-at') !== null) {
                if ($this->option('raw')) {
                    throw new RuntimeException('Expiry inspection only supports recorded signals.');
                }
                $report = $this->expiryReport((string) $this->option('expiry-at'));
                $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

                return self::SUCCESS;
            }
            (new CandleTimeframe)->next(0, $this->argument('period'));
            if ($this->option('raw') && $this->option('recorded')) {
                throw new RuntimeException('Choose --raw or --recorded, not both.');
            }
            $recorded = $this->option('recorded') || (config('signal_memory.enabled') && ! $this->option('raw'));
            $signal = $recorded ? $this->recordedSignal()
                : $intelligence->predict($this->argument('exchange'), $this->argument('symbol'), $this->argument('period'));
            $this->line(json_encode($signal, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }

    /** Use the published adaptive deadline or evaluate the legacy limits for untagged rows. */
    private function expiryReport(string $timestamp): array
    {
        $decision = filter_var($timestamp, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($decision === false) {
            throw new RuntimeException('Supply a positive decision timestamp in Unix milliseconds.');
        }
        $period = $this->argument('period');
        if ($period !== 'auto') {
            (new CandleTimeframe)->next(0, $period);
        }
        $market = Market::query()->with('feed')
            ->where('symbol', $this->argument('symbol'))
            ->whereHas('exchange', fn ($query) => $query->where('class', $this->argument('exchange')))->firstOrFail();
        $records = MarketSignal::query()->where('market_id', $market->getKey())
            ->where('decision_at_ms', $decision)
            ->when($period !== 'auto', fn ($query) => $query->where('period', $period))
            ->orderByDesc('recorded_at_ms')->orderByDesc('market_signal_id')
            ->get(['market_signal_id', 'period', 'model_id', 'recorded_at_ms', 'decision_at_ms', 'payload']);
        if ($records->isEmpty()) {
            throw new RuntimeException('No recorded signal matches this market, period and decision timestamp.');
        }

        $freshness = app(SignalFreshness::class);
        $results = [];
        foreach ($records as $record) {
            $expiry = $freshness->forSignal($record);
            $results[] = [
                'signal_id' => $record->getKey(),
                'model_id' => $record->model_id,
                'recorded_at_ms' => $record->recorded_at_ms,
                'period' => $record->period,
                'recalculated_expires_at_ms' => $expiry,
                'signal_expiry' => $record->payload['signal_expiry'] ?? null,
                'publication_origin' => $record->payload['publication_origin'] ?? null,
                'publication_delay_ms' => $record->recorded_at_ms - $decision,
                'missed_next_close' => $record->recorded_at_ms >= app(CandleTimeframe::class)->next($decision, $record->period),
                'lifetime_seconds' => $expiry === null ? null : intdiv($expiry - $decision, 1000),
                'default_expires_at_ms' => $freshness->expiresAt($decision, $record->period, 2, 86400),
            ];
        }

        return [
            'read_only' => true,
            'decision_at_ms' => $decision,
            'selected_period_now' => $market->feed?->selected_period,
            'configuration_cached' => app()->configurationIsCached(),
            'max_signal_age_periods' => (int) config('intelligence.max_signal_age_periods'),
            'max_signal_age_seconds' => (int) config('intelligence.max_signal_age_seconds'),
            'observations' => $results,
        ];
    }

    private function recordedSignal(): array
    {
        $market = Market::query()->with('feed', 'latestSignal')
            ->where('symbol', $this->argument('symbol'))
            ->whereHas('exchange', fn ($query) => $query->where('class', $this->argument('exchange')))->first();
        $signal = $market?->latestSignal;
        $period = $this->argument('period');
        if ($signal === null || $signal->period !== $period || $market->feed?->selected_period !== $period) {
            throw new RuntimeException('No recorded observation for this selected market period. Let the signal recorder run, or use --raw for an unfiltered diagnostic.');
        }
        $expiresAt = app(SignalFreshness::class)->forSignal($signal);
        $payload = $signal->payload;
        unset($payload['signal_memory_state']);
        $payload['observation'] = [
            'source' => 'journal', 'read_only' => true, 'signal_id' => $signal->getKey(),
            'recorded_at_ms' => $signal->recorded_at_ms, 'expires_at_ms' => $expiresAt,
            'is_fresh' => ! in_array($market->feed->status, MarketFeed::UNAVAILABLE, true)
                && $signal->decision_at_ms !== null && $signal->decision_at_ms <= now()->getTimestampMs()
                && $expiresAt !== null && now()->getTimestampMs() < $expiresAt,
        ];

        return $payload;
    }
}
