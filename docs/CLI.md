# Trademinator CLI reference

Canonical operator reference for all registered **`trademinator:*` commands**, the local `inspire` command, and the committed metadata utility. Common Laravel operating commands are listed separately; package-provided commands vary with installed dependencies, so `php artisan list` remains the complete runtime inventory.

Command signatures, descriptions and behavior are checked against the current repository source. Update this file whenever a command or its parameters change. `tests/Feature/TrademinatorCliDocumentationTest.php` checks the registered project-command inventory, exact normalized signatures and descriptions.

## Getting started

Run from the directory containing `artisan`, with the application's PHP, environment, database/cache access and Composer dependencies. Examples use illustrative markets; use an exchange, pair and selected period actually configured on your server. `DATASET_UUID`, `MODEL_UUID`, email addresses and private paths are placeholders, not working credentials or IDs.

Composer requires `ext-pcntl`. Enable it in the PHP CLI configuration used by Composer and queue workers so hard job timeouts can be enforced.

```bash
php artisan list
php artisan list trademinator
php artisan help trademinator:sync-ohlcv
php artisan trademinator:knn-build --help
```

A dispatcher queues work; it does not wait for that work to finish. A successful process exit can mean “nothing due”, “disabled” or “model abstaining”, not necessarily new data or a validated model. Check the command's output and saved status.

### Signature notation and shared parameters

Signatures below are Laravel declarations, not text to paste literally into the shell. `{name}` is required, `{name?}` is optional, `{--flag}` is boolean, `{--name=value}` declares a default, and `{--name=*}` is repeatable. A description following ` : ` is help text. Supply an option value as `--name=value`; do not include the braces.

| Parameter | Meaning |
| --- | --- |
| `exchange` | Configured CCXT ID, such as `bitso`; not the exchange UUID. |
| `symbol` / pair | Exact exchange symbol, such as `'ATOM/USD'`; preserve case. |
| `period` | Supported timeframe; `1m` is one minute and `1M` is one month. |
| Tick size | Actual positive exchange minimum price increment, not the candle period or a desired rounding precision. |
| Basis points | 1 bps = 0.01%; 100 bps = 1%. Research examples do not prescribe production exchange fees. |

### Dates and timestamps

| Command family | Accepted form |
| --- | --- |
| `fetch-ohlcv`, `sync-ohlcv`, `select-candle-period`, `create-indicators` | Legacy date parsing. Quote relative values such as `'7 days ago'`; for reproducible runs use explicit timezone-qualified dates such as `'2024-02-28T20:45:00Z'`. |
| `build-dataset`, `knn-build`, `derive-timeframe` | UTC `YYYY-MM-DD`, `YYYY-MM-DDTHH:MM:SSZ`, or nonnegative Unix milliseconds. Relative/local-date strings are rejected. |
| `archive-restore --from/--to` | Numeric Unix milliseconds only; both bounds are inclusive. |
| `archive-tickers month` | UTC calendar month, `YYYY-MM`. |

Database candle timestamps are milliseconds. Do not assume that every command accepts raw seconds/milliseconds merely because the database stores them.

### Common Artisan options

These are framework options, not repeated in every command signature. Runtime `--help` is authoritative for the installed version.

| Option | Meaning |
| --- | --- |
| `-h`, `--help` | Show help without running the command's operation. |
| `-n`, `--no-interaction` | Disable prompts; does not bypass required arguments or authorize deletion. |
| `-v`, `-vv`, `-vvv` | Increase console verbosity; not a substitute for a command-specific `--debug`. |
| `-q`, `--quiet` | Suppress ordinary console output. |
| `--ansi`, `--no-ansi` | Force/disable ANSI formatting. |
| `--env=NAME` | Select Laravel's environment handling; not a database-isolation guarantee. |

Keep credentials out of command-line arguments, shell history and shared diagnostic output. Test commands against an isolated test database, never by resetting production data.

## Command index

Each link contains the exact signature, parameter meanings, execution/side-effect notes and examples.

