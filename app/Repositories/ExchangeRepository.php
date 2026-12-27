<?php

namespace App\Repositories;

use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\ExchangeCredentials;
use App\Domain\MarketData\MarketCatalogException;
use App\Domain\MarketData\OhlcvNormalizer;
use App\Domain\News\IntakeCollect;
use App\Domain\Operations\ProviderBudget;
use App\Models\Exchange;
use App\Models\User;
use ccxt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use JasonGuru\LaravelMakeRepository\Repository\BaseRepository;

// use function Trademinator\Ticker\normalize;
use function Trademinator\Time\periods_to_seconds;

/**
 * Class ExchangeRepository.
 */
class ExchangeRepository extends BaseRepository
{
    protected ?Exchange $exchange;

    protected ?ccxt\Exchange $ccxtExchange;

    protected TickerRepository $tickerRepository;

    private ?string $clientConfiguration = null;

    private ?array $candleOptions = null;

    public function __construct(?Exchange $exchange = null)
    {
        parent::__construct();
        $this->tickerRepository = new TickerRepository;
        $this->exchange = $exchange;
        if (! is_null($exchange)) {
            $this->setExchange($exchange);
        } else {
            $this->ccxtExchange = null;
        }
    }

    public function describe(): array
    {
        return $this->ccxtExchange->describe();
    }

    public function fetch(string $symbol, string $period, int $from, int $to, int $limit = 100): array
    {
        if ($from > $to) {
            throw new \InvalidArgumentException('The fetch start time must be before or equal to the end time.');
        }
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('OHLCV request limit must be between 1 and 100 candles.');
        }

        if (! in_array($period, CandleTimeframe::SUPPORTED, true)) {
            throw new \InvalidArgumentException("Unsupported candle period: {$period}");
        }
        $periodMilliseconds = periods_to_seconds($period) * 1000;

        $answer = [];
        if (App::hasDebugModeEnabled()) {
            Log::debug("public function fetch(string $symbol, string $period, int $from, int $to):array");
        }

        $params = [];
        $startFetching = $from * 1000;
        $endFetching = $to * 1000;

        $records = $limit;
        $batchWindowMilliseconds = $periodMilliseconds * $records;

        if (App::hasDebugModeEnabled()) {
            Log::debug("startFetching $startFetching; records $records; params ".print_r($params, true));
        }

        $timeframe = new CandleTimeframe;
        while ($startFetching <= $endFetching) {
            if (in_array($this->exchange->class, ['coinbase', 'zebpay'], true)) {
                $params['until'] = $startFetching + $batchWindowMilliseconds;
            }
            if ($this->exchange->class === 'ndax') {
                $params = $this->ndaxCandleBounds($period, $startFetching, $startFetching + $batchWindowMilliseconds);
            }
            $ohlcv = $this->tickerRepository->fetch($symbol, $period, $startFetching, $records, $params);
            if (count($ohlcv) === 0) {
                // A quiet interval can be empty even when a later interval
                // contains trades. Advance by one bounded request window.
                $startFetching += $batchWindowMilliseconds;

                continue;
            }

            $lastTimestamp = max(array_map(fn (array $candle): int => (int) $candle['microtimestamp'], $ohlcv));

            foreach ($ohlcv as $candle) {
                $timestamp = (int) $candle['microtimestamp'];
                if ($timestamp >= $from * 1000 && $timestamp <= $endFetching) {
                    $answer[$timestamp] = $candle;
                }
            }

            if ($lastTimestamp < $startFetching) {
                $startFetching += $batchWindowMilliseconds;

                continue;
            }

            $nextStart = $timeframe->next($lastTimestamp, $period);
            if ($nextStart <= $startFetching) {
                break;
            }

            $startFetching = $nextStart;

            // Important: equality is still a valid request. The old >= check
            // skipped a candle that landed exactly on the requested end time.
            if ($startFetching > $endFetching) {
                if (App::hasDebugModeEnabled()) {
                    Log::debug("startFetching $startFetching > endFetching $endFetching");
                }
                break;
            }

        }

