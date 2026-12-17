<?php

namespace App\Domain\Client;

use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalSemantics;
use App\Domain\MarketData\CandleTimeframe;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Trademinator\Indicators\Indicators;

final class HypotheticalInference
{
    public function __construct(
        private ReplayIntelligence $replay,
        private TickerRepository $tickers,
        private ClientMarketAccess $access,
        private CommercialEntitlements $entitlements,
    ) {}

    private function key(MarketSubscription $item, string $id): string
    {
        return 'm61a:'.hash('sha256', implode('|', [$item->user_id, $item->getKey(), $item->market_id, $id]));
    }

    /** Only immutable, completed source bars enter the private inference context. */
    public function attach(MarketSubscription $item, array $signal, ?array $input = null): array
    {
        if (! $item->active || $item->pending_target || ! in_array($signal['action'] ?? null, ['buy', 'sell'], true)
            || ! is_numeric($signal['confidence'] ?? null) || ! isset($signal['model_id'], $signal['decision_at_ms'])) {
            return $signal;
        }
        try {
            $live = $input === null;
            $period = $signal['period'];
            $start = (int) $signal['decision_at_ms'];
            $now = now()->getTimestampMs();
            $timeframe = new CandleTimeframe;
            $end = $timeframe->next($start, $period);
            $expires = min($end, $signal['expires_at_ms'] ?? $end);
            if ($now < $start || $expires <= $now || ($input['intelligence'] ?? 'current') !== 'current') {
                return $signal;
            }
            if ($live) {
                if (! $signal['is_fresh'] || ! $signal['is_current_model']) {
                    return $signal;
                }
                $venue = $item->market->exchange->class;
                $input = ['family' => 'production', 'intelligence' => 'current', 'source_exchange' => $venue,
                    'model_exchange' => $venue, 'model_id' => $signal['model_id'], 'period' => $period,
                    'decision_at_ms' => $start, 'candles' => []];
                foreach ($this->tickers->streamHistory($venue, $item->market->symbol, $period, max(0, $start - 500 * ($end - $start)), $start - 1) as $ms => $bar) {
                    $input['candles'][] = self::bar((int) $ms, $bar);
                }
            }
            $rows = $input['candles'];
            // Only issue short-lived contexts for the current decision. Ordinary replay remains unbounded by this cache policy.
            if ($live && isset($signal['reference_price']) && $rows && bccomp((string) end($rows)[4], (string) $signal['reference_price'], 24) !== 0) {
                return $signal;
            }
            if (count($rows) < 16 || $timeframe->next(end($rows)[0], $period) !== $start) {
                return $signal;
            }
            if ($live) {
                foreach ($rows as $index => $row) {
                    if ($index && $timeframe->next($rows[$index - 1][0], $period) !== $row[0]) {
                        return $signal;
                    }
                }
            }
            $record = $this->version($input, $item->market->symbol);
            if (! $record) {
                return $signal;
            }
            $indicators = new Indicators;
            $ticks = array_map(fn ($r) => ['microtimestamp' => $r[0], 'open' => $r[1], 'high' => $r[2],
                'low' => $r[3], 'close' => $r[4], 'volume' => $r[5]], $rows);
            $indicators->normalize_ticker($ticks);
            $atrKey = $indicators->atr($ticks, 14);
            $atr = (string) end($ticks)[$atrKey];
            if (bccomp($atr, '0', 24) <= 0) {
                return $signal;
            }
            $id = (string) Str::uuid();
            $context = ['context_id' => $id, 'supported' => true, 'server_atr' => bcadd($atr, '0', 24),
                'server_atrp' => bcdiv(bcmul($atr, '100', 24), (string) end($ticks)['close'], 24),
                'timeframe' => $period, 'lookback' => 14, 'smoothing' => 'smma', 'closed_at_ms' => $start,
                'expires_at_ms' => $expires];
            foreach ($this->tickers->streamHistory($input['source_exchange'], $item->market->symbol, $period, $start, $start) as $ms => $bar) {
                $observedAt = (int) ($bar['observed_at_ms'] ?? $bar['updated_at_ms'] ?? 0);
                if (! $observedAt && (int) $ms === $start) {
                    $ticker = Ticker::query()->where('exchange', $input['source_exchange'])
                        ->where('symbol', $item->market->symbol)->where('period', $period)
                        ->where('microtimestamp', $start)->first(['updated_at']);
                    $observedAt = $ticker?->updated_at?->getTimestampMs() ?? 0;
                }
                if ((int) $ms === $start && $observedAt > $start && $observedAt <= $now) {
                    $context['observed'] = self::bar($start, $bar);
                    $context['elapsed_ms'] = $observedAt - $start;
                }
            }
            $snapshot = ['input' => $input, 'live' => $live, 'signal' => $signal['id'] ?? null,
                'expires' => $expires, 'checksum' => $record, 'issued' => $now, 'symbol' => $item->market->symbol];
            $encoded = gzencode(json_encode($snapshot, JSON_THROW_ON_ERROR), 1);
            if ($encoded !== false && Cache::put($this->key($item, $id), base64_encode($encoded), (int) ceil(($expires - $now) / 1000))) {
                $signal['backup_context'] = $context;
                $signal['expires_at_ms'] ??= $expires;
            }
        } catch (\Throwable $error) {
            report($error);
        }

        return $signal;
    }