| Area | Command |
| --- | --- |
| Exchanges and subscriptions | [`trademinator:exchange`](#trademinatorexchange) |
| Exchanges and subscriptions | [`trademinator:refresh-exchanges`](#trademinatorrefresh-exchanges) |
| Exchanges and subscriptions | [`trademinator:market-subscription`](#trademinatormarket-subscription) |
| Exchanges and subscriptions | [`trademinator:purge-market`](#trademinatorpurge-market) |
| Candles and history | [`trademinator:dispatch-market-feeds`](#trademinatordispatch-market-feeds) |
| Candles and history | [`trademinator:fetch-ohlcv`](#trademinatorfetch-ohlcv) |
| Candles and history | [`trademinator:sync-ohlcv`](#trademinatorsync-ohlcv) |
| Candles and history | [`trademinator:backfill-ohlcv`](#trademinatorbackfill-ohlcv) |
| Candles and history | [`trademinator:kraken-history`](#trademinatorkraken-history) |
| Candles and history | [`trademinator:candle-gaps`](#trademinatorcandle-gaps) |
| Candles and history | [`trademinator:select-candle-period`](#trademinatorselect-candle-period) |
| Candles and history | [`trademinator:evaluate-candle-period`](#trademinatorevaluate-candle-period) |
| Performance | [`trademinator:performance-benchmark`](#trademinatorperformance-benchmark) |
| Features and external context | [`trademinator:build-features`](#trademinatorbuild-features) |
| Features and external context | [`trademinator:create-indicators`](#trademinatorcreate-indicators) |
| Features and external context | [`trademinator:dispatch-market-features`](#trademinatordispatch-market-features) |
| Features and external context | [`trademinator:derive-timeframe`](#trademinatorderive-timeframe) |
| Features and external context | [`trademinator:collect-market-context`](#trademinatorcollect-market-context) |
| Features and external context | [`trademinator:fetch-market-context`](#trademinatorfetch-market-context) |
| Features and external context | [`trademinator:collect-market-events`](#trademinatorcollect-market-events) |
| Features and external context | [`trademinator:refresh-market-discovery`](#trademinatorrefresh-market-discovery) |
| Research datasets and backtests | [`trademinator:build-dataset`](#trademinatorbuild-dataset) |
| Research datasets and backtests | [`trademinator:dataset-info`](#trademinatordataset-info) |
| Research datasets and backtests | [`trademinator:recover-research-datasets`](#trademinatorrecover-research-datasets) |
| Research datasets and backtests | [`trademinator:backtest`](#trademinatorbacktest) |
| Models and signals | [`trademinator:knn-build`](#trademinatorknn-build) |
| Models and signals | [`trademinator:compact-model`](#trademinatorcompact-model) |
| Models and signals | [`trademinator:dispatch-market-intelligence`](#trademinatordispatch-market-intelligence) |
| Models and signals | [`trademinator:auto-label`](#trademinatorauto-label) |
| Models and signals | [`trademinator:dispatch-lead-lag`](#trademinatordispatch-lead-lag) |
| Models and signals | [`trademinator:signal`](#trademinatorsignal) |
| Models and signals | [`trademinator:dispatch-market-signals`](#trademinatordispatch-market-signals) |
| Models and signals | [`trademinator:recover-signal-queue`](#trademinatorrecover-signal-queue) |
| Models and signals | [`trademinator:recover-label-queue`](#trademinatorrecover-label-queue) |
| Models and signals | [`trademinator:model-info`](#trademinatormodel-info) |
| Models and signals | [`trademinator:analyze-validation-gates`](#trademinatoranalyze-validation-gates) |
| Human training | [`trademinator:human-candle-audit`](#trademinatorhuman-candle-audit) |
| Human training | [`trademinator:human-training-export`](#trademinatorhuman-training-export) |
| Archives and portable data | [`trademinator:archive-tickers`](#trademinatorarchive-tickers) |
| Archives and portable data | [`trademinator:archive-eligible-tickers`](#trademinatorarchive-eligible-tickers) |
| Archives and portable data | [`trademinator:archive-verify`](#trademinatorarchive-verify) |
| Archives and portable data | [`trademinator:archive-restore`](#trademinatorarchive-restore) |
| Archives and portable data | [`trademinator:archive-rebuild-catalog`](#trademinatorarchive-rebuild-catalog) |
| Archives and portable data | [`trademinator:portable-export`](#trademinatorportable-export) |
| Archives and portable data | [`trademinator:portable-import`](#trademinatorportable-import) |
| Archives and portable data | [`trademinator:prune-portable-archives`](#trademinatorprune-portable-archives) |
| Administration | [`trademinator:commercial-doctor`](#trademinatorcommercial-doctor) |
| Administration | [`trademinator:commercial-status`](#trademinatorcommercial-status) |
| Administration | [`trademinator:commercial-reconcile`](#trademinatorcommercial-reconcile) |
| Administration | [`trademinator:commercial-renew-hours`](#trademinatorcommercial-renew-hours) |
| Administration | [`trademinator:commercial-payments`](#trademinatorcommercial-payments) |
| Administration | [`trademinator:commercial-finance`](#trademinatorcommercial-finance) |
| Administration | [`trademinator:commercial-cutover`](#trademinatorcommercial-cutover) |
| Administration | [`trademinator:commercial-availability`](#trademinatorcommercial-availability) |
| Administration | [`trademinator:commercial-purge`](#trademinatorcommercial-purge) |
| Administration | [`trademinator:commercial-monthly`](#trademinatorcommercial-monthly) |
| Administration | [`trademinator:queue-work`](#trademinatorqueue-work) |
| Administration | [`trademinator:queue-child`](#trademinatorqueue-child) (internal) |
| Administration | [`trademinator:mailgun-check`](#trademinatormailgun-check) |
| Administration | [`trademinator:prune-access-statistics`](#trademinatorprune-access-statistics) |

## trademinator:exchange

Signature: `trademinator:exchange {action : add, edit, delete, or list} {class? : The CCXT exchange ID, such as kraken} {--name= : Exchange display name for add or edit} {--config= : CCXT settings as a JSON object} {--config-file= : Path to a file containing a CCXT JSON object} {--timezone= : Explicit IANA timezone for intelligence session context} {--search= : Filter the list by CCXT ID or name} {--force : Skip the deletion confirmation}`

Description: Add, edit, list, or delete configured CCXT exchanges

Manage exchange configuration immediately. Listing is read-only. Add requires an adapter installed in CCXT; edit requires at least one setting. Configuration JSON replaces the stored settings object, rather than merging individual keys. Use a protected configuration file for credentials, not shell-history arguments.

**Deletion warning:** active subscriptions block deletion, even with `--force`. Deleting an exchange removes its configuration, markets, inactive subscriptions and feeds; historical candles remain.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `action` | Required | One of `add`, `edit`, `delete`, `list`. |
| `class` | Required except for list | CCXT ID. Omit for `list`; use `--search` instead. |
| `--name` | CCXT ID on add; unchanged on edit | Display name, 1–64 characters. |
| `--config` | `{}` on add; unchanged on edit | CCXT settings as a JSON object; mutually exclusive with `--config-file`. |
| `--config-file` | Unset | Readable JSON-object file, at most 64 KiB; mutually exclusive with `--config`. |
| `--timezone` | Unset | Valid IANA timezone for `add`/`edit`, such as `America/Toronto`; an explicit override is retained across refreshes. |
| `--search` | No filter | Match CCXT ID or display name when listing. |
| `--force` | Off | Skip only the deletion confirmation; does not bypass active-subscription protection. |

```bash
php artisan trademinator:exchange list --search=kraken
php artisan trademinator:exchange add kraken --name=Kraken
php artisan trademinator:exchange edit kraken --config-file=/secure/kraken.json
# Destructive: prompts before deleting an unsubscribed exchange.
php artisan trademinator:exchange delete kraken
```

Implementation: [`ManageExchanges.php`](../app/Console/Commands/ManageExchanges.php).

## trademinator:refresh-exchanges

Signature: `trademinator:refresh-exchanges {--check : Inspect without changing metadata or exchange rows} {--json : Print the complete inspection report as JSON}`

Description: Refresh CCXT access classifications and add missing exchange entries without deleting data

Inspect installed CCXT adapters offline. Normal mode updates the local runtime metadata, adds missing exchange rows and seeds timezone metadata while preserving existing configuration and user data. It neither upgrades CCXT nor automatically approves adapters that require review. Runs immediately, with local/shared locking; it does not queue work.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--check` | Off | Inspect/report only; do not replace metadata or modify exchange rows. A local lock is still acquired. |
| `--json` | Off | Print the complete inspection report instead of the summary tables. |

```bash
php artisan trademinator:refresh-exchanges --check --json
php artisan trademinator:refresh-exchanges
```

Implementation: [`RefreshExchanges.php`](../app/Console/Commands/RefreshExchanges.php).

## trademinator:market-subscription

Signature: `trademinator:market-subscription {action : subscribe, unsubscribe, or list} {user : User email or UUID} {exchange? : CCXT exchange ID} {symbol? : Market symbol, e.g. BTC/USD} {--tick-size= : Minimum price increment from the exchange market metadata}`

Description: Manage user subscriptions that drive shared market collection

List or change the named user's collection subscriptions. The user and exchange must exist. Subscribe/reactivate requires the actual market tick size and usable exchange access/credentials. Unsubscribe marks the subscription inactive; it does not erase candles or stop a shared feed still needed by other subscribers. This is not billing administration.

The tick size below is illustrative: replace it with the exchange's current metadata value.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `action` | Required | `subscribe`, `unsubscribe`, or `list`. |
| `user` | Required | Existing user email address or user UUID. |
| `exchange` | Required for subscribe/unsubscribe | Configured CCXT exchange ID. Omit for `list`. |
| `symbol` | Required for subscribe/unsubscribe | Exact exchange pair. Omit for `list`. |
| `--tick-size` | Required for subscribe | Positive minimum price increment, including when reactivating an existing market subscription. |

```bash
php artisan trademinator:market-subscription list user@example.com
php artisan trademinator:market-subscription subscribe user@example.com kraken 'BTC/USD' --tick-size=0.01
php artisan trademinator:market-subscription unsubscribe user@example.com kraken 'BTC/USD'
```

Implementation: [`ManageMarketSubscriptions.php`](../app/Console/Commands/ManageMarketSubscriptions.php).

## trademinator:purge-market

Signature: `trademinator:purge-market {exchange : Configured CCXT exchange ID} {symbol : Exact market symbol, e.g. BTC/USD} {--apply : Permanently erase the market and every canonical server artifact} {--workers-stopped : Confirm that workers with lost contact were stopped on every host}`

Description: Audit or permanently erase one exchange market and all canonical server data

Permanently erase one exact exchange/symbol pair across every stored candle period. The default invocation is a read-only audit. It reports subscriptions, feeds, OHLCV, features, labels, human-training rows, knowledge requests/checkpoints, signals and dependent Client records, intelligence models and sidecars, research datasets, tournaments, shadow models, cold ticker archives, failed jobs, and queued/delayed/reserved work associated with the market.

Deploy the patch and run its migration on every Server/worker host before using the command; the metadata-only checkpoint scope upgrade preserves existing checkpoint identities.

`--apply` is intentionally strict. Stop `schedule:run` and the affected managed workers on every host before applying the purge. The command acquires the shared queue-maintenance guard, verifies worker state, removes matching work from the default, features, history, intelligence, signals, and tournament queues, releases the jobs' owned locks/leases through normal cancellation cleanup, refuses jobs owned by coordinated Laravel batches until their batch is cancelled, writes a private audit under `storage/app/private/market-purges`, deletes database records in dependency-safe order, removes private artifacts, invalidates caches, and verifies that nothing canonical remains. `--workers-stopped` may acknowledge only lost-contact registry records after the operator has verified the processes are stopped; it never bypasses a live slot lease.

This is pair-wide, not period-only. Purging `kraken 'BTC/USD'` removes `1m`, `5m`, `1h`, and every other period stored for that exact exchange market. A later subscription starts from a new market row with no retained Server history or intelligence. The configured exchange itself is preserved.

Portable export packages, external backups, the command's private audit, and existing operational logs are immutable records and are not rewritten. Remove exported/off-server copies separately when the operational requirement also covers them. Shared CoinGecko context snapshots are provider observations reused by any market with the same coin/quote, so the purge removes the target mapping and target features but preserves those shared rows.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Exact configured CCXT ID. |
| `symbol` | Required | Exact pair on that exchange; preserve case and quote the slash-containing value. |
| `--apply` | Off | Without it, print the bounded deletion plan only. With it, irreversibly remove canonical Server state. |
| `--workers-stopped` | Off | Use only after verifying every host when stale/lost-contact worker records prevent the safety check. |

```bash
# Read-only inventory first.
php artisan trademinator:purge-market kraken 'BTC/USD'

# Stop the scheduler and affected workers on every host, review the dry run, then apply.
php artisan trademinator:purge-market kraken 'BTC/USD' --apply
```

Implementation: [`PurgeMarket.php`](../app/Console/Commands/PurgeMarket.php).

## trademinator:dispatch-market-feeds

Signature: `trademinator:dispatch-market-feeds {--limit=100}`

Description: Queue due market feeds with at least one active subscription

Queue due shared collection work; it does not wait for candles to arrive. Requires a persistent queue and active subscriptions. It selects due feeds, not every configured exchange. Run the appropriate queue worker after dispatching.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--limit` | 100 | Maximum due feeds to dispatch in this invocation; integer 1–1000. |

```bash
php artisan trademinator:dispatch-market-feeds
php artisan trademinator:dispatch-market-feeds --limit=25
```

Implementation: [`DispatchMarketFeeds.php`](../app/Console/Commands/DispatchMarketFeeds.php).

## trademinator:fetch-ohlcv

Signature: `trademinator:fetch-ohlcv {exchange} {symbol} {period} {from?} {to?} {--debug}`

Description: Fetch OHLCV information from a specific Exchange-Symbol-Period from a specific time frame

Fetch, **persist**, and print candles immediately through the exchange repository. This is not a read-only preview. Prefer `sync-ohlcv` for bounded pagination, incremental updates or gap repairs. The exchange must be configured and support the requested symbol/timeframe.

The legacy mixed-case name `trademinator:FetchOHLCV` is not registered.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `from` | `yesterday` | Optional positional fetch start; legacy date parsing. |
| `to` | `now` | Optional positional fetch end; legacy date parsing. |
| `--debug` | Off | Request verbose CCXT diagnostics; authenticated request details are suppressed when credentials are in use. |
| `--isolated[=EXIT_CODE]` | Off | Laravel-added option: acquire a command-wide cache lock. On contention, exit 0 by default or the supplied code; this is not a per-market lock. |

```bash
php artisan trademinator:fetch-ohlcv bitso 'ATOM/USD' 15m 'yesterday' now
php artisan trademinator:fetch-ohlcv bitso 'ATOM/USD' 15m 'yesterday' now --isolated=1
```

Implementation: [`FetchOHLCV.php`](../app/Console/Commands/FetchOHLCV.php).

## trademinator:sync-ohlcv

Signature: `trademinator:sync-ohlcv {exchange} {symbol} {period} {--from=7 days ago} {--to=now} {--incremental} {--repair-gaps} {--queue} {--page-size=90}`

Description: Fetch and upsert exchange candles, optionally inspect and repair missing ranges

Fetch and save candles in bounded overlapping pages. Runs immediately unless `--queue` is supplied; queued pages chain the next page after success. Direct output includes `pages`, `fetched`, `repaired`, `reconstructed` and `missing_ranges`. Fetched totals may include already stored candles; database uniqueness prevents duplicate rows.

Repair can reconstruct isolated missing candles using smaller-timeframe/parent evidence, or the explicit inferred next-open policy after successful empty lower-timeframe requests. Provenance and evidence-availability times are retained; failed requests are not evidence for filling a gap. Repairs may trigger the existing downstream rebuild pipeline. Recheck the whole feed with `candle-gaps`. This command has no `--dry-run` option.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `--from` | `7 days ago` | Requested fetch start, using legacy date parsing. Initial start must precede end. |
| `--to` | `now` | Requested fetch end. Downstream features use only completed candles. |
| `--incremental` | Off | Move start forward to the later of `--from` and the latest stored candle, refreshing that candle too. |
| `--repair-gaps` | Off | Retry missing intervals and apply the supported isolated-gap reconstruction policy. |
| `--queue` | Off | Queue sequential page jobs; rejects `sync`/`null` queue connections. |
| `--page-size` | 90 | Candles per request/page; integer 10–100. |

```bash
php artisan trademinator:sync-ohlcv bitso 'ATOM/USD' 15m --from='7 days ago' --incremental
php artisan trademinator:sync-ohlcv bitso 'ATOM/USD' 15m --from='2024-02-28T20:45:00Z' --to='2024-02-28T21:15:00Z' --repair-gaps
php artisan trademinator:sync-ohlcv bitso 'ATOM/USD' 15m --from='30 days ago' --queue --page-size=90
```

Implementation: [`SyncOHLCV.php`](../app/Console/Commands/SyncOHLCV.php).

## trademinator:backfill-ohlcv

Signature: `trademinator:backfill-ohlcv {--exchange=} {--symbol=} {--period=} {--audit} {--scheduled} {--status} {--resume} {--recover-boundaries}`

Description: Queue resumable older OHLCV history for subscribed markets, or inspect and resume paused backfills

Queue resumable older-history passes for active shared feeds. Normal mode also scans/queues closed-candle gap repairs and recovers pending feature/KNN rebuild steps. It uses the configured history and intelligence queues, not an all-history synchronous download. Filters force a fresh gap scan of matching feeds.

`--audit` scans all eligible feeds for gaps and returns before dispatch. `--scheduled` scans recent gaps and checks for pending intelligence rebuilds every 15 minutes.

`--status` only reads saved state and does not initialize or queue work. Dispatch requires enabled historical backfill and a persistent queue. `--resume` preserves candles and the cursor; it does not reset a live lease. Resume only a market's currently selected period. An empty historical response does not prove the coin's listing date.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--exchange` | All matching exchanges | Filter by configured CCXT exchange ID. |
| `--symbol` | All matching pairs | Filter by the exact exchange symbol, for example `ATOM/USD`. |
| `--period` | All matching selected periods | Filter by the shared feed's selected, case-sensitive candle timeframe. |
| `--status` | Off | Print saved progress/reasons/revisions as JSON without dispatching work. Available even when backfill is disabled. |
| `--resume` | Off | Resume a paused cursor. Requires all three filters and cannot be combined with `--status`. |
| `--recover-boundaries` | Off | Rewind paused boundary backfills to their oldest recorded candle, then dispatch recovery. Requires `--exchange`; cannot be combined with `--status` or `--resume`. |

```bash
php artisan trademinator:backfill-ohlcv
php artisan trademinator:backfill-ohlcv --exchange=bitso --symbol='ATOM/USD' --period=15m --status
php artisan trademinator:backfill-ohlcv --exchange=bitso --symbol='ATOM/USD' --period=15m --resume
```

Implementation: [`BackfillOHLCV.php`](../app/Console/Commands/BackfillOHLCV.php).

## trademinator:kraken-history

Signature: `trademinator:kraken-history {--dry-run : List eligible feeds without downloading} {--retry : Recheck completed entries}`

Description: Fill missing Kraken candles from full and quarterly OHLCVT archives

The daily 02:15 run checks the full archive and published quarterly updates. It fills gaps only for selected Kraken periods with an active subscription from an unsuspended user. Existing candles are preserved.

Use `--dry-run` to list eligible feeds without downloading data. Use `--retry` to recheck entries previously marked complete. The importer caches ZIP files under `storage/app/private/kraken-ohlcvt`.

```bash
php artisan trademinator:kraken-history --dry-run
php artisan trademinator:kraken-history
```

Implementation: [`ImportKrakenHistory.php`](../app/Console/Commands/ImportKrakenHistory.php).

## trademinator:candle-gaps

Signature: `trademinator:candle-gaps {--exchange=} {--symbol=} {--period=} {--no-scan}`

Description: Scan and report missing closed candles for active subscribed market feeds with suggested fixes

Scan active subscribed feeds and print missing ranges plus copyable `sync-ohlcv` repair commands. A normal scan updates existing gap-tracking records, but does not contact exchanges or queue repairs. The currently open candle is excluded. Adjacent ranges are combined; a one-candle hole gets one neighbouring candle on each side in its suggested repair interval.

With `--no-scan`, the report is only saved gap state: “NO TRACKED GAPS” is not proof that history is complete.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--exchange` | All matching exchanges | Filter by configured CCXT exchange ID. |
| `--symbol` | All matching pairs | Filter by the exact exchange symbol, for example `ATOM/USD`. |
| `--period` | All matching selected periods | Filter by the shared feed's selected, case-sensitive candle timeframe. |
| `--no-scan` | Off | Read previously tracked gaps without performing a fresh scan. |

```bash
php artisan trademinator:candle-gaps
php artisan trademinator:candle-gaps --exchange=bitso --symbol='ATOM/USD' --period=15m
php artisan trademinator:candle-gaps --exchange=bitso --no-scan
```

Implementation: [`CandleGaps.php`](../app/Console/Commands/CandleGaps.php).

## trademinator:select-candle-period

Signature: `trademinator:select-candle-period {exchange} {symbol} {--periods=1m,3m,5m,15m,30m,1h,4h,1d} {--tick-size=} {--threshold=0.7} {--coverage=0.8} {--minimum=0} {--sample=250} {--from=7 days ago} {--to=now}`

Description: Select the shortest sufficiently informative candle period

Fetch bounded recent samples and select the shortest candidate meeting information-quality, coverage and any explicitly requested sample-size requirement. A nonempty sample is required, but there is no default minimum candle count. Saves fetched candles and a successful selection record, then prints JSON. **This diagnostic command does not change the shared feed's selected period.** Use `evaluate-candle-period` to reevaluate/update automatic shared-feed selection.

The example tick size is illustrative; use the actual exchange metadata value.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `--periods` | `1m,3m,5m,15m,30m,1h,4h,1d` | Comma-separated candidate periods supported by the exchange and application. |
| `--tick-size` | Required | Positive minimum exchange price increment. |
| `--threshold` | 0.7 | Minimum information-quality score, 0–1. |
| `--coverage` | 0.8 | Minimum candle coverage, 0–1. |
| `--minimum` | 0 | Optional minimum completed sample count; nonnegative integer. Zero disables the count gate, but an empty sample never qualifies. |
| `--sample` | 250 | Maximum recent sample count; positive integer at least `--minimum`. |
| `--from` | `7 days ago` | Start of the candidate fetch interval; legacy date parsing. |
| `--to` | `now` | End of the interval; only completed samples qualify. |

```bash
php artisan trademinator:select-candle-period kraken 'BTC/USD' --tick-size=0.01
php artisan trademinator:select-candle-period kraken 'BTC/USD' --tick-size=0.01 --periods=5m,15m,1h --sample=250
```

Implementation: [`SelectCandlePeriod.php`](../app/Console/Commands/SelectCandlePeriod.php).

## trademinator:evaluate-candle-period

Signature: `trademinator:evaluate-candle-period {--exchange=} {--pair=} {--dry-run} {--outdated-only}`

Description: Evaluate and optionally update automatic candle periods for subscribed markets

Reevaluate active subscribed feeds using the automatic selection policy, including fee-aware label viability and available history. Runs immediately and reports current/result periods, BUY/SELL ratios, true-flat ratio, run P50/P95, rejected-reversal ratio, status and reason. Normal mode may change a selected period or request more history; it keeps a current period until the candidate comparison is complete and a replacement qualifies. Unlike gap/backfill commands, the pair filter is **`--pair`**, not `--symbol`.

All candidates are compared over the same `CANDLE_PERIOD_EVALUATION_DAYS` window (default 60 days). If no candidate qualifies, a separate round adds `CANDLE_PERIOD_FALLBACK_DAYS` (default 30 additional days), giving 90 days in total. Scores from different window lengths are never ranked together. Automatic evaluation has no minimum candle-count gate; `CANDLE_PERIOD_MINIMUM_CANDLES` is no longer used.

Candidates must meet the quality score (default 0.7), coverage (default 80%) and available history-depth requirements. The hard true-flat cap (`CANDLE_PERIOD_MAX_TRUE_FLAT_RATIO`, default 10%) rejects O=H=L=C-heavy periods regardless of their composite quality score. A failed recent or confirmation-window flat cap cannot be hidden by the longer fallback. BUY and SELL must each meet `CANDLE_PERIOD_MINIMUM_ACTION_RATIO` (default 2%) of finalized BUY + SELL + HOLD labels.

The rejected-reversal ratio is a comparative ranking metric, with no fixed maximum. The old `CANDLE_PERIOD_MAX_REJECTED_REVERSAL_RATIO` setting is ignored and can be removed. Rejections are counted during the shared training Action labeler's first fee-pruning pass. The denominator includes only reversals actually tested against the surviving pivot; HOLDs, same-direction cleanup and the second zigzag pass do not count. Movement must exceed twice the one-side taker fee. No tested reversals means unavailable evidence, not a zero rejection rate.

Among eligible candidates, rank by largest completed directional-run P50 (median), then largest P95, then greatest lower-quartile (P25) finalized swing surplus relative to the round-trip fee, then greatest median swing surplus relative to the fee, then lowest rejected-reversal ratio, then shortest candle period. Run lengths are measured in candles using `compare(close, open)` and `consecutive()`, with one observation per completed run. Neutral candles break runs; window-edge and gap-censored runs are excluded. There is no fixed minimum run length or run count: one-candle runs remain eligible, while no completed runs means unavailable run statistics.

Swing statistics use finalized, adjacent opposite BUY/SELL actions from the same automatic-action labeler used by training. Each continuous OHLCV segment is labeled separately; context-only endpoints and cross-gap movements do not count. BUY-to-SELL movement is `next_close / previous_close - 1`; SELL-to-BUY movement is `1 - next_close / previous_close`. P25 and median use linear interpolation. Surplus/fee is `(movement - 2 * one_side_taker_fee) / (2 * one_side_taker_fee)`: at a 1% round-trip fee, a 2% movement has a 1.0x surplus. These are retrospective directional movements, not realized trading profits. A zero fee leaves surplus/fee unavailable; ranking uses the corresponding gross swing quantiles instead. No finalized swings means unavailable swing evidence, not a perfect score. The mean is reported for inspection but does not determine the winner.

Moving to a **shorter** period is intentionally harder: it must satisfy `CANDLE_PERIOD_SHORTER_REENTRY_FLAT_RATIO` (default 5%) and all quality, coverage, BUY/SELL and run/reversal/swing-evidence gates in `CANDLE_PERIOD_SHORTER_CONFIRMATION_WINDOWS` (default 2) separate, non-overlapping historical windows. Each window uses the current comparison round's duration (60 days, or 90 days in the default fallback). The newest window supplies the ranking statistics. Repeating the same evaluation does not create a new confirmation. Missing older candidate history uses the existing backfill queue. A stale window end (`needs_refresh`) queues bounded `SyncMarketCandles` pages on the history queue, including for candidates whose older backfill has already completed. The refresh starts at the last candle inside that window, so an older confirmation window is not skipped because newer candles exist. A shared lease prevents repeated evaluations from queuing duplicate refresh chains; completion or terminal failure releases it. Remaining candidates are assessed, but selection waits until the required comparisons are resolved. Scheduled retries also include current-version feeds waiting for missing data. An asynchronous queue and running history workers are required; dry runs and `sync`/`null` queue connections never enqueue refreshes.

Dry run still performs evaluation and can contact exchanges; it does not change a selected period or queue history backfill or candidate refresh. It shows true-flat percentages and limits, P50/P95, completed-run counts, rejected-reversal percentages and tested-reversal counts for each attempted timeframe/window, with statuses such as `flat_failed`, `needs_refresh`, `insufficient_swing_evidence` and `insufficient_run_evidence`. A separate finalized-swing table shows count, round-trip fee, mean/P25/median movement and P25/median surplus in fee multiples.

Selection policy version 6 automatically reevaluates older selections. Only the winning selection's aggregate quality, run and economic summary (including swing statistics) is persisted in the existing selection audit. Per-candle comparisons, consecutive counters and candidate samples remain temporary. The feature schema is unchanged, so existing features need no blanket rebuild; after a period change, the normal feature dispatcher builds missing or outdated features for the newly selected period.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--exchange` | All matching exchanges | Filter by configured CCXT exchange ID. |
| `--pair` | All matching pairs | Exact exchange pair, such as `ATOM/USD`. |
| `--dry-run` | Off | Evaluate/report without changing the period or queuing history backfill/candidate refresh. |
| `--outdated-only` | Off | Only due feeds with no selection, an older selection version or a pending retry; use the configured scheduled batch limit (default 10). |

```bash
php -d memory_limit=512M artisan trademinator:evaluate-candle-period --exchange=bitso --pair='ATOM/USD' --dry-run
php -d memory_limit=512M artisan trademinator:evaluate-candle-period --exchange=bitso --pair='ATOM/USD'
php artisan trademinator:evaluate-candle-period --outdated-only
```

Implementation: [`EvaluateCandlePeriod.php`](../app/Console/Commands/EvaluateCandlePeriod.php).

## trademinator:build-features

Signature: `trademinator:build-features {exchange} {symbol} {period}`

Description: Replay stored completed candles into versioned, causal M2 features

Replay stored closed candles into `market_features` immediately. Does not fetch candles or train a model. Missing context and indicator warm-up stay missing; gaps restart warm-up. A long direct replay is still subject to its cooperative time limit. For routine queued catch-up, use `dispatch-market-features` and drain the `features` queue.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |

```bash
php artisan trademinator:build-features bitso 'ATOM/USD' 15m
```

Implementation: [`BuildMarketFeatures.php`](../app/Console/Commands/BuildMarketFeatures.php).

## trademinator:create-indicators

Signature: `trademinator:create-indicators {exchange} {symbol} {period} {from?} {to?} {--debug}`

Description: Build M2 indicators and feature vectors from stored completed candles

Compatibility entry point for the same M2 feature builder, with optional positional time bounds. Writes features, not source candles. Earlier history can still seed indicators before the requested output start. The legacy mixed-case `trademinator:CreateIndicators` is not registered.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `from` | All stored history | Optional lower candle-opening bound for feature output; legacy date parsing. |
| `to` | Now | Optional completion cutoff, capped at now; legacy date parsing. |
| `--debug` | Off | Retained for compatibility; currently has no effect in this command. |

```bash
php artisan trademinator:create-indicators bitso 'ATOM/USD' 15m '7 days ago' now
```

Implementation: [`CreateIndicators.php`](../app/Console/Commands/CreateIndicators.php).

## trademinator:dispatch-market-features

Signature: `trademinator:dispatch-market-features`

Description: Queue M2 feature builds for subscribed markets whose current feature version is behind

Queue catch-up for feeds with active nonsuspended subscribers, a selected period, and newer completed candles or pending source-history corrections. Live ingestion requests updates after persistence; the scheduler reconciles every minute and current streams are skipped. Requires `FEATURES_ENABLED=true`. Jobs use `FEATURES_QUEUE` (default **`features`**) and bounded replay continuations; a worker listening only to `default` will not drain that separate queue.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:dispatch-market-features
```

Implementation: [`DispatchMarketFeatures.php`](../app/Console/Commands/DispatchMarketFeatures.php).

## trademinator:derive-timeframe

Signature: `trademinator:derive-timeframe {exchange} {symbol} {base} {period} {--from=} {--as-of=}`

Description: Derive complete larger candles from the selected base period and reuse the M2 feature pipeline

Build larger closed candles from stored selected-base history and reuse the feature pipeline. Runs immediately; it does not fetch missing source candles. Only complete, compatible larger intervals can be derived. This does not switch the feed's selected period or automatically train every derived timeframe.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `base` | Required | Stored selected source timeframe, for example `15m`. |
| `period` | Required | Compatible larger target timeframe, for example `1h`. |
| `--from` | Unset | Optional lower history bound; research UTC date/millisecond format. |
| `--as-of` | Current cutoff | Latest observable completion time; research UTC date/millisecond format. |

```bash
php artisan trademinator:derive-timeframe bitso 'ATOM/USD' 15m 1h
```

Implementation: [`DeriveMarketHistory.php`](../app/Console/Commands/DeriveMarketHistory.php).

## trademinator:collect-market-context

Signature: `trademinator:collect-market-context`

Description: Collect timestamped CoinGecko context for subscribed markets

Collect and store CoinGecko snapshots for active subscriptions in the current process. Uses the shared context lock, resolves eligible pending mappings and deduplicates observations by UTC hour. Requires enabled/configured CoinGecko access. Ambiguous mappings need resolution; fresh snapshots cannot recreate missing historical context. No worker is required for this command itself.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:collect-market-context
```

Implementation: [`CollectMarketContext.php`](../app/Console/Commands/CollectMarketContext.php).

## trademinator:fetch-market-context

Signature: `trademinator:fetch-market-context {--coin=} {--vs-currency=} {--exchange=} {--symbol=}`

Description: Fetch fresh CoinGecko context immediately for one mapped coin/quote or exchange/pair

Fetch and save fresh context immediately for one already resolved mapping. Supply **exactly one complete selector**: coin plus quote, or exchange plus symbol. Mixed/incomplete selectors fail. An active subscription is not required for this manual fetch. No jobs are queued and no `--force` option is needed. It does not rebuild features or models.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--coin` | Unset | CoinGecko coin ID, not ticker; requires `--vs-currency`. |
| `--vs-currency` | Unset | Mapped quote currency such as `usd`; requires `--coin`. |
| `--exchange` | Unset | Configured CCXT exchange ID; requires `--symbol`. |
| `--symbol` | Unset | Mapped exchange pair; requires `--exchange`. |

```bash
php artisan trademinator:fetch-market-context --exchange=bitso --symbol='ATOM/USD'
php artisan trademinator:fetch-market-context --coin=cosmos --vs-currency=usd
```

Implementation: [`FetchMarketContext.php`](../app/Console/Commands/FetchMarketContext.php).

## trademinator:collect-market-events

Signature: `trademinator:collect-market-events {--force : Reprocess the latest GDELT GKG batch}`

Description: Discover GDELT GKG fork-related event candidates for owner review

Collect GDELT GKG fork-related candidates immediately for owner review. Requires enabled GDELT configuration; otherwise exits without collection. Uses a shared lock. A candidate is not an automatically confirmed event or an order instruction.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--force` | Off | Reprocess the latest GKG batch even if already seen; does not bypass the enabled setting or lock. |

```bash
php artisan trademinator:collect-market-events
php artisan trademinator:collect-market-events --force
```

Implementation: [`CollectGdeltMarketEvents.php`](../app/Console/Commands/CollectGdeltMarketEvents.php).

## trademinator:refresh-market-discovery

Signature: `trademinator:refresh-market-discovery`

Description: Refresh bounded CoinGecko discovery and market conditions without subscribing or trading

Refresh optional market-discovery context immediately under a shared lock. Updates discovery data, not user subscriptions, and never executes trades. Uses configured provider access; an already-running refresh is reported without starting another.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:refresh-market-discovery
```

Implementation: [`RefreshMarketDiscovery.php`](../app/Console/Commands/RefreshMarketDiscovery.php).

## trademinator:build-dataset

Signature: `trademinator:build-dataset {exchange} {symbol} {period} {--schema=core} {--features=} {--horizon=12} {--fee-bps=10} {--slippage-bps=5} {--min-return-bps=10} {--from=} {--to=} {--as-of=}`

Description: Freeze M2 features and fee-aware future labels into an immutable M3 dataset

Create a new immutable **fee-aware research** snapshot from existing features and closed candles. Runs immediately and prints a manifest with `dataset_id`. It neither fetches market data nor trains KNN. Missing selected inputs exclude a row rather than becoming zero. Repeat runs create additional snapshots.

Basis-point inputs must be nonnegative and below 10,000. The example values are research assumptions, not a claim about the named exchange's current fees. These M3 labels are distinct from the semantic datasets used by `knn-build`.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `--schema` | `core` | `core`, `technical`, `full`, or `custom`; see Choosing a feature schema. |
| `--features` | Unset | Ordered comma-separated known M2 keys. Required for `custom`, rejected for other schemas; no duplicate keys. |
| `--horizon` | 12 | Future candle count, integer 1–10,000. Research entry is next open and exit is the horizon-th subsequent close. |
| `--fee-bps` | 10 | Assumed fee per side in basis points; 10 bps = 0.10%. |
| `--slippage-bps` | 5 | Assumed adverse slippage per side; 5 bps = 0.05%. |
| `--min-return-bps` | 10 | Strict net-return threshold beyond costs for directional labels; equality is HODL. |
| `--from` | Earliest eligible feature | Inclusive decision-time lower bound; research UTC date/millisecond format. |
| `--to` | As-of cutoff | Inclusive decision-time upper bound. Outcomes can mature later, up to `--as-of`. |
| `--as-of` | Now | Latest time label outcomes may be known, capped at now. Does not recreate old provider snapshots. |

```bash
php artisan trademinator:build-dataset bitso 'ATOM/USD' 15m --schema=core --horizon=12 --fee-bps=10 --slippage-bps=5
php artisan trademinator:build-dataset bitso 'ATOM/USD' 15m --schema=custom --features=trend.direction,momentum.rsi_14 --horizon=6
```

Implementation: [`BuildResearchDataset.php`](../app/Console/Commands/BuildResearchDataset.php).

## trademinator:dataset-info

Signature: `trademinator:dataset-info {dataset}`

Description: Verify an M3 dataset checksum and display its frozen manifest

Read and verify a stored dataset and print its manifest as JSON. Needs both its database record and private files. A missing/corrupt snapshot fails; no new dataset is created.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `dataset` | Required | Dataset UUID printed by a successful build, not a filename. Replace `DATASET_UUID` with that real ID. |

```bash
php artisan trademinator:dataset-info DATASET_UUID
```

Implementation: [`InspectResearchDataset.php`](../app/Console/Commands/InspectResearchDataset.php).

## trademinator:recover-research-datasets

Signature: `trademinator:recover-research-datasets {--apply : Restore missing/mismatched manifest.json files only when rows.jsonl still matches the DB manifest} {--human-only : Inspect only datasets referenced by immutable human-training snapshots}`

Description: Audit missing research artifacts and safely restore recoverable dataset manifests

Audit research dataset artifacts against their durable database manifests. By default this command is read-only. `--apply` repairs only a missing or mismatched `manifest.json` when the existing `rows.jsonl` still matches the database manifest row count and SHA-256. It never recreates missing or invalid row artifacts and never deletes stale database records.

| Option | Default | Effect |
| --- | --- | --- |
| `--apply` | Off | Restore `manifest.json` only for checksum-valid `rows.jsonl` artifacts. |
| `--human-only` | Off | Inspect only dataset IDs referenced by immutable human-training snapshots. |

```bash
php artisan trademinator:recover-research-datasets --human-only
php artisan trademinator:recover-research-datasets --human-only --apply
```

Implementation: [`RecoverResearchDatasets.php`](../app/Console/Commands/RecoverResearchDatasets.php).

## trademinator:backtest

Signature: `trademinator:backtest {dataset} {--strategy=majority} {--train=500} {--test=100} {--gap=0} {--rolling}`

Description: Run purged walk-forward baseline evaluation on a frozen M3 dataset

Evaluate a frozen fee-aware M3 dataset using chronological, outcome-purged folds. Save a new research backtest record/report and print its ID/path/summary. This is not live trading or a KNN training command. Cost-free M4 semantic datasets are rejected. Enough mature rows must remain after purging.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `dataset` | Required | Verified fee-aware research dataset UUID; replace `DATASET_UUID`. |
| `--strategy` | `majority` | `majority`: most frequent training label; `trend`: sign of `trend.direction` (must be in schema); `buy`: always BUY; `hodl`: always HODL. |
| `--train` | 500 | Minimum eligible training rows, integer 1–50,000; fixed window size in rolling mode. |
| `--test` | 100 | Test-block row count, integer 1–50,000. |
| `--gap` | 0 | Additional excluded dataset rows before each test block, integer 0–50,000. Outcome purging still applies. |
| `--rolling` | Off | Use a fixed-length training window instead of expanding history. |

```bash
php artisan trademinator:backtest DATASET_UUID --train=500 --test=100
php artisan trademinator:backtest DATASET_UUID --strategy=trend --train=500 --test=100 --gap=12 --rolling
```

Implementation: [`BacktestResearchDataset.php`](../app/Console/Commands/BacktestResearchDataset.php).

## trademinator:owner-init

Signature: `trademinator:owner-init {user-uuid}`

Description: Set the first verified Server owner on an installation without owners

On a new installation, supply the UUID of an active user with verified email. This command refuses to replace an existing owner. Manage additional owners under **Owner → Server settings**.

For an upgrade, retain a private backup of the database and environment. Compare node overrides first, especially storage paths and trusted proxies. Migrate once on the authoritative host with its existing environment and shared Laravel key. The migration imports explicit Trademinator overrides even when configuration is cached. Existing worker policies and training budgets retain precedence. Rebuild configuration caches, synchronize all nodes, publish the release, check each node and restart long-running processes. Verify owner access and effective settings before retiring old variables. A rollback needs the retained environment and the previous code.

## trademinator:outcome-audit

Signature: `trademinator:outcome-audit {exchange} {symbol} {period} {--dataset= : Current semantic dataset; defaults to the published model dataset} {--k= : Fixed K for all research comparisons; defaults to the published Outcome K} {--timeout=3600 : Read-only research budget in seconds}`

Description: Read-only Outcome KNN research across horizons and feature groups with final holdout reserved

Read-only Outcome KNN research command. It never publishes a model, moves an intelligence head, changes readiness, or evaluates the final reserved holdout. The command uses one fixed K across comparisons so horizon and feature-group diagnostics do not silently retune K on the same research data.

The report reserves the final 20% of the frozen dataset by decision time and reports it as `final_holdout.evaluated=false`. Research comparisons use only earlier rows whose alternative Outcome labels are available before that cutoff.

The horizon sweep evaluates approximately `H/2`, `H`, `1.5H`, and `2H`. On technical/full source datasets it uses the Technical feature group for all horizons; otherwise it reports `source_schema`. At the current H, it compares Core and Technical. Patterns are reported as informational-only and are never appended to KNN vectors.

Each evaluated variant reports:

- five-class supported accuracy, Macro-F1 and per-class precision/recall/F1;
- the chronological majority-class baseline and improvement over it;
- the collapsed three-class BEAR / NEUTRAL / BULL confusion matrix, accuracy and Macro-F1;
- ordinal diagnostics: exact accuracy, within-one-class accuracy, mean absolute class error, same-direction accuracy, opposite-direction rate and extreme-opposite rate;
- coverage, confidence and the current Outcome validation gates for reference.

Examples:

```bash
php -d memory_limit=512M artisan trademinator:outcome-audit bitso 'ATOM/USD' 15m
php -d memory_limit=512M artisan trademinator:outcome-audit bitso 'ATOM/USD' 15m --k=7 --timeout=3600
php -d memory_limit=512M artisan trademinator:outcome-audit bitso 'ATOM/USD' 15m --dataset=DATASET_UUID --k=7
```

Use this command to investigate Outcome target/horizon/feature quality before changing production validation rules. After choosing a research direction, validate that redesign on a still-untouched final holdout before changing readiness or signal scoring.

## trademinator:knn-build

Signature: `trademinator:knn-build {exchange} {symbol} {period} {--dataset=} {--schema=core} {--from=} {--to=} {--as-of=} {--context-fallback= : Deprecated compatibility flag; CoinGecko is always optional}`

Description: Build closed-candle semantic knowledge and validate KNN and pattern intelligence

Build/validate intelligence for one market immediately from existing data. Creates immutable artifacts and can update the active head; it does not fetch missing history. Requires features, private artifact storage and the appropriate locks. A successful command can produce an **abstaining** model: exit 0 does not mean validation passed.

`--dataset` cannot be combined with any date option or a non-default schema. It requires a compatible semantic dataset for the same market, not a fee-aware M3 research dataset. There is no `--all`, `--queue`, `--force` or `--timeout` option on this command. Use the dispatcher for scheduled bulk training; its weekly-generation behavior is not a forced rebuild of all completed models.

**Per algorithm run** grants each algorithm and parameter run its own time allowance, including each K candidate across all tuning folds. Shared neighbor computation counts toward every candidate, while another K's scoring time does not. Holdouts, ablations, pattern learners, lead/lag runs, and Human Training policies get fresh allowances. A value of `86400` therefore permits 24 hours per run, and the complete build can run longer. Dataset construction has its separate research limit. See [training and queue budgets](CRONTABS.md#m4-intelligence-workers) for the calculated whole-build guard and renewable locks.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `--dataset` | New snapshot | Existing compatible semantic dataset UUID. Mutually exclusive with date selection and non-default schema. |
| `--schema` | `core` | New snapshot input schema: `core`, `technical`, or `full`. |
| `--from` | All available eligible history | Optional inclusive decision-time start for an explicitly bounded build; model expiration does not restrict it. |
| `--to` | Training cutoff | Inclusive decision-time end, bounded by the effective cutoff. |
| `--as-of` | Before newest closed feature | Outcome-availability cutoff, capped at now; research UTC date/millisecond format. |

```bash
php -d memory_limit=512M artisan trademinator:knn-build bitso 'ATOM/USD' 15m --schema=core
php -d memory_limit=512M artisan trademinator:knn-build bitso 'ATOM/USD' 15m --schema=full
php artisan trademinator:knn-build bitso 'ATOM/USD' 15m --dataset=DATASET_UUID
```

CoinGecko is **independent optional Outcome intelligence**, not part of the KNN vector.
Schema/profile definitions:

| Profile | KNN features | Optional CoinGecko Random Forest |
| --- | --- | --- |
| `core` | 15 technical | No |
| `technical` | 18 technical | No |
| `enhanced` | 15 technical | Yes, when separately enabled and validated |
| `full` | 18 technical | Yes, when separately enabled and validated |

The prior Full 27-column KNN was retired. Historical observations and annotations are
preserved, but old 27-feature Full datasets/models require rebuilding.
The `--context-fallback` flag is deprecated and no longer changes selected KNN columns.
Existing `--schema=full --context-fallback=technical` scripts will build the new
18-dimensional Full model, which works without CoinGecko.

CoinGecko insight training is controlled independently with
`INTELLIGENCE_COINGECKO_INSIGHT_ENABLED`. Trading influence remains off with
`INTELLIGENCE_COINGECKO_INFLUENCE_ENABLED=false` unless explicitly enabled after
paired holdout validation.

```bash
php -d memory_limit=512M artisan trademinator:knn-build bitso 'ATOM/USD' 15m --schema=enhanced
php -d memory_limit=512M artisan trademinator:knn-build bitso 'ATOM/USD' 15m --schema=full
```

## trademinator:auto-label

Signature: `trademinator:auto-label {exchange? : Optional exchange class, for example bitso} {symbol? : Optional pair; requires exchange, for example ATOM/USD} {--json : Emit machine-readable JSON instead of a table}`

Description: Run Action auto-labeling and publish shared Outcome/Action diagnostics for active market feeds

Run the exact Action auto-label / horizon analysis used by weekly intelligence training without publishing a model. With no arguments it analyzes every active subscribed market with a selected period. Supplying only `exchange` limits the run to that exchange; supplying `exchange symbol` limits it to one pair.

The analysis reads all available history without an age limit, splits history at candle gaps, and auto-labels each contiguous run independently. Every valid consecutive opposite BUY/SELL pivot distance contributes to `d`. At least 30 valid `d` observations are required for an Outcome horizon; 30 is a minimum, never a cap. When valid, `H = round(sum(d * frequency) / sum(frequency))`. The same finalized Action labels are the algorithmic Action KNN targets.

Examples:

```bash
php artisan trademinator:auto-label
php artisan trademinator:auto-label bitso
php artisan trademinator:auto-label bitso 'ATOM/USD'
php artisan trademinator:auto-label bitso 'ATOM/USD' --json
```

This command is diagnostic/manual auto-label execution only. Use `trademinator:knn-build` to publish a fresh model immediately. The normal Monday intelligence build performs the same auto-label pass automatically and uses it for both Action KNN training and Outcome horizon derivation.

## trademinator:dispatch-market-intelligence

Signature: `trademinator:dispatch-market-intelligence {--force : Create a fresh build generation, even if this week was already built or scheduling is disabled} {--expired : Refresh aging models or exhausted daily history with new evidence} {--all : With --force, also rebuild every previously published market and period}`

Description: Queue weekly or age-based training for subscribed markets and selected periods

Queue training for all active subscribed feeds with selected periods on `INTELLIGENCE_QUEUE` (default `intelligence`). Requires enabled intelligence and a persistent queue. Uses the current weekly generation key; already completed generations are not a force-rebuild target. This command only dispatches; set the fallback `--timeout` on the worker command. Training jobs carry a timeout calculated from all enabled algorithm and parameter runs; it takes precedence over the worker's timeout fallback. See [training and queue budgets](CRONTABS.md#m4-intelligence-workers).

| Option | Default | Effect |
| --- | --- | --- |
| `--force` | Off | Request a fresh generation even if the weekly build is complete or scheduling is disabled. |
| `--expired` | Off | Queue subscribed selected-period heads whose training cutoff has reached the refresh threshold. Cannot be combined with `--force` or `--all`. Training uses all available eligible history. |
| `--all` | Off | With `--force`, include every previously published market and period. |

```bash
php artisan trademinator:dispatch-market-intelligence
php artisan trademinator:dispatch-market-intelligence --expired
```

Implementation: [`DispatchMarketIntelligence.php`](../app/Console/Commands/DispatchMarketIntelligence.php).

## trademinator:dispatch-lead-lag

Signature: `trademinator:dispatch-lead-lag`

Description: Queue daily lead/lag and downstream intelligence reevaluation for overlapping subscribed markets

Queue daily intelligence reevaluation for matching symbol/selected-period groups present on at least two distinct subscribed exchanges. Requires intelligence, lead/lag and daily refresh to be enabled, plus a persistent queue. Work goes to the configured intelligence queue. It does not assume that an exchange always leads based on location.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:dispatch-lead-lag
```

Implementation: [`DispatchLeadLagIntelligence.php`](../app/Console/Commands/DispatchLeadLagIntelligence.php).

## trademinator:performance-benchmark

Signature: `trademinator:performance-benchmark {--rows=256 : Synthetic training rows and candles (120 to 2000)} {--plans : Include read-only database EXPLAIN plans} {--exchange=kraken} {--symbol=BTC/USD} {--period=1m} {--json : Emit machine-readable diagnostics}`

Description: Profile registered learners and technical indicators using synthetic data without publishing models

    php artisan trademinator:performance-benchmark --rows=256 --json
    php artisan trademinator:performance-benchmark --rows=1000 --plans --exchange=ndax --symbol=BTC/CAD --period=5m --json

The benchmark prepares synthetic chronological vectors once per target. For each registered research learner it times training, in-memory storage and restoration, and 50 predictions. A mismatch between the original and restored predictions fails the command. Peak extra bytes cover the fitted model, round trip and prediction work. Each indicator receives a fresh copy of the same indexed candles. Timings include dependencies. Compare the hashes on matching runtimes and inputs. A seed alone cannot guarantee deterministic native tensor operations.

The default output is formatted JSON. Use `--json` for one compact line. The optional `--plans` flag runs read-only EXPLAIN statements against the configured database. Only the plans use the exchange, symbol and period. Review the chosen keys and row estimates on production-like data before changing indexes. Benchmarking never selects a winner, updates a model head or dispatches training jobs.

## trademinator:algorithms

Signature: `trademinator:algorithms {--json : Include policies, parameter definitions, and persistence requirements}`

Description: Inspect registered intelligence learners and their research and production capabilities

Read-only registry inspection. The table lists each registered learner, target capability, research availability and production-approved targets. JSON adds learner policy versions, parameter metadata, validation thresholds and artifact storage requirements. Weighted KNN is the only production-approved learner; the three other built-in learners remain research-only. Registration of an additional code-owned definition in intelligence.algorithm_definitions discovers it for its declared research targets without changing the tournament engine. A definition implementing the production contract is still not authorized unless explicitly approved in code and compatible with the implemented production storage format. Bump the learner policy version when fitting or prediction behavior changes. Do not use tournament rank or a configuration override as production authorization.

    php artisan trademinator:algorithms
    php artisan trademinator:algorithms --json

## trademinator:tournament-cohort

Signature: `trademinator:tournament-cohort {dataset? : Frozen source dataset UUID} {--max-rows=2400 : Maximum scoring rows (100 to 4000). Training uses all eligible history} {--inspect= : Verify and inspect an existing cohort SHA-256 without writing}`

Description: Freeze or inspect immutable research comparison inputs without training or promotion

Freeze an immutable, verified research comparison without training. The command prints the content SHA-256, source identity, sample count, label exclusions, target membership counts and chronological split digests (not the full row data). Repeated freezing of an identical source/sample reuses the same stored cohort. `--max-rows` caps scoring observations; training uses all eligible history.

    php -d memory_limit=128M artisan trademinator:tournament-cohort DATASET_UUID --max-rows=2400
    php -d memory_limit=128M artisan trademinator:tournament-cohort --inspect=COHORT_SHA256

The inspect form is read-only. A saved cohort remains inspectable after the source files are pruned. The full source checksum is required before creating a new cohort; missing/corrupt source files are errors, not failed scores. The existing tournament command automatically freezes a cohort before evaluation; use trademinator:tournament-dispatch COHORT_SHA256 to queue a fair evaluation of an existing cohort. The database retains exact normalized rows and split indexes for future comparison.

## trademinator:tournament-compare

Signature: `trademinator:tournament-compare {cohort : Verified frozen comparison SHA-256} {--budget-seconds=600 : Total evaluation budget, 1 to 900 seconds}`

Description: Run one explicitly requested research-only fair comparison in bounded subprocesses

Explicitly evaluate one frozen cohort with the versioned fair research evaluator:

    php -d memory_limit=512M artisan trademinator:tournament-compare COHORT_SHA256 --budget-seconds=600

This is a single foreground evaluation, not a distributed queue dispatch. The budget accepts 1–900 seconds; individual isolated candidate processes receive at most 120 seconds and a 512 MiB PHP limit. An incomplete evaluation is saved with unavailable evidence and no confirmed research champion for the incomplete target. The command prints the run UUID for inspection.

Each built-in learner receives three parameter configurations and the same chronological validation observations. Only the validation-selected configuration reaches the final holdout. Under `relative-primary-quality-v1`, the validation leader must equal or beat the strongest measurable competing learner on that holdout. No absolute primary-score threshold or minimum improvement margin applies. Coverage, calibration and directional evidence checks still apply. The holdout cannot select a replacement. Older frozen runs retain their original policy.

The actual incumbent is compared separately when its saved evidence, label definitions and chronology allow a fair comparison. These scores measure prediction quality. Fair runs remain in `intelligence_tournament_runs` and do not replace the legacy projection, publish shadows or authorize production. Use `trademinator:tournament-dispatch` for distributed fair evaluation. The legacy `--all` option runs a separate fixed evaluator.

## trademinator:tournament-dispatch

Signature: `trademinator:tournament-dispatch {cohort? : Frozen cohort SHA-256} {--eligible : Prepare a bounded batch of currently eligible subscribed market heads} {--dry-run : Preview --eligible without saving cohorts, starting runs or dispatching jobs} {--limit=4 : Maximum markets for --eligible, 1 to 8} {--max-rows=2400 : Scoring sample cap for --eligible. Training uses all eligible history}`

Description: Create durable fair research tournament work on the existing tournament queue

Create durable fair evaluation work without fitting in the dispatcher. Supply a saved cohort digest or request a bounded batch of eligible, subscribed, current-period published heads:

    php -d memory_limit=512M artisan trademinator:tournament-dispatch COHORT_SHA256
    php -d memory_limit=512M artisan trademinator:tournament-dispatch --eligible --limit=4 --max-rows=2400
    php -d memory_limit=512M artisan trademinator:tournament-dispatch --eligible --dry-run

`--dry-run` previews eligible work without saving cohorts, starting runs or dispatching jobs. It requires `--eligible`. `--max-rows` limits scoring, while training uses all eligible history.

Update the Server and all tournament workers before starting new relative-policy runs. Updated workers can finish previous `durable-steps-v1` runs. An active identical cohort is reused. Another active cohort for the same market is refused. The eligible batch skips active markets and datasets already completed under the current relative policy. Datasets evaluated only under the old policy can be evaluated again without changing historical reports. Use an explicit cohort to request another attempt. At most eight market runs are active. Dispatch does not select a production algorithm or publish a shadow.

## trademinator:tournament-weekly

Signature: `trademinator:tournament-weekly {--limit=4 : Batch size per phase, 1 to 20} {--dry-run : Display status and eligible sources without scheduling, closing or switching}`

Description: Advance weekly Action comparisons and switch verified winners on Saturdays from 06:00 Toronto time

Advance durable weekly comparisons in batches of 1–20 per phase. The scheduler runs this command every five minutes. Winner activation is restricted to Saturdays from 06:00 in America/Toronto; the weekly rebuild runs at 06:30 and new tournament intake opens at 08:00. Normal execution can queue work and activate verified winners. `--dry-run` only displays the window, recent cycles and eligible sources, without scheduling work or changing production.

```bash
php artisan trademinator:tournament-weekly --dry-run
php artisan trademinator:tournament-weekly --limit=4
```

Implementation: [`WeeklyTournamentCommand.php`](../app/Console/Commands/WeeklyTournamentCommand.php).

## trademinator:tournament-work

Signature: `trademinator:tournament-work {--limit=12 : Maximum step messages per tick}`

Description: Recover expired fair-tournament step leases and replenish the bounded queue

    php artisan trademinator:tournament-work --limit=12

Reconcile expired queued/running leases and enqueue bounded durable steps. The scheduler invokes this every minute with a shared lock. It never starts new cohorts automatically or performs training inline. At most 24 fair steps are in flight globally; candidate steps have a 120-second subprocess budget, 180-second job timeout, 240-second execution lease, one-hour queued lease, two execution attempts and five dispatches. Existing subscriber/aging priority applies. Each job rechecks its immutable run and split before execution and uses the current token for completion. An incomplete target cannot declare a confirmed research champion.

## trademinator:tournament-cancel

Signature: `trademinator:tournament-cancel {run : Distributed run UUID} {--force : Confirm cancellation}`

Description: Cancel a distributed research run while preserving its completed evidence

    php artisan trademinator:tournament-cancel RUN_UUID --force

Cancel the whole distributed research run while preserving completed evidence. Late deliveries become no-ops. Cancelling a current queued evaluation step in the owner queue controls has the same effect; cancelling an obsolete queue token cannot cancel a newer reservation.

## trademinator:tournament-run

Signature: `trademinator:tournament-run {run : Immutable run UUID} {--report : Include the full saved result, if available} {--steps : Include up to 100 durable step summaries and attempts} {--step-page=1 : Step details page}`

Description: Read and verify a saved tournament attempt and its immutable manifest

    php artisan trademinator:tournament-run RUN_UUID
    php artisan trademinator:tournament-run RUN_UUID --report
    php artisan trademinator:tournament-run RUN_UUID --steps --step-page=1

Read and checksum-verify the immutable run manifest; the optional report flag verifies and returns the stored result. Each new tournament has its own run UUID even when the cohort is reused. Existing latest reports are copied into the history as legacy snapshots before replacement. Legacy snapshots have no frozen cohort and are not comparable production qualification evidence. Distributed attempt states include running, completed, failed and cancelled; legacy snapshots remain legacy. The --steps option returns up to 100 step summaries (phase, execution/result status, worker, timings, attempts and recovery reasons). Distributed work is recovered by the scheduler; interrupted foreground attempts are not automatically converted to distributed work.

## trademinator:tournament

Signature: `trademinator:tournament {dataset? : Frozen research dataset UUID, omitted with --all} {--max-rows=2400 : Scoring sample within the last 30 days (100 to 4000). Training uses all eligible history} {--all : Queue each currently published market dataset}`

Description: Queue research-only Rubix Outcome and Action tournaments on the dedicated tournament queue

Dispatch one unique queue job per dataset to the dedicated tournament queue. The worker freezes the exact bounded sample and candidate-policy manifest, then appends its result to immutable run history while updating the legacy latest-report projection. Each worker runs Rubix weighted KNN, Classification Tree, Random Forest and Multilayer Perceptron sequentially for Outcome and Action. Evaluation uses the latest 30 dataset days, with at most 2400 candles by default; `--max-rows` accepts 100 to 4000. This evaluation limit does not cap production training history. Results are research-only and do not affect production signals. Use a separate one-worker tournament queue consumer under a 512 MB PHP limit. Use:

    php -d memory_limit=512M artisan trademinator:tournament DATASET_UUID --max-rows=2400
    php -d memory_limit=512M artisan trademinator:tournament --all --max-rows=2400

Drain those jobs with `php -d memory_limit=512M artisan trademinator:queue-work redis-tournament --queue=tournament --slot=1 --stop-when-empty --max-time=50 --timeout=900 --memory=384 --tries=2`. Match the positional connection to `INTELLIGENCE_TOURNAMENT_CONNECTION` (Redis default `redis-tournament`) and `--queue` to `INTELLIGENCE_TOURNAMENT_QUEUE` when customized; the [research worker cron](CRONTABS.md#research-tournament-worker) also drains shadow work.

## trademinator:shadow

Signature: `trademinator:shadow {mode : publish|predict|score} {--dataset= : Tournament dataset UUID} {--limit=4 : Maximum legacy publication dispatches per invocation}`

Description: Research-only queued challenger publication, candle prediction and delayed scoring

Queue legacy research champion fitting using `trademinator:shadow publish --dataset=DATASET_UUID`. Scheduled publication considers eligible subscribed selected-period heads with source files and unpublished legacy leaders (default batch limit four). Predict and score deduplicate outstanding jobs per model/mode. The legacy publisher does not consume fair-run history. `trademinator:shadow predict` dispatches research-only inference jobs to the tournament queue; `trademinator:shadow score` dispatches delayed scoring jobs. Scores require a **newer** frozen research dataset with finalized labels and label-availability times after the original prediction; no retroactive scoring against the training snapshot. Nothing modifies the published KNN or Client trading logic.

## trademinator:fair-shadow

Signature: `trademinator:fair-shadow {mode : publish|inspect|stop|capture|score|labels} {id? : Fair run UUID for publish; session UUID for inspect or stop} {--target= : Independently confirmed outcome or action} {--candles= : Default five days of decisions, capped at 2400. The final fill must close within seven days.} {--slippage-bps=5 : Must match the five basis points used for tournament limits} {--force : Confirm stopping a research session}`

Description: Publish exact evaluated research fits, dispatch prospective paired evidence, or inspect research-only qualification

Publish only a confirmed validation-selected target from a newly completed distributed comparison with a retained exact evaluated fit:

    php -d memory_limit=512M artisan trademinator:fair-shadow publish RUN_UUID --target=action --candles=100 --slippage-bps=5
    php -d memory_limit=128M artisan trademinator:fair-shadow inspect SESSION_UUID
    php artisan trademinator:fair-shadow stop SESSION_UUID --force

Use outcome or action independently. The session pins the actual current published automatic incumbent and identical feature/label contract. Publication refuses old runs without retained fit bytes, nonconfirmed leaders, incompatible models, stale candle anchors or grids beyond the seven-day session limit. The default grid covers five days of decisions, capped at 2400 candles; the final fill must close before day seven. Slippage must match the tournament limit of five basis points. A short candle count can be used for a technical acceptance test, not a production qualification claim. No automatic session publication, challenger promotion or Client order is enabled.

The scheduler queues fair-shadow capture every minute, score and labels every 15 minutes. These commands enqueue deduplicated work; they do not fit or predict inline. An optional session UUID scopes a dispatch:

    php artisan trademinator:fair-shadow capture SESSION_UUID
    php artisan trademinator:fair-shadow score SESSION_UUID
    php artisan trademinator:fair-shadow labels SESSION_UUID

Capture records all expected slots, including missed/unavailable ones, and never predicts after the following close. Independent finalized labels must mature after the actual recorded prediction. Action uses checksummed canonical label sets and requests bounded resumable refresh slices when pending (daily rebuild cadence); this may update shared derived label-set diagnostics but never production heads or signals. Scoring can be pending for an unfinished pivot. A session closes after all recorded evidence is accounted for or at the seven-day deadline. Incomplete evidence keeps the incumbent; stopping a session preserves evidence. Cancelling an individual queued wakeup does not cancel the session.

Action alone determines paper BUY, HOLD and SELL decisions. In an Outcome comparison, both arms use the same incumbent Action predictions. Compare the forecasts using the paired classification metrics. Earlier decision-matrix sessions retain their recorded paper actions. Their relative quality is unavailable under the new policy (`decision_policy_changed`).

Each paper account starts with 10,000 quote units, the frozen taker fee and configurable per-fill slippage. It fills at the next original candle open strictly after prediction and marks at close. Both arms hold on a missed pair. A missing price bar stops the paper replay. No leverage, measured spread, liquidity or exchange minimums are modeled. Inspect reports measured paired classification, completeness, latency, costs, net return and drawdown, with explicit missing/invalid evidence and research-only qualification. The `fair-shadow inspect` command and shadow page show relative quality against the pinned current incumbent. Incomplete evidence, a missing score, a changed policy or a changed incumbent cannot establish equality. A tie passes the quality check and keeps the incumbent. This report does not authorize promotion or measure actual Client performance.

## Owner tournament leaderboard and history

The verified server owner can open /owner/tournaments (Owner → Tournaments). The default view lists the newest fair attempt per market/candle period, with independent Outcome and Action confirmed leaders; Run history retains all attempts, including legacy snapshots. Filter by market, cohort digest, status, evaluator or search. Open an attempt to inspect frozen sample/target splits, validation-only ranking, chosen and explored parameter variants, holdout gates, fitted-artifact pointer, historical incumbent evidence and paginated distributed step/worker history. Active run progress updates every 20 seconds while visible; refresh the full page after completion.

Same-cohort history provides a two-attempt comparison for matching completed fair evaluation contracts. Other cohorts/evaluators/runtimes are not ranked together. Legacy projections and unpaired legacy shadows have separate views. Shadow sessions link to the original run and display the independently scored paired evidence, capture completeness and paper costs/returns/drawdown, without claiming production approval. Session detail and observation pages use bounded verified reads. Raw estimator bytes and lock tokens remain private. The UI has no write or promotion operations; use the existing CLI commands for explicit research dispatch, session publication or stopping. M5.4.7 governs production qualification. The leaderboard and run detail display current target-local shadow planning indicators: no confirmed challenger, retain ready incumbent (no additional comparison), pending/unverified evidence, replacement needs qualification, or an existing active session (no duplicate). The indicator is advisory, not proof that a newly fitted candidate or changed policy is approved. Weekly automatic tournament/qualification orchestration and verified prospective evidence reuse are specified in M5.4.7; manual publication and running sessions are unchanged.

## trademinator:storage-audit

Signature: `trademinator:storage-audit {--limit=1000}`

Description: Read-only table sizes, disk headroom and bounded orphan checks

Use the optional limit to bound the number of rows checked for orphaned data.

## trademinator:signal

Signature: `trademinator:signal {exchange} {symbol} {period} {--raw : Compute a raw, unfiltered Action proposal without advancing signal memory} {--recorded : Read the latest recorded Server observation without running inference} {--expiry-at= : Explain current expiry limits for a recorded decision in Unix milliseconds (period may be auto)}`

Description: Explain the recorded Server signal, or explicitly inspect a raw Action proposal

With signal memory enabled, the command reads the latest recorded observation by default. Otherwise, it computes a raw Action proposal. Use `--recorded` or `--raw` to choose explicitly. Outcome forecasts are informational. Check the JSON reasons to distinguish a supported HOLD from abstention. The command does not train models or place orders.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `--expiry-at` | Optional | Decision time in Unix milliseconds. Use `auto` for the period to inspect every matching journal entry, including earlier feed periods. |

```bash
php artisan trademinator:signal bitso 'ATOM/USD' 15m
php artisan trademinator:signal bitso 'ATOM/USD' auto --expiry-at=1798696800000
```

Expiry inspection reads the journal without running inference. Match the model ID and recorded period before comparing timestamps. The report recalculates expiry under the current CLI settings and under the defaults of two candles and 86,400 seconds. The earlier limit wins. The journal does not store the web process configuration in effect when it served a signal.

Implementation: [`PredictMarketIntelligence.php`](../app/Console/Commands/PredictMarketIntelligence.php).

## trademinator:dispatch-market-signals

Signature: `trademinator:dispatch-market-signals`

Description: Queue current signal recording once per actively subscribed market

Queue shared-market signal recording on `INTELLIGENCE_SIGNALS_QUEUE` (default `signals`) for active subscribed feeds with selected periods. `INTELLIGENCE_SIGNALS_CONNECTION` defaults to `redis-signals` when `QUEUE_CONNECTION=redis`, otherwise to the application's default connection. Requires dashboard signals and intelligence to be enabled and the selected signal connection to be persistent. One pending job per market remains unique until successful completion or terminal failure, including while it waits behind other signal work. The dispatcher skips successfully while the shared dispatch/recovery guard is held. Records observations; it does not send exchange orders or replace the training dispatcher.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:dispatch-market-signals
# Redis deployment: run a dedicated signal consumer using its own connection.
php -d memory_limit=512M artisan trademinator:queue-work redis-signals --queue=signals --slot=1 --stop-when-empty --max-time=50 --timeout=900 --memory=384 --tries=2
```

Implementation: [`DispatchMarketSignals.php`](../app/Console/Commands/DispatchMarketSignals.php).

## trademinator:commercial-acceptance

Signature: `trademinator:commercial-acceptance {--scenario= : Catalogue ID, S1 to S5 or stress (partial)} {--markets=31} {--days=2} {--client= : Path to the patched Client checkout} {--json}`

Description: Run isolated M6 acceptance with disposable SQLite, Redis and a loopback Client

Run manually in a dedicated test checkout with both repositories patched, Composer development dependencies installed, no cached configuration and no provider credentials. Supply the absolute Client checkout. The launcher refuses a persistent database, non-testing configuration and detected payment credentials. The parent uses in-memory SQLite. Child processes create private temporary SQLite files for interprocess tests, a password-protected loopback Redis instance and a local HTTP listener. Allow child processes and loopback sockets. Install `redis-server`, PHP Redis, PDO SQLite, PCNTL, DOM, cURL and BCMath.

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' \
  php artisan trademinator:commercial-acceptance --client=/absolute/path/to/client --json
```

Omit `--scenario` for the complete gate. The load test defaults to 31 markets and two days. Add `--markets=31 --days=90` for extended coverage. Limits are 1–100 markets and 1–365 days. These parameters affect only the load simulation. Fixed journeys retain their own fixtures.

Use `--scenario=S4` to replay a dispute, `--scenario=B11` for the competing renewers or `--scenario=stress` for the load test alone. An individual rule can run a whole supporting journey. A successful selection returns `partial` and `complete=false`. Release automation must require exit zero, `status=passed`, `complete=true` and 92 passed checks. Values in `checks` count supporting evidence. Skips, missing evidence and failing subprocesses fail the full gate. Save stdout with both source revisions and the PHP version. Temporary fixtures are removed on normal exit.

## trademinator:commercial-monitor

Signature: `trademinator:commercial-monitor`

Description: Run health checks and queue due commercial audits

Scheduled every minute. This command can enqueue financial recovery. Use the doctor for inspection. See [monitor intervals and escalation](COM9.md#monitoring-and-recovery).

## trademinator:commercial-consumption

Signature: `trademinator:commercial-consumption {--user= : Account UUID or email} {--hours=24} {--json}`

Description: Reconcile market-hour debits and all credit movements for an account in UTC

Read-only. Specify an account UUID or exact email and 1–8,760 hours. The report streams entries through the captured ledger sequence and totals movements, market hours and balances. Compare opening plus signed movements with closing and the wallet. Investigate a nonzero result before adjusting credits.

```bash
php artisan trademinator:commercial-consumption --user=USER_UUID --hours=24 --json
```

## trademinator:commercial-doctor

Signature: `trademinator:commercial-doctor {--user= : Email or UUID} {--hours= : Recent market hours} {--category= : financial, billing, ownership, payments, emergency or health} {--json : Print the result as JSON}`

Description: Check commercial schema, catalogue, accounts and reservations without changing data

Read-only. With no filters this checks schema, catalogue, account coverage, reservations and all diagnostic groups. A missing schema dependency prevents dependent queries. Select an exact email or UUID with `--user`. A user or category filter omits the global catalogue, account and reservation checks. The hours filter narrows recent term and outage checks. Financial reconstruction still requires the full ledger.

JSON includes `ok`, named `checks`, a severity `summary` and up to 500 detailed `findings`. Protect account identifiers and references. Errors and critical findings cause failure. Review warnings and unverifiable history separately even on exit zero.

```bash
php artisan trademinator:commercial-doctor --json
php artisan trademinator:commercial-doctor --user=USER_UUID --category=billing --hours=24
```

## trademinator:commercial-status

Signature: `trademinator:commercial-status {--user= : Account email or UUID} {--json : Print the result as JSON}`

Description: Inspect effective commercial access for one user without changing the account

Supply an exact email address or user UUID. Prefer a UUID to keep email addresses out of shell history. The report includes the effective plan and status, expiry, mode, market usage, onboarding allowance and reset, and permissions. In JSON, a null limit or remaining allowance means unlimited. If `account_initialized` is false the lookup leaves the missing commercial account untouched. Missing or unknown users return exit code 1. Neither diagnostic command contacts a payment provider.

```bash
php artisan trademinator:commercial-status --user=USER_UUID --json
```

Implementation: [`CommercialStatus.php`](../app/Console/Commands/CommercialStatus.php).

## trademinator:commercial-reconcile

Signature: `trademinator:commercial-reconcile {--scheduled : Check readiness every 10 minutes and delistings every 30 minutes}`

Description: Reconcile commercial expirations, complimentary grants and market reservations

The scheduler runs this command with `--scheduled` every ten minutes on one node with overlap prevention. It checks delistings every thirty minutes. It locks accounts individually, applies expired terms and scheduled grants, checks pending Action model readiness, sends due notices, and releases expired reservations. It never initiates a charge or places an order. The command changes live state and is safe to repeat for a completed transition. A nonzero exit reports account failures for investigation. It needs no additional cron entry.

## trademinator:commercial-renew-hours

Signature: `trademinator:commercial-renew-hours`

Description: Renew due market hours for active Client instances without charging missed hours

Process active market access whose paid hour has expired, for verified accounts that are not suspended. Renewal uses the current Client presence and commercial eligibility rules, spends available credits, and does not back-charge missed hours. The command reports purchased market hours and account failures; any account failure returns a nonzero exit code.

```bash
php artisan trademinator:commercial-renew-hours
```

Implementation: [`RenewCommercialMarketHours.php`](../app/Console/Commands/RenewCommercialMarketHours.php).

## trademinator:commercial-payments

Signature: `trademinator:commercial-payments`

Description: Queue provider confirmation, monthly purchases and scheduled payment retries

The scheduler runs this every minute. It queues checkout checks, due recurring purchases and retries on the `commercial` queue. A worker can initiate charges. The reported count measures queued checks. Verify payment outcomes separately.

Implementation: [`ProcessCommercialPayments.php`](../app/Console/Commands/ProcessCommercialPayments.php).

## trademinator:commercial-finance

Signature: `trademinator:commercial-finance {--full : Reconcile all historical purchases}`

Description: Queue provider money reconciliation and pending refunds on the commercial queue

The hourly run checks purchases from the last two days, unconfirmed purchases, active disputes and purchases for closed accounts. Both modes also queue outstanding refunds and provider scans. At 03:15 UTC the daily run uses `--full` to include all purchases.

A verified capture can credit a suspended account during reconciliation. The account remains suspended and recurring billing stays paused.

```bash
php artisan trademinator:commercial-finance
php artisan trademinator:commercial-finance --full
```

Implementation: [`ReconcileCommercialFinance.php`](../app/Console/Commands/ReconcileCommercialFinance.php).

## trademinator:commercial-cutover

Signature: `trademinator:commercial-cutover {--sandbox= : reset or preserve, separate from initial activation} {--user=* : Limit sandbox settlement to these user UUIDs} {--owner= : Configured owner UUID for audit} {--apply : Commit the displayed operation}`

Description: Preview or activate credit billing, or settle sandbox lots

Run without `--apply` to preview the operation. Applying requires `--owner=OWNER_UUID`. **Initial activation resets accounts to the free plan and removes legacy grants, payments and paid plans.** Review the preview before applying.

Settle sandbox credits separately after activation and after disabling sandbox providers. Use `--sandbox=reset` to remove remaining sandbox credits or `--sandbox=preserve` to convert them to owner grants. Repeat `--user=USER_UUID` to limit settlement. Omitting it selects all eligible users.

Both examples are previews.

```bash
php artisan trademinator:commercial-cutover
php artisan trademinator:commercial-cutover --sandbox=preserve --user=USER_UUID
```

Implementation: [`CommercialCutover.php`](../app/Console/Commands/CommercialCutover.php).

## trademinator:commercial-availability

Signature: `trademinator:commercial-availability`

Description: Sample Action intelligence availability and review completed paid hours

Every minute the scheduler samples availability and checks completed paid hours. A full hour with 60 unavailable samples for a single period qualifies for one compensation credit. Missing samples alone do not qualify.

Implementation: [`routes/console.php`](../routes/console.php).

## trademinator:commercial-purge

Signature: `trademinator:commercial-purge`

Description: Remove credentials and anonymize closed accounts due for deletion

The daily 04:00 UTC run processes closed accounts whose purge deadline has passed. It deletes exchange credentials, notifications and notice preferences, replaces profile identifiers and resets the password. **This operation has no preview and permanently removes data.**

Implementation: [`routes/console.php`](../routes/console.php).

## trademinator:commercial-monthly

Signature: `trademinator:commercial-monthly`

Description: Send monthly credit balances to opted-in users

On the first day of each month at 08:00 UTC, the scheduler sends the current credit balance to verified, unsuspended users who enabled monthly notices. A manual rerun can send duplicate notices.

Implementation: [`routes/console.php`](../routes/console.php).

## trademinator:queue-work

Signature: `trademinator:queue-work {connection? : The Redis queue connection} {--queue= : Comma-separated queue names} {--pool= : Distributed queue pool name} {--slot=1 : Worker slot on this host and queue pool} {--stop-when-empty : Stop when the ready queue is empty} {--max-time=50 : Stop between jobs after this many seconds} {--max-jobs=0 : Stop after this many jobs, or zero for no job-count limit} {--timeout=600 : Fallback job timeout; a job-specific timeout takes precedence} {--memory=384 : Worker recycle threshold in MiB} {--tries=3 : Fallback maximum attempts} {--sleep=3 : Idle poll interval in seconds}`

Description: Drain Redis work from cron with an owned worker slot and independent heartbeat

Launch a finite Laravel worker on the selected Redis queue connection. The supervisor owns a Redis slot identified by hostname, IP, queue pool and `--slot`, and reports its child's heartbeat independently of job progress. An occupied slot or active maintenance guard exits successfully without starting another child. Use distinct slots for deliberate parallel workers on one host; each machine can use slot `1`. All nodes need the same application version, database, Redis namespace/cache and private model/research storage. See [CRONTABS.md](CRONTABS.md#queue-and-cache-requirements) for the complete deployment configuration.

`--max-time` and `--timeout` must be positive. `--max-time=50` stops between jobs, allowing an active long job to finish. Job-specific timeouts and algorithm budgets retain precedence over the fallback timeout. The child inherits the parent's PHP configuration and hard memory limit; `--memory` controls recycling between jobs. Normal SIGTERM requests a graceful stop. Lost ownership prevents further claims and training publication at the next checkpoint; it does not cancel or automatically requeue the current job.

```bash
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=features --slot=1 --stop-when-empty --max-time=50 --timeout=600 --memory=384 --tries=3
```

Ready learning jobs are ordered by their current count of distinct active subscribers, with older work promoted to prevent starvation. Suspended users are excluded. Delays, retries and dependency readiness remain eligibility gates. Waiting age survives retries and dependent continuations. `QUEUE_PRIORITY_ENABLED=false` restores native FIFO ordering while preserving manual Owner overrides. The default age-promotion thresholds are 120 seconds for features/signals, 1,800 for history, 3,600 for intelligence/default work, and 7,200 for tournaments; these are promotion thresholds rather than completion guarantees. Due live feeds also use subscriber demand, exchange rotation and a 300-second age threshold. Configure the corresponding `QUEUE_*_MAX_WAIT` and `OHLCV_MAX_WAIT_SECONDS` values in `.env`.

In Owner → Queue backlog, open a Redis queue to inspect ready, delayed and reserved jobs. Ready jobs support Up, Down, Top, Bottom and restoration of automatic order. Pending cancellation requires password confirmation and atomically fails if a worker already claimed the job. Reserved jobs are read-only. Cancelling a chained job prevents its remaining chain from dispatching. Unsupported job types, batches, archive parts and legacy unique jobs without a verifiable lock owner remain inspectable but require their own coordinated cleanup. Cancellation removes one invocation; recurring subscriptions remain active.

Implementation: [`ManagedQueueWork.php`](../app/Console/Commands/ManagedQueueWork.php).

## trademinator:queue-child

Signature: `trademinator:queue-child {connection} {--queue=} {--stop-when-empty} {--max-time=50} {--max-jobs=0} {--timeout=600} {--memory=384} {--tries=3} {--sleep=3}`

Description: Internal child process for a supervised queue worker

Internal, hidden command launched only by `trademinator:queue-work`. It requires the supervisor's ephemeral identity handoff and verifies parent/slot ownership before consuming work. Do not add this command directly to cron; use the managed launcher above.

Implementation: [`ManagedQueueChild.php`](../app/Console/Commands/ManagedQueueChild.php).

## trademinator:recover-signal-queue

Signature: `trademinator:recover-signal-queue {--apply : Apply the backed-up recovery while affected workers on every host are stopped} {--workers-stopped : Confirm that workers with lost contact have been stopped on every host}`

Description: Inspect or recover the legacy Redis signal backlog without discarding training work

Without `--apply`, inspect the configured intelligence and signals queues and report the proposed recovery counts without changing queued work, cache locks or database state. The command examines waiting, delayed and reserved payloads. It requires distinct queue names, Redis for both queue connections and the default cache lock store, and the exact same non-cluster Redis connection for queues and cache locks. Redis serialization and compression must be disabled.

`--apply` requires **all affected intelligence and signals workers on every host to be stopped**. Stop those consumers and prevent their restart until recovery finishes. The command holds a shared maintenance guard, checks registered workers across hosts, and retains the legacy local guards `storage/framework/trademinator-intelligence-queue.lock` and `storage/framework/trademinator-signals-queue.lock` plus the signal-dispatch guard. A live slot always blocks recovery. Lost or missing worker contact requires `--workers-stopped` after verifying that the processes have actually exited; a stale heartbeat is insufficient evidence. Unmanaged workers must also be stopped. Apply the current code and migrations before recovery, using `config:clear` / `config:cache` rather than `optimize:clear` or `cache:clear`, which can erase pending-job uniqueness locks.

Before mutation, apply mode persists a private JSONL backup under `storage/app/private/signal-queue-recovery/` and prints its path. It coalesces legacy signal payloads into fresh unique jobs for eligible active markets, removes only superseded backfill jobs, refreshes retained training timeouts and requeues stopped training reservations. Current training work, unrelated queued jobs, candles, models and immutable signal history are preserved. Recovery queues observations; it does not execute predictions or reconstruct historical trade decisions.

| Option | Default | Effect |
| --- | --- | --- |
| `--apply` | Off; dry run | Back up and apply the validated recovery after affected consumers on every host are stopped. |
| `--workers-stopped` | Off | Explicitly confirm exit of workers whose contact was lost; never bypasses a live slot lease. |

```bash
php artisan trademinator:recover-signal-queue
# After stopping affected consumers on every host and reviewing the dry run:
php artisan trademinator:recover-signal-queue --apply
# If old worker contact was lost, only after independently confirming process exit:
php artisan trademinator:recover-signal-queue --apply --workers-stopped
```

If inspection or ownership checks fail, review the message and rerun the dry run before applying. Redis and database updates are separate stores; after an interrupted or uncertain apply, retain the printed backup and rerun inspection to reconcile current state. Resume the separate intelligence and signals cron consumers only after recovery succeeds. See [CRONTABS.md](CRONTABS.md#m42-dashboard-recording-and-discovery) for their connection, timeout and lock paths.

Implementation: [`RecoverSignalQueue.php`](../app/Console/Commands/RecoverSignalQueue.php).

## trademinator:recover-label-queue

Signature: `trademinator:recover-label-queue {exchange : Exchange class, for example binance} {symbol : Exact market symbol, for example XRP/USDC} {period : Candle period, for example 1m} {--apply : Back up, refresh label timeouts, and requeue stopped reservations} {--workers-stopped : Confirm ALL intelligence workers, including unmanaged workers, are stopped on EVERY host}`

Description: Inspect or recover auto-label jobs for one market without discarding queued work

Without options, report matching waiting, delayed and reserved label jobs without changing them. Match the exact exchange, symbol and candle period. Recovery requires the managed Redis intelligence queue and worker registry on the same non-cluster Redis connection, with Redis serialization and compression disabled. Inspection is bounded to 20000 queue payloads.

Apply the patch on every worker host. Before using `--apply --workers-stopped`, stop all intelligence workers, including unmanaged workers, on every host and prevent cron or supervisors from restarting them. The command acquires the shared maintenance guard and local legacy guard and checks registered workers. A live worker slot blocks recovery even when `--workers-stopped` is supplied.

Apply mode writes a private JSONL backup under `storage/app/private/label-queue-recovery/` before atomically updating matching payloads. It refreshes serialized label timeouts and checkpoint continuation settings, preserves attempt counts as evidence, and removes the attempt-count limit so cooperative releases can continue. Genuine exceptions remain limited to three; a hard timeout no longer forces immediate terminal failure. Legacy jobs without a cutoff freeze it at their queue creation timestamp. It requeues matching stopped reservations, preserves delayed job schedules, and retains IDs, cutoffs, dispatch-lock ownership and unrelated work. A queue change during inspection aborts the update. Repeating a completed recovery without intervening queue activity makes no further changes.

```bash
php -d memory_limit=512M artisan trademinator:recover-label-queue binance 'XRP/USDC' 1m
# After reviewing the report and stopping intelligence workers on every host:
php -d memory_limit=512M artisan trademinator:recover-label-queue binance 'XRP/USDC' 1m --apply --workers-stopped
```

After recovery succeeds, restart the intelligence workers with the patched code. The command does not run training or move the current model head. Newly reserved jobs with an explicit positive timeout receive that timeout plus 300 seconds, rather than the aggregate training reservation. Existing reservations for other markets remain unchanged; inspect and recover those markets separately if required.

Implementation: [`RecoverLabelQueue.php`](../app/Console/Commands/RecoverLabelQueue.php).

## trademinator:model-info

Signature: `trademinator:model-info {model} {--validation-summary : Show current Action eligibility and saved validation without reading private KNN sidecars}`

Description: Verify an intelligence artifact or inspect its persisted validation summary

Default mode verifies the model artifact and KNN sidecars, then prints its saved report. The optional summary mode reads **only the persisted database report**, without loading large model sidecars; it separates Outcome/Action, algorithmic/human, HOLD/abstention counts and validation gates. Both modes are read-only.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `model` | Required | Existing model UUID from a build/report; replace `MODEL_UUID`, not a filesystem path. |
| `--validation-summary` | Off | Compact, DB-only validation report; does not verify model sidecar checksums. |

```bash
php artisan trademinator:model-info MODEL_UUID
php artisan trademinator:model-info MODEL_UUID --validation-summary
```

Implementation: [`InspectIntelligenceModel.php`](../app/Console/Commands/InspectIntelligenceModel.php).

## trademinator:compact-model

Signature: `trademinator:compact-model {exchange} {symbol} {period}`

Description: Convert the active intelligence model to streamed, low-memory knowledge without retraining

Convert a previously trained, active v2 model to the v3 format without rerunning training or changing KNN labels, parameters, weights, or validation. Streams automatic knowledge into a new `.knowledge.jsonl` file and writes Human Outcome/Action knowledge to separate verified files. The previous model remains on disk and in the database for rollback. The newly published model gets a new UUID; its training generation key is deliberately not duplicated. Does not place orders, ingest candles or change model expiry. Requires read/write access to the private intelligence artifact directory and database. Not scheduled.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Exchange ID, for example `bitso`. |
| `symbol` | Required | Exact pair, for example `'ATOM/USD'`. |
| `period` | Required | Existing active model period, for example `15m`. |

```bash
# A pre-v3 artifact can still need a larger one-time PHP memory allowance.
php -d memory_limit=512M artisan trademinator:compact-model bitso 'ATOM/USD' 15m
php artisan trademinator:signal bitso 'ATOM/USD' 15m
```

Re-running on an already compact v3 model is a no-op. Models older than v2 must be rebuilt rather than compacted. During conversion, the old model is checksummed and the new model is written with separate SHA-256 digests; conversion fails instead of promoting damaged data. Predictions remain subject to the configured memory limit if other components (such as pattern models) are large. For pre-v3 models, run compaction under a suitable PHP CLI memory limit first.

Implementation: [`CompactIntelligenceModel.php`](../app/Console/Commands/CompactIntelligenceModel.php).

## trademinator:analyze-validation-gates

Signature: `trademinator:analyze-validation-gates {--directional=5,20,30,50,75,100 : Comma-separated candidate minimum directional counts} {--precision=0.55,0.60,0.65 : Comma-separated candidate absolute semantic precision floors} {--baseline-lift=0.10 : Required Wilson lower-bound lift over the observed Action holdout prediction-mix baseline} {--wilson-floor=0.50 : Absolute Wilson 95% lower-bound floor} {--all-models : Include historical models instead of current heads only} {--limit=500 : Maximum models when --all-models is used} {--json : Print the complete report as JSON}`

Description: Read-only Action KNN holdout calibration; never uses Outcome confusion

Analyze **independent algorithmic Action KNN holdouts only**. This command reads persisted database reports without loading entire research datasets or model sidecars. Models predating Phase 2 Action validation are skipped explicitly. Natural HOLD and abstention counts remain separate; no minimum directional coverage quota is imposed. Neither readiness nor training data is changed.

The Phase 2 prediction-mix baseline comes from **observed finalized Action holdout class frequencies**, not training priors. This candidate grid is exploratory: selecting thresholds based on an already observed final holdout requires fresh unseen chronological data for subsequent validation. Ratios below are fractions, not percentages.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--directional` | `5,20,30,50,75,100` | Comma-separated positive integer candidate minimum directional prediction counts. |
| `--precision` | `0.55,0.60,0.65` | Comma-separated candidate semantic precision floors; each 0–1. |
| `--baseline-lift` | 0.10 | Required Wilson lower-bound lift above the observed Action holdout prediction-mix baseline; 0–1. |
| `--wilson-floor` | 0.50 | Absolute Wilson 95% lower confidence-bound floor; 0–1. |
| `--all-models` | Off | Analyze historical models instead of current heads only. |
| `--limit` | 500 | Maximum historical models when `--all-models` is used; integer 1–5000. |
| `--json` | Off | Print the full report as JSON instead of tables. |

```bash
php artisan trademinator:analyze-validation-gates
php artisan trademinator:analyze-validation-gates --directional=5,20,50 --precision=0.55,0.60 --json
php artisan trademinator:analyze-validation-gates --all-models --limit=100 --json
```

Implementation: [`AnalyzeValidationGates.php`](../app/Console/Commands/AnalyzeValidationGates.php).

## trademinator:human-candle-audit

Signature: `trademinator:human-candle-audit {exchange} {symbol} {period} {--dataset= : Current-version target dataset; defaults to the published model dataset} {--timeout=300 : Eligibility inspection budget in seconds, without KNN validation}`

Description: Read-only audit of recorded human candles, current-feature reuse and exclusion reasons

Inspect Human Action Training eligibility using the **same loader as model training**, without creating a dataset, changing annotations, publishing a model, or running KNN tuning/holdout validation. Run as the application account so private dataset files are readable. The canonical history reader may populate its ordinary cache; authenticated source artifacts are never rewritten.

Each original annotation is checked against its checksum-verified frozen dataset. A feature-version or schema change alone no longer discards a provenance-bearing annotation: the loader verifies the reviewed OHLCV chart and projects the action onto the current technical feature vector at the same decision time. Changed, inserted or missing chart candles, unavailable evidence, missing current inputs, unauthorized reviewers and inconsistent source snapshots remain exclusions. Corrupt artifacts fail the audit rather than being silently skipped. Source-less legacy research records retain their same-version behavior but cannot cross feature versions or gain missing inputs.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Exact CCXT exchange ID, such as `bitso`. |
| `symbol` | Required | Exact exchange symbol, such as `'ATOM/USD'`. |
| `period` | Required | Exact candle period, such as `15m`. |
| `--dataset` | Published model's dataset | Current-feature-version target dataset UUID for this market. Its technical key subset and as-of cutoff define this audit; an old-version annotation source is not a target dataset. |
| `--timeout` | 300 | Positive integer inspection budget, at most 3,600 seconds. This only controls the audit, not model-training deadlines. |

```bash
php -d memory_limit=512M artisan trademinator:human-candle-audit bitso 'ATOM/USD' 15m
php -d memory_limit=512M artisan trademinator:human-candle-audit bitso 'ATOM/USD' 15m --dataset=DATASET_UUID --timeout=600
```

The JSON separates `recorded_labels`, `recorded_distinct_candles`, sequential `prefiltered_snapshots`, per-reason `excluded` snapshots, duplicate eligible snapshots, projected candles and final `samples`/class counts. Snapshot counts and distinct-candle counts are different units. `validation_performed: false` is deliberate: enough eligible annotations do not guarantee validation. To retrain after a satisfactory audit, use the normal `knn-build` command with the intended schema, for example `--schema=full`; no SQL relabeling or migration is needed. See [HUMAN-CANDLE-REUSE.md](HUMAN-CANDLE-REUSE.md) for deployment and verification.

Implementation: [`AuditHumanCandleTraining.php`](../app/Console/Commands/AuditHumanCandleTraining.php).

## trademinator:human-training-export

Signature: `trademinator:human-training-export {path : New private JSONL output file}`

Description: Export versioned human training snapshots and reviews without account secrets

Export verified human-training snapshots, submitted trend reviews and saved candle labels to versioned JSONL with a checksum. Runs immediately. Includes trainer UUIDs, not account secrets; keep the file private. It does not generate missing labels or train a model. The parent directory must already exist and the output filename must be new; the file is created with restrictive permissions.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `path` | Required | New output file in an existing writable private directory; existing files are rejected. |

```bash
mkdir -p storage/app/private/exports
php artisan trademinator:human-training-export storage/app/private/exports/human-training-2026-10-05.jsonl
```

Implementation: [`ExportHumanTraining.php`](../app/Console/Commands/ExportHumanTraining.php).

## trademinator:archive-tickers

Signature: `trademinator:archive-tickers {exchange} {symbol} {period} {month : YYYY-MM} {--dry-run}`

Description: Export one immutable monthly ticker shard to verified cold storage without pruning hot rows.

Export one market/month to compressed JSONL plus a manifest, verify it and update the archive catalog. Requires enabled archiving and writable archive storage. **Does not delete hot database rows or free their database space.** Choose a completed historical month for normal archival. Returned paths are relative to `ARCHIVE_PATH`.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `exchange` | Required | Configured CCXT exchange ID, for example `bitso` or `kraken`; not an exchange UUID. |
| `symbol` | Required | Exact exchange pair, for example `ATOM/USD`. Preserve its case and quote it in the shell. |
| `period` | Required | Supported candle timeframe, for example `15m` or `1h`. `1m` and `1M` are different. |
| `month` | Required | UTC calendar month in `YYYY-MM` format. |
| `--dry-run` | Off | Report row count and intended paths without writing an archive. |

```bash
php artisan trademinator:archive-tickers bitso 'ATOM/USD' 15m 2026-08 --dry-run
php artisan trademinator:archive-tickers bitso 'ATOM/USD' 15m 2026-08
```

Implementation: [`ArchiveTickers.php`](../app/Console/Commands/ArchiveTickers.php).

## trademinator:archive-eligible-tickers

Signature: `trademinator:archive-eligible-tickers {--dry-run}`

Description: Export and verify complete ticker months older than the configured hot-retention boundary; never prunes rows.

Process complete eligible historical months across stored markets immediately. Uses `ARCHIVE_AFTER_DAYS` (default 90; minimum 32), rounded to a month boundary. Requires enabled archiving. Reports shard/failure counts; failures make the command fail. **Pruning remains disabled.**

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--dry-run` | Off | Count eligible rows/shards without writing archive files. |

```bash
php artisan trademinator:archive-eligible-tickers --dry-run
php artisan trademinator:archive-eligible-tickers
```

Implementation: [`ArchiveEligibleTickers.php`](../app/Console/Commands/ArchiveEligibleTickers.php).

## trademinator:archive-verify

Signature: `trademinator:archive-verify {manifest? : Relative manifest path}`

Description: Verify one or all archive shards, including checksum, row count and boundary keys.

Verify the compressed data checksum/size, row count and boundary keys. With no path, scan all manifests. Does not restore candles, but **does update verification metadata and the archive catalog**; it is not strictly read-only. Use the real manifest path returned by `archive-tickers`.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `manifest` | All manifests | Optional manifest path relative to `ARCHIVE_PATH`; symbols in archive paths are URL-encoded. |

```bash
php artisan trademinator:archive-verify
php artisan trademinator:archive-verify 'tickers/bitso/ATOM%2FUSD/15m/2026-08.manifest.json'
```

Implementation: [`VerifyArchives.php`](../app/Console/Commands/VerifyArchives.php).

## trademinator:archive-restore

Signature: `trademinator:archive-restore {manifest : Relative manifest path} {--from= : Inclusive millisecond timestamp} {--to= : Inclusive millisecond timestamp} {--validate-only}`

Description: Validate or restore one verified archive shard into hot storage without overwriting conflicts.

Verify one archive and restore missing rows to hot storage, optionally restricted to an interval. Conflicting existing data is not silently overwritten. **Run validation first and back up the target database before restoration.** Verification can update archive metadata even in validation-only mode. Bounds must be numeric Unix **milliseconds**, not seconds, ISO dates or relative dates.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `manifest` | Required | Existing manifest path relative to `ARCHIVE_PATH`; use the path returned when archiving. |
| `--from` | No lower bound | Inclusive candle timestamp in Unix milliseconds. |
| `--to` | No upper bound | Inclusive candle timestamp in Unix milliseconds. |
| `--validate-only` | Off | Verify and check without inserting restored ticker rows. |

```bash
php artisan trademinator:archive-restore 'tickers/bitso/ATOM%2FUSD/15m/2026-08.manifest.json' --validate-only
php artisan trademinator:archive-restore 'tickers/bitso/ATOM%2FUSD/15m/2026-08.manifest.json'
```

Implementation: [`RestoreArchive.php`](../app/Console/Commands/RestoreArchive.php).

## trademinator:archive-rebuild-catalog

Signature: `trademinator:archive-rebuild-catalog`

Description: Rebuild the active archive catalog by scanning and verifying filesystem manifests.

Reconstruct the active archive catalog from filesystem manifests, verifying shards as it goes. Updates catalog/verification metadata; it neither fetches exchange data nor restores candles into the hot ticker table. Useful after recovering archive files or catalog state.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:archive-rebuild-catalog
```

Implementation: [`RebuildArchiveCatalog.php`](../app/Console/Commands/RebuildArchiveCatalog.php).

## trademinator:portable-export

Signature: `trademinator:portable-export {path} {--dataset=* : Logical datasets; currently tickers}`

Description: Create a database-independent gzip JSONL export. Secrets are excluded.

Write a **single gzip JSONL file** immediately from hot database tickers and print its checksum/size/row counts. This CLI command is distinct from the owner page's multipart export workflow. It is not a full application backup: accounts, credentials, models and cold-only archive rows are not included.

Use a new private output path: publishing the export can replace an existing file at that path. Missing parent directories are created.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `path` | Required | Destination gzip JSONL filename; absolute or relative to the current working directory. |
| `--dataset` | `tickers` | Repeatable option, but currently only the logical dataset `tickers` is supported. Not a research dataset UUID. |

```bash
php artisan trademinator:portable-export storage/app/private/exports/tickers-2026-10-05.jsonl.gz --dataset=tickers
```

Implementation: [`PortableExport.php`](../app/Console/Commands/PortableExport.php).

## trademinator:portable-import

Signature: `trademinator:portable-import {path} {--validate-only}`

Description: Validate or import a portable gzip JSONL package without silently overwriting conflicts.

Validate or import a compatible single-file CLI portable package immediately. Identical existing candles are skipped; conflicting rows fail instead of being overwritten. This is not the multipart owner-upload interface. **Validate first and back up the target database**; do not treat an import as an all-or-nothing database replacement.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `path` | Required | Existing compatible gzip JSONL package file. |
| `--validate-only` | Off | Read/check the package and existing-data conflicts without inserting rows. |

```bash
php artisan trademinator:portable-import storage/app/private/exports/tickers-2026-10-05.jsonl.gz --validate-only
php artisan trademinator:portable-import storage/app/private/exports/tickers-2026-10-05.jsonl.gz
```

Implementation: [`PortableImport.php`](../app/Console/Commands/PortableImport.php).

## trademinator:prune-portable-archives

Signature: `trademinator:prune-portable-archives`

Description: Delete expired temporary multipart portable archive transfers and files

Delete expired **staged multipart** import/export directories under `ARCHIVE_PORTABLE_PATH` and their `portable_archive_transfers` metadata (including related part metadata). Expiration is controlled by `ARCHIVE_PORTABLE_RETENTION_HOURS` (default 24). Deletion is immediate; this command does **not** delete permanent cold-history archives or hot ticker rows. The scan is performed in bounded batches, and the command reports how many transfers were pruned.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:prune-portable-archives
```

Scheduled daily at 04:40 (application timezone), on one server with an overlap lock and background execution. No archive queue worker is required for this cleanup.

Implementation: [`PrunePortableArchives.php`](../app/Console/Commands/PrunePortableArchives.php).

## trademinator:mailgun-check

Signature: `trademinator:mailgun-check {--to= : Send a test email to this address after validating configuration}`

Description: Check Mailgun settings and optionally send a test message

Check the Mailgun mailer, domain, secret, endpoint and sender configuration. Without `--to`, no email is sent and live delivery is not tested. With `--to`, submit a real test message immediately. Success means Mailgun submission, not confirmed inbox delivery.

| Parameter | Default / requirement | Explanation |
| --- | --- | --- |
| `--to` | Unset; no email | Valid recipient address for a real test message after configuration checks succeed. |

```bash
php artisan trademinator:mailgun-check
php artisan trademinator:mailgun-check --to=you@example.com
```

Implementation: [`CheckMailgun.php`](../app/Console/Commands/CheckMailgun.php).

## trademinator:prune-access-statistics

Signature: `trademinator:prune-access-statistics`

Description: Delete access statistics older than the configured retention period

Delete expired access aggregates and daily visitor hashes in bounded batches. Retention comes from `ACCESS_STATISTICS_RETENTION_DAYS` (default 90); keep today and the preceding N−1 UTC dates. **Deletion is immediate**, but does not remove users, subscriptions, candles, models or OS logs. There is no command-specific dry-run option.

Parameters: none beyond standard Artisan options.

```bash
php artisan trademinator:prune-access-statistics
```

Implementation: [`PruneAccessStatistics.php`](../app/Console/Commands/PruneAccessStatistics.php).

## Other repository commands

### inspire

Print the framework's inspirational quote. This local closure is registered in `routes/console.php`; it has no command-specific arguments/options and performs no market operation.

```bash
php artisan inspire
```

### Offline exchange metadata

Invocation: `php scripts/build-exchange-metadata.php [--runtime|EXCHANGE_ID]`

Requires installed Composer dependencies, CLI PHP/process creation, and writable metadata/lock directories. Runs offline without booting Laravel or connecting to the database/exchanges. Supply at most one argument; this is not an Artisan command.

| Argument | Effect |
| --- | --- |
| None | Rebuild the release bundle `resources/data/ccxt-exchanges.json`. |
| `--runtime` | Rebuild the local runtime bundle `storage/app/private/ccxt-exchanges.json`. |
| `EXCHANGE_ID` | Inspect one installed adapter and print JSON; internal inspection mode, not approval of the adapter. |

```bash
php scripts/build-exchange-metadata.php
php scripts/build-exchange-metadata.php --runtime
php scripts/build-exchange-metadata.php kraken
```

Changed/unreviewed adapters still require review. To refresh metadata **and** reconcile missing database entries, use `trademinator:refresh-exchanges`.

## Scheduler and workers

The scheduler and workers are different processes. `schedule:run` dispatches due scheduled work; it does not drain every queue. Scheduling source is [`routes/console.php`](../routes/console.php); installation-specific cron/flock details belong in [CRONTABS.md](CRONTABS.md).

| Command | Purpose / parameters | Simple example |
| --- | --- | --- |
| `schedule:list` | Show the application schedule; no project-specific parameters. | `php artisan schedule:list` |
| `schedule:run` | Run currently due scheduled tasks once. | `php artisan schedule:run` |
| `queue:work [connection]` | Process the selected connection (omit for configured default) and named queues. See options below. | See worker examples below. |
| `queue:failed` | List stored failed jobs; not the pending queue backlog. | `php artisan queue:failed` |
| `queue:retry ID` | Requeue the selected failed-job ID/UUID after fixing the cause. `all` retries all stored failures. | `php artisan queue:retry FAILED_JOB_ID` |
| `queue:forget ID` | Permanently remove one stored failure record; does not undo work already performed. | `php artisan queue:forget FAILED_JOB_ID` |
| `queue:restart` | Request graceful worker restart after the current job; not a force kill. | `php artisan queue:restart` |

Use the identifier printed by `queue:failed`, not a model/dataset UUID. Avoid bulk retry/deletion until the cause is understood. There is no project CLI `queue-backlog` command; the owner page provides queue-backlog inspection and failed-job controls.

### Worker parameters

| Option / setting | Meaning |
| --- | --- |
| `--queue=NAME[,NAME...]` | Queue names to drain, in priority order. Names are not connection/backend names. Match the configured names. |
| `--slot=NAME` | Managed worker slot within this host and queue pool. Different slots permit deliberate parallelism. |
| `--stop-when-empty` | Exit when there is no immediately available work; delayed/released/continued jobs may require a later pass. |
| `--max-time=50` | Recycle the worker after the duration, checked between jobs; not a 50-second deadline for each job. |
| `--timeout=SECONDS` | Worker per-job timeout. A job's own timeout can override it. It does not replace cooperative time limits inside feature/model code. |
| `--memory=MB` | Worker memory-recycling threshold checked between jobs. |
| `php -d memory_limit=512M` | PHP's separate hard in-process memory ceiling. This setting precedes `artisan`. |
| `--tries=N` | Worker attempt limit, subject to job-specific retry policy. |

These examples drain the managed Redis queues without starting a permanent daemon. Run only the workers assigned to that host and replace customized queue names. Resource values are starting settings, not capacity guarantees.

```bash
# Live feeds and manually queued candle pages.
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=default --slot=1 --stop-when-empty --max-time=50 --timeout=600 --memory=384 --tries=5

# M2 feature jobs have their own queue; do not omit it.
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=features --slot=1 --stop-when-empty --max-time=50 --timeout=600 --memory=384 --tries=3

# Older-history collection and missing-candle repair.
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=history --slot=1 --stop-when-empty --max-time=50 --timeout=120 --memory=384 --tries=1

# Model builds and backfill rebuild stages; each job carries its calculated timeout.
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=intelligence --slot=1 --stop-when-empty --max-time=50 --timeout=2400 --memory=384 --tries=3

# Signal recording has a separate worker; this example selects its Redis connection.
php -d memory_limit=512M artisan trademinator:queue-work redis-signals --queue=signals --slot=1 --stop-when-empty --max-time=50 --timeout=900 --memory=384 --tries=2
```

`FEATURES_QUEUE`, `HISTORY_BACKFILL_QUEUE`, `INTELLIGENCE_QUEUE` and `INTELLIGENCE_SIGNALS_QUEUE` can override the names. Match the signal worker's positional connection to `INTELLIGENCE_SIGNALS_CONNECTION`; `redis-signals` uses a separate reservation budget even though its storage is shared with the training queue. A scheduler success or an empty database `jobs` table does not prove Redis/other backend queues are empty. Use the actual configured connection and owner monitoring.

Keep queue reservation/retry timing longer than the longest job timeout on that connection. The default **Per algorithm run** is **1800 seconds per algorithm and parameter run**. Training jobs carry a calculated whole-build timeout covering every enabled run plus dataset construction and cleanup. This overrides the worker timeout fallback. Database/Redis/Beanstalkd reservation settings enforce at least **job timeout + 300 seconds**; larger configured values are preserved. Training locks use renewable leases covering a single stage, rather than the whole-build reservation. The dedicated `redis-signals` connection uses **1200 seconds** for its **900-second** job timeout. Configure SQS visibility separately when used. Multiple scheduler nodes need a shared lock-capable cache. Queued feature continuations require subsequent worker passes; increasing only `--timeout` does not remove internal replay limits.

## Common workflows

### Inspect and repair a candle gap

```bash
php artisan trademinator:candle-gaps --exchange=bitso --symbol='ATOM/USD' --period=15m
# Run the exact sync-ohlcv command printed for the hole. Example only:
php artisan trademinator:sync-ohlcv bitso 'ATOM/USD' 15m --from='2024-02-28T20:45:00Z' --to='2024-02-28T21:15:00Z' --repair-gaps
php artisan trademinator:candle-gaps --exchange=bitso --symbol='ATOM/USD' --period=15m
```

For an isolated missing candle, keep the suggested one-candle padding before/after it; do not set the initial `--from` and `--to` to the same value.

### Inspect backfill and rebuild progress

```bash
php artisan trademinator:backfill-ohlcv --exchange=bitso --symbol='ATOM/USD' --period=15m --status
php artisan queue:failed
```

Read `status`, `reason`, `last_error`, `next_attempt_at`, `history_revision`, `trained_revision`, `build_stage`, `build_revision` and `build_error`. Matching history/trained revisions mean the recorded history generation was included in a completed rebuild; they do **not** prove model validation or sufficient human labels. Resume only after reviewing why a cursor paused.

### M4 intelligence workflow and upgrade

For one market with existing candles, rebuild features before the model, then inspect its signal. These commands run sequentially, not in parallel:

```bash
php artisan trademinator:build-features bitso 'ATOM/USD' 15m
php -d memory_limit=512M artisan trademinator:knn-build bitso 'ATOM/USD' 15m --schema=core
php artisan trademinator:signal bitso 'ATOM/USD' 15m
```

For routine bulk work on active subscriptions:

```bash
php artisan trademinator:dispatch-market-features
# Drain features and confirm catch-up before relying on new inputs.
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=features --slot=1 --stop-when-empty --max-time=50 --timeout=600 --memory=384 --tries=3
php artisan trademinator:dispatch-market-intelligence
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=intelligence --slot=1 --stop-when-empty --max-time=50 --timeout=2400 --memory=384 --tries=3
```

A single bounded worker pass may not finish all continuations. The weekly dispatcher does not force already completed weekly generations to rebuild and has no `--schema` argument; queued builds use configured intelligence settings. Direct `knn-build --schema=full` is a one-market operation.

### Choosing a feature schema

| Schema | Use / prerequisite |
| --- | --- |
| `core` | Technical inputs without the long elapsed-return features; CLI default for dataset/model builds. Still needs closed history and indicator warm-up. |
| `technical` | Adds longer elapsed returns; needs enough historical span. |
| `full` | Technical inputs plus genuinely observed CoinGecko context; missing historical context can exclude rows. |
| `custom` | Research dataset builds only: provide an ordered `--features` list of known keys. |

Fetching today's CoinGecko data cannot reconstruct yesterday's context. Do not apply a current snapshot to historical candles merely to make `full` pass.

### Reading intelligence readiness

A finished build is not the same as a validated model. Read the reported status, validation evidence, freshness and abstention reasons. `INTELLIGENCE_MAX_MODEL_AGE_DAYS` sets the refresh threshold. Scheduled `trademinator:dispatch-market-intelligence --expired` runs queue relearning while the active model keeps serving. Historical backfill can supply months of 4h candles immediately; source availability, completed labels and validation determine readiness. An insufficient-human-label reason requires eligible submitted candle labels; collecting more automatic candles alone does not create them. Unsubmitted browser labels are not training rows.

`optional budget exhausted` identifies an optional training-stage budget limit, not a missing-candle count. Gap repair, more labels and more execution time address different causes. Each optional learner or Human Training policy receives a fresh **Per algorithm run** allowance. Intelligence jobs derive their hard timeout from all enabled algorithm and parameter runs, dataset construction, and cleanup time. See [worker budgets and logging](CRONTABS.md#m4-intelligence-workers). Explicit command success does not override any validation gate.

### Where the KNN inputs are prepared

The feature builder combines stored technical/context features in `market_features`. Dataset builders freeze ordered vectors and separate labels; model builds consume compatible frozen knowledge and publish reports/artifacts. `build-features`, `build-dataset`, and `knn-build` are different stages, not interchangeable aliases. Preserve the private research/intelligence files together with their database records.

## Deployment and documentation checks

Run only the steps appropriate to your deployment; these are supporting Laravel/Composer commands, not new Trademinator commands.

| Command | Purpose / parameter explanation | Example |
| --- | --- | --- |
| `composer install` | Install locked dependencies, including the required `ext-pcntl` platform check; `--no-dev` excludes development dependencies, `--prefer-dist` prefers distributions, `--optimize-autoloader` optimizes autoloading. | `composer install --no-dev --prefer-dist --optimize-autoloader` |
| `migrate --force` | Apply pending migrations; `--force` bypasses Laravel's production confirmation, not a data-safety check. | `php artisan migrate --force` |
| `optimize:clear` | Clear optimization and application caches, including pending-job uniqueness locks. Use targeted `config:clear` / `config:cache` during signal-queue rollout instead. | `php artisan optimize:clear` |
| `config:clear` | Remove only cached configuration before rebuilding it; preserves queue uniqueness and recovery locks in application cache. | `php artisan config:clear` |
| `config:cache` | Rebuild cached configuration after `.env` changes. | `php artisan config:cache` |
| `view:cache` | Precompile Blade views. | `php artisan view:cache` |
| `test --compact PATH` | Run the named test file with compact output; requires development/test dependencies and an isolated test configuration. | `php artisan test --compact tests/Feature/TrademinatorCliDocumentationTest.php` |

Preserve production `.env`, `APP_KEY`, database and private storage. Do not use `migrate:fresh` as an upgrade/recovery command. Restart long-lived workers after code/configuration changes; cron-drained workers load the updated application on their next invocation.

## Owner administration, syslog and local GeoIP

Retained operational notes for existing links from cron/deployment documentation. `OWNER_UUID` is an existing account's `users.user_id`, not an API key or a replacement for normal sign-in/email verification. Owner configuration belongs in the environment, not request parameters. Keep `TRUSTED_PROXIES` restricted to actual trusted proxy addresses; do not use an unrestricted wildcard on a public server.

After changing environment settings, rebuild configuration. For structured action logs, enable `ACTION_SYSLOG_ENABLED` and use `ACTION_SYSLOG_IDENT` (default `trademinator`):

```bash
php artisan config:cache
journalctl -t trademinator --since '1 hour ago' -o cat
journalctl -t trademinator -f -o cat
```

These are operating-system `journalctl` commands: `-t` selects the syslog identifier, `--since` limits history, `-f` follows new entries, and `-o cat` prints message bodies. They require a working local syslog/journald setup; normal Laravel logs remain relevant for detailed failures.

### Syslog and trace IDs

Use `trace_id` and `parent_trace_id` to correlate structured command/job events. Command completion is not proof that every downstream job completed. For Human Action Training, inspect `intelligence.human_training.*` progress/timeout events alongside `job.timeout`; a blocked call cannot emit progress while it is blocked. Do not copy secrets or sensitive diagnostic payloads into shared reports.

### Local GeoIP database

Set `GEOIP_DATABASE_PATH` to a readable private/local City MMDB file obtained under your own MaxMind account/license. The application reads it locally; it does not download databases or send visitor IPs to a remote geolocation service. Missing/unreadable files yield unknown geography while request counting can continue. Keep OS-managed updates and licensing outside application CLI arguments; see [CRONTABS.md](CRONTABS.md) for the existing update/retention guidance.

## Keeping this reference complete

When adding, renaming or changing a command, update its index entry, exact signature/description, every parameter/default, side-effect notes and example. Keep runtime-added options such as `fetch-ohlcv --isolated` documented too. Update [CRONTABS.md](CRONTABS.md) separately whenever schedules or worker requirements change.

```bash
php artisan list trademinator
php artisan test --compact tests/Feature/TrademinatorCliDocumentationTest.php
```

The automated documentation test checks command coverage, normalized signatures/descriptions and lowercase names. It does not prove the prose or examples are correct; verify those against the command implementation and any delegated service when behavior changes.


### Current Outcome + Action KNN contract

trademinator:knn-build builds independently tuned Outcome and Action KNNs. H is the frequency-weighted mean spacing of opposite Action pivots. Outcome uses M=tanh(beta*sqrt(H)/V), V=ATR_t/Close_t, and hard boundaries -0.60/-0.20/0.20/0.60. K candidates begin at 4. Human source weight is min(0.60,0.60*sqrt(N_H/750)). Only Action determines the signal under `action-only-v1`. 1800 seconds is the default allowance for each algorithm and parameter run. The complete build has a derived hard timeout, renewable ownership leases, and retry_after at least 300 seconds longer than that timeout. A 24-hour setting (86400) applies independently to each run.

### Degraded KNN availability

A supported Action retains its prediction and confidence when Outcome is unavailable. If Action abstains, the decision is HOLD even when Outcome is available. Use the [evidence fields](API.md#hold-abstention-and-degraded-evidence) to distinguish supported HOLD from abstention. Historical records retain their original policy.

## trademinator:dispatch-maintenance

Signature: `trademinator:dispatch-maintenance {task}`

Description: Queue a unique archive, kraken or audit maintenance pass on a stable worker

The distributed scheduler dispatches these tasks automatically. Each uses a fixed command and the existing archive or history queue.

## trademinator:node-run

Signature: `trademinator:node-run {--preview : Show the plan without joining or starting jobs} {--import-cron : Import local process limits from the old system cron without joining}`

Description: Run one scheduler and worker launch cycle from the shared node settings

Preview the local plan before replacing legacy crons. Combine --import-cron and --preview to inspect numeric process limits from /etc/cron.d/trademinator. Only --import-cron without --preview writes those settings. See [distributed operation](CRONTABS.md#m8-distributed-operation).

## trademinator:platform

Signature: `trademinator:platform {action=check}`

Description: Publish or check the distributed release and inspect or drain the local node

Use `register` to enrol this machine by its short system hostname. Repeating registration preserves the stored roles and scheduler rank. A second registered worker activates distributed mode. Use `publish` once on rank 1 with writers stopped. The universal worker crontab verifies a new or rotated release automatically. Run `check` to force verification after local changes or on nodes without the universal worker crontab. Use `status` for the release fence, `drain` to pause new claims for an hour, and `resume` to lift the pause. See [distributed operations](CRONTABS.md#m8-distributed-operation).

### Distributed release integrity

Run `php8.5 artisan trademinator:platform verify` as the account that runs cron. It computes a fresh digest without registering, joining, publishing or replacing the local certificate. It prints JSON and exits with failure when a distributed node cannot join. Compare the full `local` field across hosts. The `sql` field checks the local digest against SQL. The `redis` and `cache` fields compare each shared token against SQL. A null storage result means the proof check was skipped. Standalone installations need no publication.

For the initial upgrade, stage the patched code separately from serving directories. Run the release integrity migration once on the primary. Keep local storage and locks out of file synchronization. Git removes tracked locks when applying this patch, so avoid applying it over open locks. Do not copy node certificates across hosts.

1. Install locked dependencies in the staged directories and rebuild deployment caches. Use matching PHP major/minor versions and the existing shared configuration.
2. Run `verify` on each staged node. The old publication has no component history and will yield `LEGACY_OR_UNKNOWN_RELEASE`. Confirm identical local digests before switching. Resolve missing dependencies or different digests first.
3. Coordinate the switch with existing work drained and web traffic held. Use atomic release directories and reload persistent PHP processes including OPcache. Cron may stay enabled. During the transition changed nodes reject work and distributed HTTP requests return 503 until verified.
4. Run `php8.5 artisan trademinator:platform publish` once on scheduler rank 1. Cron automatically checks the other nodes. Run `php8.5 artisan trademinator:platform check` on any node without node-run. Confirm `verify` and `status` on all nodes before resuming traffic. On rollback restore the previous builds together and explicitly publish from rank 1 again.

Only publication rotates the release token. The published digest covers PHP under app, config, routes and database/migrations, bootstrap entry points, Composer manifests, runtime compatibility and shared settings. Installed production package references must match composer.lock. Keep vendor files immutable. SQL-managed worker parameters retain their independent revision checks.

Every distributed node-run cycle verifies content under a local lock. Child processes inherit a short-lived proof from the launcher without any .env setting. Linux workers check file identities, change times and the current settings at claim boundaries. They compare bytes as well for files changed during the certificate second or later. Keep application code on local filesystems with reliable change times. Avoid editing a live release in place. A previously loaded PHP class cannot be replaced by a file check.

Owner → Queue backlog displays node-run checks, the last successful digest and recent SQL publications. Repeated identical verification warnings are suppressed for 15 minutes. Successful rechecks clear warnings. Use the CLI if the web node itself returns 503. A missing or stale report requires checking the node's cron and connectivity.

## trademinator:capacity-sample

Signature: `trademinator:capacity-sample`
Description: Run a due local worker calibration when resources permit

The node launcher runs this independently. Request a fresh sample on the owner queue backlog.