        ksort($answer, SORT_NUMERIC);
        $ohlcv = array_values($answer);
        unset($answer);
        $this->tickerRepository->saveTickers($this->exchange->class, $symbol, $period, $ohlcv);

        return $ohlcv;
    }

    /** One bounded CCXT page, without persistence; history checkpoints own the transaction. */
    public function fetchHistoryPage(string $symbol, string $period, int $fromMs, int $untilMs, int $limit): array
    {
        [$requestLimit, $params] = $this->candleRequest($period, $fromMs, $untilMs, $limit);

        $rows = $this->tickerRepository->fetch($symbol, $period, $fromMs, $requestLimit, $params);

        return array_values(array_filter($rows, static fn (array $candle): bool => (int) $candle['microtimestamp'] >= $fromMs && (int) $candle['microtimestamp'] < $untilMs));
    }

    /** @return array{int, array} */
    private function candleRequest(string $period, int $fromMs, int $untilMs, int $limit): array
    {
        if ($fromMs < 0 || $fromMs >= $untilMs || $limit < 1 || $limit > 100
            || ! in_array($period, CandleTimeframe::SUPPORTED, true)) {
            throw new \InvalidArgumentException('Invalid historical candle page.');
        }

        // The history worker gives us an exclusive upper bound. Keep the CCXT
        // request inside that window instead of blindly using the configured
        // page size. Some adapters, including NDAX, derive their API ToDate
        // from `since + limit * timeframe`.
        $timeframe = new CandleTimeframe;
        $requestLimit = 0;
        for ($cursor = $fromMs; $cursor < $untilMs && $requestLimit < $limit; $requestLimit++) {
            $next = $timeframe->next($cursor, $period);
            if ($next <= $cursor) {
                throw new \RuntimeException('Historical candle timeframe did not advance.');
            }
            $cursor = $next;
        }

        if ($requestLimit < 1) {
            throw new \InvalidArgumentException('Historical candle page contains no request interval.');
        }

        $params = match ($this->exchange->class) {
            'coinbase', 'zebpay' => ['until' => $untilMs],
            'bitso' => ['end' => $untilMs],
            'ndax' => $this->ndaxCandleBounds($period, $fromMs, $untilMs),
            default => [],
        };
        $this->ccxtExchange->options['paginate'] = false;
        if (is_array($this->ccxtExchange->options['fetchOHLCV'] ?? null)) {
            $this->ccxtExchange->options['fetchOHLCV']['paginate'] = false;
        }

        return [$requestLimit, $params];
    }

    /**
     * NDAX returns the candle ending after FromDate, rather than the one at FromDate.
     * Widen the native request by a full candle (one second was insufficient in live probes).
     * Leave CCXT's logical since/limit untouched so its parser removes the overlap.
     *
     * @return array{FromDate: string, ToDate: string}
     */
    private function ndaxCandleBounds(string $period, int $fromMs, int $untilMs): array
    {
        return [
            'FromDate' => ccxt\Exchange::ymdhms(max(0, (new CandleTimeframe)->previous($fromMs, $period))),
            'ToDate' => ccxt\Exchange::ymdhms($untilMs),
        ];
    }

    /** Read-only decimal evidence, with Bitso's additional trade counts and times when available. */
    public function fetchCandleEvidence(string $symbol, string $period, int $fromMs, int $untilMs, int $limit): array
    {
        [$requestLimit, $params] = $this->candleRequest($period, $fromMs, $untilMs, $limit);
        if (! isset($this->ccxtExchange->timeframes[$period])) {
            throw new \InvalidArgumentException('Invalid candle evidence request.');
        }
        $number = $this->ccxtExchange->number;
        try {
            if ($this->exchange->class !== 'bitso') {
                $this->ccxtExchange->number = 'strval';
                $rows = $this->ccxtExchange->fetch_ohlcv($symbol, $period, $fromMs, $requestLimit, $params);

                return $this->normalizeCandleEvidence($rows);
            }
            $market = $this->ccxtExchange->market($symbol);
            $response = $this->ccxtExchange->publicGetOhlc([
                'book' => $market['id'], 'time_bucket' => $this->ccxtExchange->timeframes[$period],
                'start' => $fromMs, 'end' => $untilMs,
            ]);
            if (($response['success'] ?? false) !== true || ! is_array($response['payload'] ?? null)) {
                throw new \UnexpectedValueException('Invalid Bitso candle evidence response.');
            }
            $rows = [];
            foreach ($response['payload'] as $raw) {
                $rows[] = [
                    'microtimestamp' => $raw['bucket_start_time'] ?? null,
                    'open' => $raw['first_rate'] ?? null, 'high' => $raw['max_rate'] ?? null,
                    'low' => $raw['min_rate'] ?? null, 'close' => $raw['last_rate'] ?? null, 'volume' => $raw['volume'] ?? null,
                    ...array_intersect_key($raw, array_flip(['trade_count', 'first_trade_time', 'last_trade_time'])),
                ];
            }

            return $this->normalizeCandleEvidence($rows);
        } catch (\Throwable $error) {
            throw ExchangeCredentials::safeFailure($error);
        } finally {
            $this->ccxtExchange->number = $number;
        }
    }

    private function normalizeCandleEvidence(array $rows): array
    {
        foreach ($rows as &$row) {
            if (! is_numeric($row['volume'] ?? $row[5] ?? null)) {
                throw new \UnexpectedValueException('Candle reconstruction evidence requires an explicit volume.');
            }
            // CCXT quotes JSON numbers to preserve prices. Only these discrete
            // metadata fields may become integers; missing and null stay distinct.
            foreach (['trade_count', 'first_trade_time', 'last_trade_time'] as $field) {
                if (! isset($row[$field])) {
                    continue;
                }
                $value = $row[$field];
                if (is_string($value) && ctype_digit($value)) {
                    $value = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 0]]);
                }
                if (! is_int($value) || $value < 0) {
                    throw new \UnexpectedValueException('Candle trade metadata requires nonnegative, in-range integers.');
                }
                $row[$field] = $value;
            }
        }
        unset($row);

        return (new OhlcvNormalizer)->normalize($rows);
    }

    /** Confirm that an adapter returned at least one candle inside an exact historical window. */
    public function hasHistoricalData(string $symbol, string $period, int $fromMs, int $untilMs, int $limit): bool
    {
        foreach ($this->fetchHistoryPage($symbol, $period, $fromMs, $untilMs, $limit) as $candle) {
            $timestamp = (int) ($candle['microtimestamp'] ?? -1);
            if ($timestamp >= $fromMs && $timestamp < $untilMs) {
                return true;
            }
        }

        return false;
    }

    public function findById(string $exchange_id): ?Collection
    {
        $exchange_q = Exchange::where('exchange_id', $exchange_id);

        return $exchange = $exchange_q->get();
    }

    public function findByName(string $name): ?Collection
    {
        $exchange_q = Exchange::where('name', $name);

        return $exchange = $exchange_q->get();
    }

    public function findByClass(string $class): ?Collection
    {
        $exchange_q = Exchange::where('class', $class);

        return $exchange = $exchange_q->get();
    }

    public function hasExchange(string $className): bool
    {
        return in_array($className, ccxt\Exchange::$exchanges);
    }

    public function hasMarket(string $market): bool
    {
        return in_array($market, array_keys($this->markets()));
    }

    public function hasPeriods(string $period): bool
    {
        return in_array($period, array_keys($this->periods()));
    }

    public function markets(): array
    {
        try {
            $markets = $this->ccxtExchange->load_markets();
            IntakeCollect::rememberWebsites($this->ccxtExchange->id, $this->ccxtExchange->currencies ?? []);

            return $markets;
        } catch (\Throwable $error) {
            throw ExchangeCredentials::safeFailure($error);
        }
    }

    /** Keep only the requested instrument in CCXT's market/currency indexes. */
    public function prepareCandleMarket(string $symbol): void
    {
        $client = $this->ccxtExchange;
        if (! isset($client->markets[$symbol]) && $this->candleOptions !== null) {
            $client->options = $this->candleOptions;
        }
        $client->options['paginate'] = false;
        if (is_array($client->options['fetchOHLCV'] ?? null)) {
            $client->options['fetchOHLCV']['paginate'] = false;
        }
        if (isset($client->markets[$symbol])) {
            return;
        }
        try {
            $rows = ! str_contains($symbol, ':') && ($client->has['spot'] ?? false)
                ? $this->spotMarketRows($this->spotParameters()) : $client->fetch_markets();
            foreach ($rows as $market) {
                if (($market['symbol'] ?? null) === $symbol) {
                    $client->set_markets([$market]);

                    return;
                }
            }
        } catch (\Throwable $error) {
            throw ExchangeCredentials::safeFailure($error);
        } finally {
            $client->last_http_response = null;
            $client->last_json_response = null;
        }
        throw new \InvalidArgumentException('The exchange does not support this symbol.');
    }

    /** Return the exact normalized CCXT market already prepared for candle access. */
    public function candleMarketMetadata(string $symbol): array
    {
        $this->prepareCandleMarket($symbol);
        $market = $this->ccxtExchange->market($symbol);
        if (! is_array($market)) {
            throw new \UnexpectedValueException('The exchange returned invalid market metadata.');
        }

        return $market;
    }

    /** Read-only spot metadata, without load_markets' currency and market indexes. */
    public function spotMarkets(): array
    {
        $client = $this->ccxtExchange;
        $description = $client->describe();
        if (($description['has']['spot'] ?? false) !== true) {
            throw new MarketCatalogException('spot_unsupported',
                'This exchange adapter does not offer spot pairs. This page currently supports spot markets only.', 422);
        }
        if (! ($description['has']['fetchOHLCV'] ?? false)) {
            throw new MarketCatalogException('candles_unsupported',
                'This exchange adapter does not offer the candle data required by this page.', 422);
        }
        $result = [];
        // Bitso supplies missing base increments here. NDAX publishes the CAD
        // product tick separately from the SOL/CAD instrument's price tick.
        // Keep the compact pair listing usable if that optional request fails.
        $currencies = [];
        if ($client instanceof ccxt\bitso || $client instanceof ccxt\ndax) {
            try {
                $currencies = $client->fetch_currencies();
                IntakeCollect::rememberWebsites($client->id, $currencies);
            } catch (\Throwable) {
                $currencies = [];
            }
        }
        $fees = $description['fees']['trading'] ?? [];
        foreach ($this->spotMarketRows($this->spotParameters()) as $market) {
            $symbol = $market['symbol'] ?? null;
            if (is_string($symbol) && ($market['spot'] ?? ($market['type'] ?? null) === 'spot') === true) {
                $precision = $market['precision'] ?? [];
                if ($client instanceof ccxt\bitso && isset($currencies[$market['base'] ?? '']['precision'])) {
                    $precision['amount'] ??= $currencies[$market['base']]['precision'];
                }
                if ($client instanceof ccxt\ndax && ($description['precisionMode'] ?? null) === ccxt\TICK_SIZE) {
                    $precision['quote'] = $currencies[$market['quote'] ?? '']['precision'] ?? null;
                }
                $result[$symbol] = ['spot' => true, 'precision' => $precision,
                    'active' => $market['active'] ?? null, 'limits' => $market['limits'] ?? [],
                    'maker' => $market['maker'] ?? $fees['maker'] ?? null,
                    'feeSide' => $market['feeSide'] ?? $fees['feeSide'] ?? null,
                    'percentage' => $market['percentage'] ?? $fees['percentage'] ?? null,
                    'taker' => $market['taker'] ?? null];
            }
        }

        return $result;
    }

    private function spotParameters(): array
    {
        $client = $this->ccxtExchange;
        $client->options['defaultType'] = 'spot';
        $client->options['fetchCurrencies'] = false;
        $client->options['loadAllOptions'] = false;
        $types = $client->options['fetchMarkets']['types'] ?? null;
        if (is_array($types)) {
            foreach (['spot', 'SPOT'] as $spot) {
                if (in_array($spot, $types, true)) {
                    $client->options['fetchMarkets']['types'] = [$spot];
                    break;
                }
            }
        }
        $params = [];
        if ($client instanceof ccxt\binance) {
            $client->options['fetchMarkets'] = ['types' => ['spot']];
            $client->options['fetchMargins'] = false;
            // Large permission sets are irrelevant to a read-only pair catalogue.
            $params['showPermissionSets'] = false;
        }

        return $params;
    }

    private function spotMarketRows(array $params): iterable
    {
        $client = $this->ccxtExchange;
        try {
            if ($client instanceof ccxt\binance) {
                // CCXT fetch_markets retains thousands of full normalized market
                // objects alongside the decoded response. Normalize one at a time
                // with CCXT's own parser, retaining only the compact result above.
                $response = $client->publicGetExchangeInfo($params);
                if (! isset($response['symbols']) || ! is_array($response['symbols'])) {
                    throw new \UnexpectedValueException('Missing spot symbols in exchange response.');
                }
                $client->options['crossMarginPairsData'] = [];
                $client->options['isolatedMarginPairsData'] = [];
                $client->last_http_response = null;
                $client->last_json_response = null;
                foreach ($response['symbols'] as $market) {
                    yield $client->parse_market($market);
                }
            } else {
                yield from $client->fetch_markets($params);
            }
        } catch (\Throwable $error) {
            throw ExchangeCredentials::safeFailure($error);
        } finally {
            $client->last_http_response = null;
            $client->last_json_response = null;
        }
    }

    /**
     * @return string
     *                Return the model
     */
    public function model(): string
    {
        return Exchange::class;
    }

    /** Native intervals outside the main ticker enum stay in the sparse News store. */
    public function fetchNewsPage(string $symbol, string $period, int $from, int $limit): array
    {
        if (! isset($this->periods()[$period]) || $limit < 1 || $limit > 22 || $from < 0) {
            throw new \InvalidArgumentException('Invalid News page.');
        }

        return $this->tickerRepository->fetch($symbol, $period, $from, $limit, ['paginate' => false]);
    }

    public function periods(): array
    {
        return $this->ccxtExchange->timeframes ?? [];
    }

    protected function newClient(string $class, #[\SensitiveParameter] array $settings): ccxt\Exchange
    {
        try {
            return app(ProviderBudget::class)->attach(new $class($settings));
        } catch (\Throwable $error) {
            throw ExchangeCredentials::safeFailure($error);
        }
    }

    public function setExchange(Exchange $exchange, #[\SensitiveParameter] array $extraSettings = [], ?User $user = null, ?string $symbol = null): void
    {
        $this->exchange = $exchange;
        $ccxtExchangeName = '\\ccxt\\'.$exchange->class;
        // DB saves the confing in JSON format, but CCXT expects it in an associative array
        $settings = app(ExchangeCredentials::class)->settings($exchange, $user ?? ($symbol === null ? auth()->user() : null), $symbol);
        if (count($extraSettings)) {
            $settings = array_merge($settings, $extraSettings);
        }
        if (array_filter(array_intersect_key($settings, ExchangeCredentials::FIELDS))) {
            $settings['verbose'] = false;
            $settings['options']['fetchCurrencies'] = false;
            $settings['has']['fetchCurrencies'] = false;
            $settings['options']['fetchMargins'] = false;
        }
        if ($exchange->class === 'coinbase' && ! empty($settings['apiKey']) && ! empty($settings['secret'])) {
            $settings['options']['usePrivate'] = true;
            $settings['options']['fetchOHLCV']['usePrivate'] = true;
        }
        $settings['enableRateLimit'] = true;
        $settings['enableLastHttpResponse'] = false;
        $settings['enableLastJsonResponse'] = false;
        $configuration = hash('sha256', $exchange->class.json_encode($settings, JSON_THROW_ON_ERROR));
        if ($this->clientConfiguration === $configuration) {
            return;
        }
        $this->tickerRepository->setExchange(null);
        $this->ccxtExchange = null;
        gc_collect_cycles();
        $this->ccxtExchange = $this->newClient($ccxtExchangeName, $settings);
        $this->clientConfiguration = $configuration;
        $this->candleOptions = $this->ccxtExchange->options;
        $this->tickerRepository->setExchange($this->ccxtExchange);
    }
}
