# Trademinator Server

Trademinator Server is the central **data, intelligence, and coordination service** for the Trademinator project.

It is a Laravel application responsible for collecting public market data, maintaining historical datasets, generating technical features, training and serving machine-learning models, producing market intelligence, and exposing that information through web and API interfaces.

Trade execution is intentionally separated from the Server and belongs to the [Trademinator Client](https://github.com/Trademinator/client).

> **Project status:** active development. Interfaces, configuration, datasets, and model behaviour may change between versions.

## M6 commercial access

The Server bills one credit per paid market hour and enforces permissions on each authenticated request. A purchase cannot enable exchange trading. The Client owns execution and exchange credentials.

- [Milestone, acceptance results and limits of verification](docs/M-PLAN.md#m6--credit-packages-and-hourly-market-access)
- [Activation, credit lifecycle and recovery](docs/COM9.md)
- [Client protocol and coverage warnings](docs/API.md#commercial-entitlements)
- [Run acceptance manually](docs/CLI.md#trademinatorcommercial-acceptance) or [diagnose an account](docs/CLI.md#trademinatorcommercial-doctor)

An existing credit installation needs no new cutover for F5 or F6. Keep payment activation separate from acceptance.

## Architecture

At a high level, Trademinator is split into a server-side intelligence layer and a separate client-side execution layer.

```text
        Exchanges / public market data / public context sources
                              │
                              ▼
                    Trademinator Server
                 ┌────────────────────────┐
                 │ Market data ingestion  │
                 │ Historical OHLCV       │
                 │ Feature generation     │
                 │ Indicators             │
                 │ ML training/evaluation │
                 │ Signal intelligence    │
                 │ Web UI / API           │
                 │ Queues / scheduled jobs│
                 └────────────────────────┘
                    │        │        │
                    ▼        ▼        ▼
                 MariaDB   Redis   Archives
                              │
                              ▼
                    Trademinator Client
                              │
                              ▼
                           Exchange
```

The Server performs data acquisition, normalization, persistence, feature engineering, model training, model evaluation, and signal generation. Long-running work is handled through Laravel queues and scheduled jobs.

The Client is a separate project. It consumes server intelligence and is responsible for local execution-side behaviour. Exchange trading credentials and order execution are not part of the Server's role.

## Server responsibilities and scope

The Server is responsible for:

- discovering and maintaining supported markets;
- collecting and storing OHLCV market history;
- detecting gaps and backfilling historical data;
- calculating technical indicators and derived features;
- building, evaluating, publishing, and serving machine-learning models;
- producing market intelligence and signal outputs;
- collecting optional public market/context information;
- providing public, user, and administrative web interfaces;
- exposing APIs used by other Trademinator components;
- coordinating scheduled, queued, archival, and maintenance tasks.

The repository intentionally does **not** document private trading strategy details, internal operational knowledge, production data, or learned model state.

<!-- trademinator:exchange-support:start -->
## Exchange support

The [Server catalogue](resources/data/ccxt-exchanges.json) lists **75 exchanges** for spot market data. **73** use public endpoints. **Alpaca** requires a key for market discovery and **Luno** requires one for candles. See [Client exchange support](https://github.com/Trademinator/client#exchange-support) for trade execution.

_Access reviewed offline on 2026-12-26 · CCXT 4.5.99 · Live test labels retained from 2026-12-17_

**Testing status**

| Tag | Evidence |
| --- | --- |
| 🟢 Fully tested | Trademinator developers trade live on this exchange using Trademinator. |
| 🔵 Community tested | A community member reports live trading with Trademinator on this exchange. |
| 🟡 Technically tested | All Server market data checks passed, including live spot discovery and candle retrieval. No live trading report is on record. |
| ⚪ Untested | The evidence is incomplete. An offline adapter review alone is insufficient. |

**Server access** applies to market discovery and OHLCV candles. It never grants trading permission.

| Tag | What you need |
| --- | --- |
| No authentication required | No exchange API key is needed. |
| Authentication borrowed | A developer or community member supplied a working shared key for this Server. You can use the feed without entering a key. |
| 🔑 Authenticated | Add your own read-only key under **Settings → Exchange keys**. |

### Spot market data

| Exchange | CCXT ID | Testing status | Server access |
| --- | --- | --- | --- |
| Alpaca | `alpaca` | ⚪ Untested | 🔑 Authenticated |
| Aster | `aster` | ⚪ Untested | No authentication required |
| Backpack | `backpack` | ⚪ Untested | No authentication required |
| Bequant | `bequant` | ⚪ Untested | No authentication required |
| BigONE | `bigone` | ⚪ Untested | No authentication required |
| Binance | `binance` | 🟡 Technically tested | No authentication required |
| Binance US | `binanceus` | ⚪ Untested | No authentication required |
| BingX | `bingx` | ⚪ Untested | No authentication required |
| Bit2Me | `bit2me` | ⚪ Untested | No authentication required |
| bitbank | `bitbank` | ⚪ Untested | No authentication required |
| Bitfinex | `bitfinex` | ⚪ Untested | No authentication required |
| Bitget | `bitget` | ⚪ Untested | No authentication required |
| Bithumb | `bithumb` | ⚪ Untested | No authentication required |
| BitoPro | `bitopro` | ⚪ Untested | No authentication required |
| Bitrue | `bitrue` | ⚪ Untested | No authentication required |
| Bitso | `bitso` | 🟡 Technically tested | No authentication required |
| Bitstamp | `bitstamp` | ⚪ Untested | No authentication required |
| BIT.TEAM | `bitteam` | ⚪ Untested | No authentication required |
| BitTrade | `bittrade` | ⚪ Untested | No authentication required |
| Bitvavo | `bitvavo` | ⚪ Untested | No authentication required |
| BTC Markets | `btcmarkets` | ⚪ Untested | No authentication required |
| BTCTurk | `btcturk` | ⚪ Untested | No authentication required |
| BTSE | `btse` | ⚪ Untested | No authentication required |
| Bullish | `bullish` | ⚪ Untested | No authentication required |
| Bybit | `bybit` | ⚪ Untested | No authentication required |
| Bybit EU | `bybiteu` | ⚪ Untested | No authentication required |
| Bybit Indonesia | `bybitid` | ⚪ Untested | No authentication required |
| Coinbase Advanced | `coinbase` | ⚪ Untested | No authentication required |
| Coinbase Exchange | `coinbaseexchange` | ⚪ Untested | No authentication required |
| Coinbase International | `coinbaseinternational` | ⚪ Untested | No authentication required |
| Coins.ph | `coinsph` | ⚪ Untested | No authentication required |
| Crypto.com | `cryptocom` | 🟡 Technically tested | No authentication required |
| DeepCoin | `deepcoin` | ⚪ Untested | No authentication required |
| Delta Exchange | `delta` | ⚪ Untested | No authentication required |
| Deribit | `deribit` | ⚪ Untested | No authentication required |
| Derive | `derive` | ⚪ Untested | No authentication required |
| DigiFinex | `digifinex` | ⚪ Untested | No authentication required |
| FMFW.io | `fmfwio` | ⚪ Untested | No authentication required |
| Foxbit | `foxbit` | ⚪ Untested | No authentication required |
| Gate | `gate` | ⚪ Untested | No authentication required |
| Gate EU | `gateeu` | ⚪ Untested | No authentication required |
| Gemini | `gemini` | ⚪ Untested | No authentication required |
| HashKey Global | `hashkey` | ⚪ Untested | No authentication required |
| HitBTC | `hitbtc` | ⚪ Untested | No authentication required |
| HollaEx | `hollaex` | ⚪ Untested | No authentication required |
| HTX | `htx` | ⚪ Untested | No authentication required |
| Hyperliquid | `hyperliquid` | ⚪ Untested | No authentication required |
| INDODAX | `indodax` | ⚪ Untested | No authentication required |
| Kraken | `kraken` | 🟡 Technically tested | No authentication required |
| KuCoin | `kucoin` | ⚪ Untested | No authentication required |
| LBank | `lbank` | ⚪ Untested | No authentication required |
| Lighter | `lighter` | ⚪ Untested | No authentication required |
| Luno | `luno` | ⚪ Untested | 🔑 Authenticated |
| Mercado Bitcoin | `mercado` | ⚪ Untested | No authentication required |
| MEXC Global | `mexc` | ⚪ Untested | No authentication required |
| MyOKX (EEA) | `myokx` | ⚪ Untested | No authentication required |
| Nado | `nado` | ⚪ Untested | No authentication required |
| NDAX | `ndax` | 🟡 Technically tested | No authentication required |
| OKX | `okx` | ⚪ Untested | No authentication required |
| OKX (US) | `okxus` | ⚪ Untested | No authentication required |
| One Trading | `onetrading` | ⚪ Untested | No authentication required |
| p2b | `p2b` | ⚪ Untested | No authentication required |
| Pacifica | `pacifica` | ⚪ Untested | No authentication required |
| Paradex | `paradex` | ⚪ Untested | No authentication required |
| Phemex | `phemex` | ⚪ Untested | No authentication required |
| Poloniex | `poloniex` | 🟡 Technically tested | No authentication required |
| Revolut X | `revolutx` | ⚪ Untested | No authentication required |
| Tokocrypto | `tokocrypto` | ⚪ Untested | No authentication required |
| Toobit | `toobit` | ⚪ Untested | No authentication required |
| Upbit | `upbit` | ⚪ Untested | No authentication required |
| Weex | `weex` | ⚪ Untested | No authentication required |
| WhiteBit | `whitebit` | ⚪ Untested | No authentication required |
| WOO X | `woo` | ⚪ Untested | No authentication required |
| XT | `xt` | ⚪ Untested | No authentication required |
| Zebpay | `zebpay` | ⚪ Untested | No authentication required |
<!-- trademinator:exchange-support:end -->

## Machine learning and supporting projects

Trademinator Server uses [Rubix ML](https://rubixml.com/) for machine-learning functionality.

It also uses and works alongside other Trademinator projects:

- [Trademinator Client](https://github.com/Trademinator/client) — separate client-side execution component.
- [Trademinator BCMath](https://github.com/Trademinator/bcmath) — shared arbitrary-precision mathematical helpers.
- [Trademinator Indicators](https://github.com/Trademinator/indicators) — shared technical-indicator implementation.
- [Trademinator Profit](https://github.com/Trademinator/profit) — shared strict LIFO eligibility, acquisition basis and realized profit.

Public exchange connectivity is provided through [CCXT](https://github.com/ccxt/ccxt).

### Shared profit accounting (P4)

New tournament balance manifests use `action-client-balances-v3` and pin the
`strict-lifo-v1` package identity from Composer. Tournament, daily, weekly and
paired shadow replays use that engine. The Server still owns order sizing,
exchange limits, slippage, liquidity and Main/Backup sequencing. New results retain
the exact package revision, replay inputs, blocking reasons and remaining lot costs.
The last consumption of a lot allocates its complete remaining cost.

The lock file pins Profit to commit `9ab396a4565a4591235f4bfb3b45f65ea55ae54a`.
Deploy with `composer install`, then restart queue workers on every Server worker
host. No database migration or historical recalculation is needed. Workers reject
a frozen shared-profit manifest when their installed package revision differs.
Existing v1/v2 balance manifests and their shadows retain the pre-P4 arithmetic;
saved results are not relabelled. Mixed accounting contracts cannot be ranked
together. A completed legacy run does not suppress a new P4 run under `--eligible`.
Client integration is P5; the older paper execution API is outside this integration.

P6 removes the redundant local SELL fee calculation; the accepted shared synthetic
sale supplies those fees. For cross-application validation, run
`composer test:integrations -- /path/to/client /path/to/server` in the Profit
checkout after applying P4/P5/P6 and installing both application lockfiles.
The test checks wallets, realized profit, remaining basis and package identity.

Focused validation:

```bash
php artisan test --compact tests/Unit/TournamentProfitTest.php tests/Unit/TournamentBalanceReplayTest.php tests/Feature/TournamentBalanceComparisonTest.php tests/Feature/DistributedTournamentTest.php tests/Feature/FairResearchTournamentTest.php tests/Feature/DailyTournamentTest.php tests/Feature/FairShadowSessionTest.php tests/Feature/WeeklyTournamentTest.php
```

## Knowledge is not included

**The source repository does not contain Trademinator's learned knowledge.**

A fresh installation starts with no trained market intelligence. Production/staging database contents, historical observations, generated training datasets, model artifacts, human training data, and other learned state are not distributed with the source code.

A new installation must therefore collect or import market history, generate its own features and datasets, accumulate any required training information, and build its own models. In practical terms, **a newly installed server has to start learning from scratch** and should not be expected to reproduce the behaviour of an existing trained installation immediately.

## Minimum system requirements

A normal Linux/Laravel production stack is assumed.

Minimum practical baseline:

- 64-bit Linux;
- 2 CPU cores;
- 2 GiB RAM minimum, 4 GiB or more recommended for model building and history processing;
- PHP **8.4 or 8.5** with BCMath, Intl, PDO/MySQL and the standard Laravel runtime extensions;
- Composer 2;
- MariaDB 10.11+ or a compatible MySQL 8 installation;
- Redis for shared cache/history workloads;
- Node.js 20+ and npm for frontend asset compilation;
- Nginx or Apache with PHP-FPM;
- a process supervisor such as systemd or Supervisor for queue workers;
- cron or an equivalent scheduler;
- sufficient local storage for OHLCV history, generated datasets, logs, and archives.

Intelligence and historical-data jobs can be memory intensive. A PHP CLI `memory_limit` of at least **512M** is recommended for those workloads.

Storage requirements depend heavily on the number of exchanges, markets, candle periods, and amount of retained history.

## Installation

The following is intentionally abbreviated and assumes an administrator already familiar with Laravel deployment.

```bash
git clone https://github.com/Trademinator/trader-server.git
cd trader-server

composer install --no-dev --optimize-autoloader

cp .env.example .env
php artisan key:generate

# Configure application URL, MariaDB, Redis, mail, queues,
# Trademinator features and any optional external services in .env.

php artisan migrate --force

npm ci
npm run build

php artisan optimize
```

Configure the web server with `public/` as the document root and make `storage/` and `bootstrap/cache/` writable by the PHP runtime user.

A production installation also needs supervised Laravel queue workers for the queues enabled in `.env`, plus the Laravel scheduler, for example:

```cron
* * * * * cd /var/www/trademinator-server && php artisan schedule:run >/dev/null 2>&1
```

Queue concurrency, PHP memory limits, timeouts, Redis persistence, MariaDB tuning, log rotation, backups, and archive storage should be sized for the installation rather than copied blindly from another Trademinator deployment.

After installation, the Server still needs market history and model-building work before intelligence becomes available. Installing the application code alone does not install learned models or knowledge.

## Configuration

Start with `.env.example`. It documents the available application, database, queue, cache, market-data, intelligence, archive, API, and optional context settings.

Do not copy credentials, owner identifiers, API keys, databases, model artifacts, or other secrets/state from an existing installation unless you are deliberately migrating that installation.

## Staging server

The current Trademinator staging server is available at:

**https://server.trademinator.com/**

The staging environment may contain trained data and features that are **not** present in a fresh installation of this repository.

## Disclaimer

Trademinator is software for market-data processing, research, automation, and trading-system development. Nothing in this repository or in the signals produced by the software constitutes financial advice. Operators are responsible for deployment security, exchange configuration, risk controls, regulatory obligations, and any trading activity performed by connected clients.

## License

Trademinator Server is distributed under the MIT License.
