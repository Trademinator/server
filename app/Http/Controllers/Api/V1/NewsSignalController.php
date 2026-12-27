<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Client\ClientMarketAccess;
use App\Domain\Client\ClientSignalPayload;
use App\Domain\Client\HypotheticalInference;
use App\Domain\Client\ReplayIntelligence;
use App\Domain\Commercial\MarketHours;
use App\Domain\Intelligence\SignalSemantics;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\News\NewsChecks;
use App\Domain\News\NewsMetrics;
use App\Http\Controllers\Controller;
use App\Models\MarketSubscription;
use App\Repositories\TickerRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NewsSignalController extends Controller
{
    public function __invoke(Request $request, string $subscription, NewsChecks $checks, ClientMarketAccess $access, ClientSignalPayload $signals): JsonResponse
    {
        NewsMetrics::hit('signal_check');
        $data = $request->validate(['instruction_id' => 'required|uuid', 'instance_id' => 'required|uuid', 'revision' => 'required|integer|min:1',
            'request_id' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/D'], 'mode' => 'required|in:paper,live', 'period' => 'required|string|max:12',
            'observed_at_ms' => 'required|integer|min:1', 'partial_candle' => 'required|array|list|size:6']);
        abort_unless($request->header('X-Trademinator-Instance') === $data['instance_id'], 403);
        $lock = Cache::lock('news:check:'.$data['instruction_id'], 60);
        abort_unless($lock->get(), 409);
        try {
            $delivery = DB::table('news_deliveries')->where(['subscription_id' => $subscription, 'instance_id' => $data['instance_id'], 'mode' => $data['mode']])
                ->find($data['instruction_id']);
            abort_unless($delivery, 404);
            $now = now()->getTimestampMs();
            $at = (int) $data['observed_at_ms'];
            abort_if($delivery->cancelled || $delivery->revision !== $data['revision'] || $delivery->selected_period !== $data['period']
                || $at < $delivery->execute_at_ms || $at > $now || $at < $now - 15000 || $now >= $delivery->expires_at_ms, 409);
            $item = $access->active($request->user(), $subscription);
            $market = $item->market;
            abort_if($item->pending_target || $market->feed?->selected_period !== $data['period'] || $market->exchange->class !== $delivery->exchange || $market->symbol !== $delivery->symbol, 409);
            $authorize = function () use ($checks, $request, $subscription, $data, $delivery, $item) {
                $snapshot = app(MarketHours::class)->snapshot($request->user(), $data['instance_id']);
                $scope = array_column($snapshot['markets'], null, 'subscription_id')[$subscription] ?? null;
                abort_unless($checks->allowed($scope, $data['mode']), 403);
                abort_unless(isset($checks->times([$item->market_id], now()->getTimestampMs())[$item->market_id][$delivery->execute_at_ms]), 409);
            };
            $authorize();
            $head = $signals->for($item);
            abort_unless(($head['is_current_model'] ?? false) && $head['is_fresh'], 409);
            $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($delivery->fingerprint !== null) {
                abort_unless(hash_equals($delivery->fingerprint, $fingerprint), 409);
                $reply = json_decode($delivery->reply, true, flags: JSON_THROW_ON_ERROR);
                $signal = $reply['market']['signal'];
                abort_if($signal['expires_at_ms'] <= $now || $signal['model_id'] !== $head['model_id'], 409);

                return response()->json($reply);
            }
            $signal = $this->evaluate($item, $head, $data, $delivery->expires_at_ms);
            // Backups still project from the last real close. Keep its ID and
            // timestamp for revocation checks, even after a previous HOLD.
            if (in_array($signal['action'], ['buy', 'sell'], true)) {
                $base = array_replace($head, ['action' => $signal['action'], 'confidence' => $signal['confidence']]);
                $projection = app(HypotheticalInference::class)->attach($item, $base);
                if (isset($projection['backup_context'])) {
                    $signal['backup_context'] = array_replace($projection['backup_context'], [
                        'observed' => $data['partial_candle'], 'elapsed_ms' => $at - $head['decision_at_ms'],
                    ]);
                }
            }
            $authorize();
            $current = $signals->for($access->active($request->user(), $subscription));
            abort_if(($current['id'] ?? null) !== $head['id'] || ! $current['is_current_model'] || ! $current['is_fresh'] || $signal['expires_at_ms'] <= now()->getTimestampMs(), 409);
            $reply = app(ClientMarketController::class)->payload($item, $signal, true);
            $reply['news_check_id'] = $delivery->id;
            $updated = DB::table('news_deliveries')->where(['id' => $delivery->id, 'revision' => $delivery->revision, 'cancelled' => false])
                ->whereNull('fingerprint')->where('expires_at_ms', '>', now()->getTimestampMs())->update(['fingerprint' => $fingerprint,
                    'reply' => json_encode($reply, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            abort_unless($updated, 409);

            return response()->json($reply);
        } finally {
            $lock->release();
        }
    }

    private function evaluate(MarketSubscription $item, array $head, array $data, int $expires): array
    {
        $period = $head['period'];
        $start = (int) $head['decision_at_ms'];
        $end = (new CandleTimeframe)->next($start, $period);
        $at = (int) $data['observed_at_ms'];
        abort_if($at <= $start || now()->getTimestampMs() >= $end, 409);
        $partial = HypotheticalInference::candidate(['observed' => $data['partial_candle'], 'candle' => $data['partial_candle'],
            'elapsed_ms' => $at - $start, 'projected_at_ms' => $at], $start, now()->getTimestampMs());
        $venue = $item->market->exchange->class;
        $symbol = $item->market->symbol;
        $input = ['family' => 'production', 'intelligence' => 'current', 'source_exchange' => $venue, 'model_exchange' => $venue, 'period' => $period,
            'decision_at_ms' => $start, 'model_id' => $head['model_id'], 'candles' => []];
        foreach (app(TickerRepository::class)->streamHistory($venue, $symbol, $period, max(0, $start - 500 * ($end - $start)), $start - 1) as $ms => $bar) {
            $input['candles'][] = [(int) $ms, (string) $bar['open'], (string) $bar['high'], (string) $bar['low'], (string) $bar['close'], (string) $bar['volume']];
        }
        abort_if(count($input['candles']) < 16, 409);
        $raw = app(ReplayIntelligence::class)->infer($input, $symbol, $partial, $at)['signal'];
        $reason = $raw['reason'] ?? 'unsupported';
        $action = SignalSemantics::clientAction($raw['action'] ?? 'hold', $reason);

        return ['id' => (string) Str::uuid(), 'period' => $period, 'model_id' => $head['model_id'], 'action' => $action, 'reason' => $reason,
            'action_meaning' => SignalSemantics::actionMeaning($action, $reason, $raw['scoring'] ?? null), 'evidence_status' => SignalSemantics::evidenceStatus($reason),
            'is_current_model' => true, 'is_fresh' => true, 'decision_at_ms' => $at, 'recorded_at_ms' => now()->getTimestampMs(),
            'expires_at_ms' => min($expires, $head['expires_at_ms'], $end),
            'confidence' => in_array($reason, ['supported', 'degraded_action_only'], true) ? (float) ($raw['confidence'] ?? 0) : null,
            'reference_price' => $partial[4], 'reference_price_source' => 'observed_partial', 'prediction_input_basis' => 'soft_close', 'scoring' => $raw['scoring'] ?? null];
    }
}
