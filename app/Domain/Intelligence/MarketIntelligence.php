<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\Operations\ActionLog;
use App\Domain\Research\DatasetSnapshotBuilder;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use App\Models\MarketFeature;
use App\Repositories\TickerRepository;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class MarketIntelligence
{
    public function __construct(
        private DatasetSnapshotBuilder $datasets,
        private DatasetStore $datasetStore,
        private IntelligenceTrainer $trainer,
        private ModelStore $models,
        private PatternCatalog $catalog,
        private PatternTrainer $patterns,
        private LeadLagIntelligence $leadLag,
        private ProductionAlgorithm $algorithm,
        private ProductionTargetSelector $targets,
        private HumanCandleKnn $candleKnn,
        private HumanGuidance $humanOutcome,
        private CoinGeckoInsight $coinGeckoInsight,
        private CoinGeckoOutcomeFusion $coinGeckoFusion,
        private TickerRepository $tickers,
        private SignalFreshness $freshness,
    ) {}

    public function build(string $exchange, string $symbol, string $period, ?string $dataset = null,
        string $schema = 'core', ?int $fromMs = null, ?int $toMs = null, ?int $asOfMs = null,
        ?string $generation = null, array $buildPerformance = [], ?string $featureLockOwner = null, ?string $contextFallback = null,
        ?Closure $beforePublish = null, ?Closure $afterSnapshot = null): array
    {
        if ($contextFallback !== null && ! in_array($contextFallback, ['none', 'technical'], true)) {
            throw new InvalidArgumentException('Deprecated context fallback must be none or technical.');
        }
        $selectedTargets = $this->targets->forMarket($this->targets->forTraining(), $this->models->currentReport($exchange, $symbol, $period));
        // Validate input profile before computing a generation or reading features.
        // Enhanced and Full use OHLCV-only KNN vectors; CoinGecko is an advisor.
        FeatureSchema::keys($schema);
        $requestedSchema = $schema;
        $schemaSelection = [
            'requested_schema' => $schema,
            'effective_schema' => $schema,
            ...$this->algorithm->schemaMetadata($schema),
            'schema_version' => FeatureSchema::VERSION,
            'fallback_policy' => 'none',
            'reason' => 'coingecko_independent_optional_insight',
        ];
        if ($generation !== null) {
            $generation = hash('sha256', $generation.'|'.FeatureSchema::VERSION.'|'.$this->algorithm->schemaFallbackVersion()
                .'|'.IntelligenceTrainer::VERSION.'|'.KnowledgeWindow::TRAINING_POLICY.'|rubix:'.\Rubix\ML\VERSION
                .'|implementation:'.TrainingImplementation::fingerprint($selectedTargets->configurationIdentity));
        }
        $buildPerformance['started_at'] ??= now()->toIso8601String();
        $buildPerformance['started_monotonic_ns'] = hrtime(true);
        $buildPerformance['stages'] ??= [];
        $deadline = microtime(true) + TrainingRuntime::jobTimeout();
        $lock = Cache::lock('trademinator:intelligence-build:'.ModelStore::marketKey($exchange, $symbol, $period), TrainingRuntime::lockSeconds());
        if (! $lock->get()) {
            throw new RuntimeException('A knowledge build is already running for this market and period.');
        }
        try {
            TrainingRuntime::registerLock($lock);
            if ($generation !== null && ($existing = $this->models->generation($generation)) !== null) {
                return $existing;
            }
            $datasetStarted = hrtime(true);
            if ($dataset !== null) {
                $manifest = $this->datasetStore->manifest($dataset);
                if ([$manifest['exchange'], $manifest['symbol'], $manifest['period']] !== [$exchange, $symbol, $period]) {
                    throw new InvalidArgumentException('Dataset market and period do not match the requested model.');
                }
                $schemaSelection = [
                    ...$schemaSelection,
                    'requested_schema' => $manifest['schema'],
                    'effective_schema' => $manifest['schema'],
                    ...$this->algorithm->schemaMetadata($manifest['schema']),
                    'reason' => 'frozen_dataset',
                ];
            } else {
                $query = MarketFeature::query()->where('exchange', $exchange)->where('symbol', $symbol)
                    ->where('period', $period)->where('version', FeatureEngine::VERSION)
                    ->where('available_at_ms', '<=', now()->getTimestampMs());
                $latest = (clone $query)->orderByDesc('microtimestamp')->first();
                if ($latest === null) {
                    throw new RuntimeException('No current M2 features; run trademinator:build-features first.');
                }
                $asOfMs = min($asOfMs ?? $latest->microtimestamp, now()->getTimestampMs());
                $toMs = min($toMs ?? $asOfMs, $asOfMs);
                $fromMs ??= KnowledgeWindow::trainingFromMs();
                // H is only a seed here. DatasetSnapshotBuilder replaces it with the
                // frequency-weighted Action-pivot horizon before labeling rows.
                $definition = new SemanticLabels(config('intelligence.horizon'), config('intelligence.lookback'));
                if (in_array($requestedSchema, ['technical', 'full'], true)
                    && config('intelligence.technical_fallback', true)) {
                    $inspection = $this->algorithm->inspectSchema(
                        $exchange, $symbol, $period, (int) $fromMs, $toMs, $asOfMs,
                        $definition->horizon, TrainingRuntime::algorithmDeadline($deadline)
                    );
                    $effective = $inspection['effective_schema'];
                    if ($effective === null) {
                        throw new IntelligenceNotReady($inspection);
                    }
                    $schema = match ($requestedSchema) {
                        'full' => $effective === 'core' ? 'enhanced' : 'full',
                        default => $effective,
                    };
                    $schemaSelection = [
                        ...$inspection, 'requested_schema' => $requestedSchema,
                        'effective_schema' => $schema,
                        ...$this->algorithm->schemaMetadata($effective),
                        'schema_version' => FeatureSchema::VERSION,
                    ];
                }
                $manifest = $this->datasets->build($exchange, $symbol, $period, $definition, $schema,
                    fromMs: (int) $fromMs, toMs: $toMs, asOfMs: $asOfMs,
                    featureLockOwner: $featureLockOwner, generation: $generation);
                $dataset = $manifest['dataset_id'];
            }

            $buildPerformance['stages']['dataset_ms'] = (int) ($buildPerformance['stages']['dataset_ms'] ?? 0)
                + (int) round((hrtime(true) - $datasetStarted) / 1_000_000);

            $afterSnapshot?->__invoke();

            return $this->trainer->train($dataset, $deadline, $generation, $buildPerformance, $schemaSelection,
                beforePublish: function () use ($lock, $beforePublish): void {
                    TrainingRuntime::heartbeat(true);
                    if (! $lock->isOwnedByCurrentProcess()) {
                        throw new RuntimeException('Knowledge build lock ownership was lost before publication.');
                    }
                    $beforePublish?->__invoke();
                }, selectedTargets: $selectedTargets);
        } finally {
            TrainingRuntime::unregisterLock($lock);
            $lock->release();
        }
    }

    public function predict(string $exchange, string $symbol, string $period, ?int $asOfMs = null): array
    {
        $result = $this->evaluate($exchange, $symbol, $period, $asOfMs);
        $result['action_meaning'] = SignalSemantics::actionMeaning($result['action'], $result['reason'], $result['scoring'] ?? null);
        app(ActionLog::class)->write('intelligence.predicted', [
            'exchange' => $exchange, 'symbol' => $symbol, 'period' => $period, 'model_id' => $result['model_id'] ?? null,
            'action' => $result['action'], 'reason' => $result['reason'], 'confidence' => $result['confidence'],
            'effective_neighbors' => $result['effective_neighbors'], 'outcome' => 'completed']);

        return $result;
    }

    private function evaluate(string $exchange, string $symbol, string $period, ?int $asOfMs): array
    {
        $currentObservation = $asOfMs === null;
        $asOfMs = min($asOfMs ?? now()->getTimestampMs(), now()->getTimestampMs());
        $context = ['exchange' => $exchange, 'symbol' => $symbol, 'period' => $period,
            'horizon_candles' => null,
            'model_id' => null, 'regime' => 'neutral', 'lead_lag' => [], 'patterns' => [], 'patterns_evaluated' => false];
        try {
            $model = $this->models->currentForPrediction($exchange, $symbol, $period);
            $forecastOnly = $model === null;
            if ($forecastOnly) {
                $id = DB::table('intelligence_outcome_heads')
                    ->where('market_key', ModelStore::marketKey($exchange, $symbol, $period))->value('model_id');
                if ($id !== null) {
                    $model = $this->models->forPrediction($id, 'outcome');
                }
            }
        } catch (ModelRebuildRequired $error) {
            return [...SignalAbstention::action('model_version_mismatch'), ...$context,
                'model_id' => $error->modelId, 'rebuild_required' => true];
        } catch (ModelUnavailable $error) {
            if (! in_array($error->reason, ['unsupported_model_algorithm', 'qualified_action_fit_invalid'], true)) {
                throw $error;
            }

            return [...SignalAbstention::action($error->reason), ...$context, 'model_id' => $error->modelId];
        }
        $context['horizon_candles'] = $model['label_definition']['horizon'] ?? null;
        $context['model_id'] = $forecastOnly ? null : ($model['model_id'] ?? null);
        if ($model === null) {
            // A rejected candidate explains a current abstention, never a historical decision.
            if ($currentObservation) {
                $key = ModelStore::marketKey($exchange, $symbol, $period);
                $reason = $this->models->rejectionReason($key);
                if ($reason !== null) {
                    return [...SignalAbstention::action($reason), ...$context];
                }
            }

            return [...SignalAbstention::action('no_model'), ...$context];
        }
        if ($asOfMs !== null && isset($model['created_at'])
            && ($publishedAt = strtotime((string) $model['created_at'])) !== false
            && $publishedAt * 1000 > $asOfMs) {
            // An inference job may catch up after a new model is published.
            // Never run that newer model as though it existed at an older candle close.
            return [...SignalAbstention::action('model_not_published_at_close'),
                ...$context, 'decision_at_ms' => $asOfMs];
        }
        if (($model['validation_version'] ?? null) !== IntelligenceTrainer::VERSION
            || $model['feature_version'] !== FeatureEngine::VERSION || $model['normalization'] !== NormalizedVector::VERSION
            || $model['patterns']['version'] !== PatternCatalog::VERSION) {
            return [...SignalAbstention::action('model_version_mismatch'), ...$context];
        }
        if (! FeatureSchema::modelCompatible($model)) {
            return [...SignalAbstention::action('model_schema_outdated'), ...$context];
        }
        $features = MarketFeature::query()->where('exchange', $exchange)->where('symbol', $symbol)->where('period', $period)
            ->where('version', FeatureEngine::VERSION)->where('available_at_ms', '<=', $asOfMs)
            ->orderByDesc('microtimestamp')->limit(2)->get()->reverse()->values();
        if ($features->isEmpty()) {
            return [...SignalAbstention::action('missing_features'), ...$context];
        }
        $current = $features->last();
        $timeframe = new CandleTimeframe;
        $context['decision_at_ms'] = $current->available_at_ms;
        $staleAt = $this->freshness->featureDeadline($current->available_at_ms, $period);
        if ($staleAt === null || $asOfMs >= $staleAt) {
            return [...SignalAbstention::action('stale_features'), ...$context];
        }
        if ($current->available_at_ms <= $model['available_at_ms']) {
            return [...SignalAbstention::action('no_post_training_candle'), ...$context];
        }
        $wantedTimestamps = $features->pluck('microtimestamp')->map(fn ($value): int => (int) $value)->all();
        $wanted = array_fill_keys($wantedTimestamps, true);
        $tickers = [];
        foreach ($this->tickers->streamHistory(
            $exchange, $symbol, $period, min($wantedTimestamps), max($wantedTimestamps)
        ) as $timestamp => $candle) {
            if (isset($wanted[$timestamp])) {
                $tickers[$timestamp] = $candle;
            }
        }

        $history = [];
        foreach ($features as $feature) {
            $payload = $feature->payload;
            $candle = $tickers[(int) $feature->microtimestamp] ?? null;
            if ($candle === null || ($payload['version'] ?? null) !== FeatureEngine::VERSION
                || ($payload['microtimestamp'] ?? null) !== $feature->microtimestamp
                || ($payload['available_at_ms'] ?? null) !== $timeframe->next($feature->microtimestamp, $period)
                || $feature->available_at_ms !== $payload['available_at_ms']
                || (float) ($candle['close'] ?? 0) !== (float) ($payload['close'] ?? -1)) {
                return [...SignalAbstention::action('source_feature_mismatch'), ...$context];
            }
            $candle['microtimestamp'] = $feature->microtimestamp;
            $history[] = ['features' => $payload['features'], 'candle' => $candle];
        }
        $currentCandle = $tickers[(int) $current->microtimestamp];
        $context['reference_price'] = (string) $currentCandle['close'];
        $context['reference_price_source'] = 'closed_candle_close';
        // This path consumes persisted completed-candle features, NOT a live
        // soft-closed ticker. Do not imply otherwise in the Client API.
        $context['prediction_input_basis'] = 'completed_candle';

        return $this->inferPayload($model, $current->payload, $history, $current->available_at_ms, $context, live: true, forecastOnly: $forecastOnly);
    }

    /** Reuse the production decision policy without publishing a signal or writing market features. */
    public function inferPayload(array $model, array $payload, array $history, int $inferenceAt, array $context, bool $live = false, bool $forecastOnly = false): array
    {
        if (! $forecastOnly && ! ModelStore::supportsProductionTarget($model, 'action')) {
            return [...SignalAbstention::action('unsupported_model_algorithm'), ...$context];
        }
        $prepared = $this->predictionVector($model, $payload, $history, $inferenceAt, $context);
        $settings = $model['settings'];
        if ($forecastOnly) {
            $action = SignalAbstention::action('no_model');
            $decision = [...$action, 'mode' => 'abstaining'];
            $actionMetadata = [];
        } else {
            $actionLearner = $this->targets->forTarget($model, 'action');
            $actionMinimum = max((float) $settings['min_confidence'], $actionLearner->minimumConfidence());
            $actionFusion = new TrainingSourceFusion($actionMinimum);
            $actionAlgorithmic = $actionLearner->predict($model, $prepared, $inferenceAt);
            $actionHuman = $this->candleKnn->predict(
                $model['action']['human'] ?? [], $payload, $inferenceAt,
                $this->models->humanKnowledge($model, 'action')
            );
            $action = $actionFusion->combine(
                $actionAlgorithmic, $actionHuman, ['buy', 'hodl', 'sell'], 'action',
                (int) ($model['action']['human']['samples'] ?? 0)
            );
            $decision = SignalDecisionMatrix::resolve($action);
            $actionMetadata = ProductionTargetPair::targetSignalMetadata($actionLearner, $model, $action);
        }

        // Only a live request follows the current forecast. A historical replay stays pinned.
        $forecast = $model;
        $forecastVector = $prepared;
        $outcomeLearner = null;
        $outcomeMinimum = (float) $settings['min_confidence'];
        $outcome = SignalAbstention::outcome('unsupported_outcome_algorithm');
        try {
            if ($live) {
                $key = ModelStore::marketKey($model['exchange'], $model['symbol'], $model['period']);
                $head = DB::table('intelligence_outcome_heads')->where('market_key', $key)->first();
                if (! $head) {
                    $outcome = SignalAbstention::outcome($model['outcome']['reason'] ?? 'no_outcome_model');
                }
                if ($head && $head->model_id !== $model['model_id']) {
                    $forecast = $this->models->forPrediction($head->model_id, 'outcome');
                    if (! ModelStore::intelligenceReadiness($forecast)['outcome']['ready']
                        || $forecast['normalization'] !== NormalizedVector::VERSION
                        || $forecast['patterns']['version'] !== PatternCatalog::VERSION
                        || ModelStore::marketKey($forecast['exchange'], $forecast['symbol'], $forecast['period']) !== $key
                        || $forecast['available_at_ms'] >= $inferenceAt
                        || strtotime($head->updated_at) * 1000 > $inferenceAt) {
                        throw new RuntimeException('Forecast is incompatible or unavailable at this close.');
                    }
                    $forecastContext = [];
                    $forecastVector = $this->predictionVector($forecast, $payload, $history, $inferenceAt, $forecastContext);
                    $outcomeMinimum = (float) $forecast['settings']['min_confidence'];
                }
            }
            if ((! $live || $head) && ModelStore::supportsProductionTarget($forecast, 'outcome')) {
                $outcomeLearner = $this->targets->forTarget($forecast, 'outcome');
                $outcomeMinimum = max($outcomeMinimum, $outcomeLearner->minimumConfidence());
                $outcomeFusion = new TrainingSourceFusion($outcomeMinimum);
                $outcomeAlgorithmic = $outcomeLearner->predict($forecast, $forecastVector, $inferenceAt);
                $outcomeHuman = $this->humanOutcome->predict(
                    $forecast['outcome']['human'] ?? [], $payload, $inferenceAt,
                    $this->models->humanKnowledge($forecast, 'outcome')
                );
                $outcome = $outcomeFusion->combine(
                    $outcomeAlgorithmic, $outcomeHuman, SemanticLabels::OUTCOMES, 'outcome',
                    (int) ($forecast['outcome']['human']['samples'] ?? 0)
                );
            }
        } catch (Throwable $error) {
            report($error);
            $outcome = [...SignalAbstention::outcome('optional_outcome_unavailable'), 'error_type' => $error::class];
        }
        $coreOutcome = $outcome;
        try {
            $insight = $this->coinGeckoInsight->predict(
                $forecast['coingecko_insight'] ?? [], $payload,
                $this->models->coinGeckoEstimator($forecast)
            );
        } catch (Throwable $error) {
            report($error);
            $insight = [...SignalAbstention::outcome('optional_artifact_unavailable'), 'error_type' => $error::class];
        }
        try {
            $fusion = $this->coinGeckoFusion->combine(
                $outcome, $insight, $forecast['coingecko_insight'] ?? [], $outcomeMinimum
            );
            $outcome = $fusion['outcome'];
        } catch (Throwable $error) {
            report($error);
            $fusion = ['fusion' => [
                'applied' => false, 'weight' => 0.0, 'scope' => 'outcome_information_only',
                'reason' => 'optional_fusion_unavailable', 'error_type' => $error::class,
            ]];
        }
        $outcomeMetadata = ['algorithm_diagnostics' => ['outcome' => [
            'version' => AlgorithmDiagnostics::VERSION, 'target' => 'outcome', 'source' => 'algorithmic',
            'reason' => $outcome['reason'], 'model_id' => $forecast['model_id'] ?? null,
        ]]];
        if ($outcomeLearner !== null) {
            try {
                $outcomeMetadata = ProductionTargetPair::targetSignalMetadata($outcomeLearner, $forecast, $outcome);
            } catch (Throwable $error) {
                report($error);
            }
        }
        $context['outcome_model_id'] = $live ? ($head->outcome_id ?? null) : ModelStore::outcomeId($forecast['model_id']);
        $context['horizon_candles'] = $forecast['label_definition']['horizon'] ?? null;
        $outcomeMetadata['algorithm_diagnostics']['outcome']['model_id'] = $context['outcome_model_id'];
        $outcomeMetadata['algorithm_diagnostics']['outcome']['package_id'] = $forecast['model_id'];
        $context['coingecko_insight'] = $insight;
        $context['intelligence_profile'] = $fusion['fusion']['applied'] ? 'enhanced'
            : ($model['action']['schema'] ?? $model['outcome']['schema'] ?? 'core');
        $context['regime'] = $outcome['reason'] === 'supported' ? $outcome['outcome'] : 'neutral';

        return [
            'action' => $decision['action'],
            'confidence' => $decision['confidence'],
            'reason' => $decision['reason'],
            'neighbors' => $decision['neighbors'],
            'effective_neighbors' => $decision['effective_neighbors'],
            'similarity' => $decision['similarity'],
            'votes' => $action['votes'],
            'scoring' => [
                'version' => SignalDecisionMatrix::VERSION,
                'decision_mode' => $decision['mode'],
                'outcome' => $outcome,
                'outcome_core' => $coreOutcome,
                'coingecko_insight' => $insight,
                'coingecko_fusion' => $fusion['fusion'],
                'action' => $action,
                'resolved_action' => $decision['action'] === 'hodl' ? 'hold' : $decision['action'],
            ],
            ...$context,
            ...array_replace_recursive($outcomeMetadata, $actionMetadata),
        ];
    }

    /** @return array{vector?: array, weights?: array, error?: string} */
    private function predictionVector(array $model, array $payload, array $history, int $decisionAt, array &$context): array
    {
        $vector = FeatureSchema::vector($payload, $model['keys']);
        if ($vector === null) {
            return ['error' => 'missing_selected_features'];
        }
        $vector = NormalizedVector::from($vector, $model['keys']);
        $context['patterns_evaluated'] = true;
        $context['patterns'] = $this->patterns->predict(
            $model['patterns'], $vector, $this->catalog->candidates($history, $model['period']), $decisionAt
        );
        $weights = [];
        if (($model['lead_lag_keys'] ?? []) !== []) {
            if (($model['lead_lag']['version'] ?? null) !== LeadLagTrainer::VERSION) {
                return ['error' => 'model_version_mismatch'];
            }
            $leadLag = $this->leadLag->current($model['lead_lag'], $decisionAt);
            $weights = [...array_fill(0, count($vector), 1.0), ...$leadLag['weights']];
            $vector = [...$vector, ...$leadLag['vector']];
            $context['lead_lag'] = $leadLag['signals'];
        }

        return compact('vector', 'weights');
    }
}