    private static function bar(int $ms, array $row): array
    {
        return [$ms, (string) $row['open'], (string) $row['high'], (string) $row['low'], (string) $row['close'], (string) $row['volume']];
    }

    private function version(array $input, string $symbol): ?string
    {
        $key = ModelStore::marketKey($input['model_exchange'], $symbol, $input['period']);
        if ($input['family'] === 'shadow') {
            return DB::table('tournament_shadow_models')->where('shadow_model_id', $input['model_id'])
                ->where('market_key', $key)->where('task', 'action')->value('sha256');
        }
        if (DB::table('intelligence_heads')->where('market_key', $key)->value('model_id') !== $input['model_id']) {
            return null;
        }

        return DB::table('intelligence_models')->where('market_key', $key)->where('model_id', $input['model_id'])->value('sha256');
    }

    public function evaluate(User $user, MarketSubscription $item, array $data): array
    {
        $key = $this->key($item, $data['context_id']);
        $blob = Cache::get($key);
        abort_unless(is_string($blob), 409, 'Refresh the original signal.');
        $snapshot = json_decode(gzdecode(base64_decode($blob, true)), true, 512, JSON_THROW_ON_ERROR);
        $input = $snapshot['input'];
        $now = now()->getTimestampMs();
        $start = (int) $input['decision_at_ms'];
        $at = $data['projected_at_ms'];
        $expires = $snapshot['expires'];
        abort_if($now >= $expires || $at <= $snapshot['issued'] || $at >= $expires
            || $data['model_id'] !== $input['model_id'] || $item->market->symbol !== $snapshot['symbol'], 409);
        $this->access->assertReplayAvailable($item, $input['source_exchange'], $input['model_exchange']);
        if ($snapshot['live']) {
            $ids = $this->entitlements->marketIds($user);
            abort_unless($ids === null || in_array($item->market_id, $ids, true), 403);
            abort_if($item->market->latestSignal?->getKey() !== $snapshot['signal']
                || $item->market->feed?->selected_period !== $input['period']
                || $item->market->exchange->class !== $input['model_exchange'], 409);
        } else {
            $this->entitlements->assertPaper($user, $item, $input['model_exchange']);
        }
        abort_if($this->version($input, $snapshot['symbol']) !== $snapshot['checksum'], 409);
        $candle = self::candidate($data, $start, $now);
        $pin = hash('sha256', json_encode([$at, $data['observed'], $data['elapsed_ms']], JSON_THROW_ON_ERROR));
        Cache::add($key.':pin', $pin, max(1, (int) ceil(($expires - $now) / 1000)));
        abort_unless(Cache::get($key.':pin') === $pin, 409, 'Projection context changed.');
        $result = $this->replay->infer($input, $snapshot['symbol'], $candle, $at);
        abort_if(now()->getTimestampMs() >= $expires || $this->version($input, $snapshot['symbol']) !== $snapshot['checksum'], 409);
        $current = $this->access->active($user, $item->getKey());
        abort_if($current->pending_target || $current->market_id !== $item->market_id
            || ($snapshot['live'] && $current->market->latestSignal?->getKey() !== $snapshot['signal']), 409);
        $signal = $result['signal'];
        $comparable = in_array($signal['reason'] ?? null, ['supported', 'degraded_action_only'], true)
            && is_numeric($signal['confidence'] ?? null);

        return ['api_version' => 1, 'model_id' => $input['model_id'], 'context_id' => $data['context_id'],
            'projected_at_ms' => $at, 'price' => $candle[4], 'comparable' => $comparable,
            'action' => SignalSemantics::clientAction($signal['action'], $signal['reason']),
            'confidence' => $comparable ? (float) $signal['confidence'] : null];
    }

    public static function candidate(array $data, int $start, int $now): array
    {
        $observed = $data['observed'];
        $candle = $data['candle'];
        $elapsed = $data['elapsed_ms'];
        $target = $data['projected_at_ms'] - $start;
        $invalid = static fn () => throw ValidationException::withMessages(['candle' => 'Invalid partial candle or volume.']);
        if ($elapsed <= 0 || $elapsed > $now - $start || $elapsed > $target) {
            $invalid();
        }
        foreach ([$observed, $candle] as $bar) {
            if ($bar[0] !== $start) {
                $invalid();
            }
            foreach (array_slice($bar, 1, null, true) as $i => $v) {
                if (! is_string($v) || ! preg_match('/^\d{1,40}(?:\.\d{1,24})?$/D', $v) || ($i !== 5 && bccomp($v, '0', 24) <= 0)) {
                    $invalid();
                }
            }
            foreach ([$bar[1], $bar[4]] as $value) {
                if (bccomp($value, $bar[2], 24) > 0 || bccomp($value, $bar[3], 24) < 0) {
                    $invalid();
                }
            }
        }
        $volume = bcadd($observed[5], bcdiv(bcmul($observed[5], (string) ($target - $elapsed), 24), (string) $elapsed, 24), 24);
        $high = bccomp($candle[4], $observed[2], 24) > 0 ? $candle[4] : $observed[2];
        $low = bccomp($candle[4], $observed[3], 24) < 0 ? $candle[4] : $observed[3];
        foreach ([1 => $observed[1], 2 => $high, 3 => $low, 5 => $volume] as $i => $expected) {
            if (bccomp($candle[$i], $expected, 24) !== 0) {
                $invalid();
            }
        }

        return $candle;
    }
}
