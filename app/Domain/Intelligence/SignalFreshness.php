<?php

namespace App\Domain\Intelligence;

use App\Domain\MarketData\CandleTimeframe;
use App\Models\MarketSignal;

final class SignalFreshness
{
    public function __construct(private CandleTimeframe $timeframe) {}

    public function forSignal(MarketSignal $signal): ?int
    {
        if (! isset($signal->payload['signal_expiry'])) {
            return $this->expiresAt($signal->decision_at_ms, $signal->period);
        }

        $deadline = $signal->payload['signal_expiry']['expires_at_ms'] ?? null;

        if (! is_int($deadline) || $signal->decision_at_ms === null || ! in_array($signal->period, CandleTimeframe::SUPPORTED, true)) {
            return null;
        }
        $next = $this->timeframe->next($signal->decision_at_ms, $signal->period);

        return $deadline > $next && $deadline <= $this->timeframe->next($next, $signal->period) ? $deadline : null;
    }

    public function featureDeadline(int $close, string $period): ?int
    {
        if (! config('intelligence.adaptive_signal_expiry')) {
            return $this->expiresAt($close, $period);
        }

        // A shorter fixed wall clock cutoff here would preempt a valid daily signal.
        return $this->timeframe->next($this->timeframe->next($close, $period), $period);
    }

    public function expiresAt(
        ?int $decisionAtMs,
        string $period,
        ?int $maxAgePeriods = null,
        ?int $maxAgeSeconds = null,
    ): ?int {
        if ($decisionAtMs === null || ! in_array($period, CandleTimeframe::SUPPORTED, true)) {
            return null;
        }

        $maxAgePeriods ??= (int) config('intelligence.max_signal_age_periods');
        $maxAgeSeconds ??= (int) config('intelligence.max_signal_age_seconds');

        $periodExpiry = $decisionAtMs;
        for ($i = 0; $i < max(0, $maxAgePeriods); $i++) {
            $periodExpiry = $this->timeframe->next($periodExpiry, $period);
        }

        $wallClockExpiry = $decisionAtMs + max(60, $maxAgeSeconds) * 1000;

        return min($periodExpiry, $wallClockExpiry);
    }
}
