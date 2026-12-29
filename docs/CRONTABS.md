# Trademinator cron configuration

This is the canonical list of operating-system cron entries required by Trademinator. Update this file whenever a scheduled Artisan command is added, removed, renamed, or its cadence changes, and whenever queue processing requirements change.

Trademinator is designed to run without a permanent daemon. The managed queue deployment uses shared Redis and drains it from cron with `trademinator:queue-work --stop-when-empty`. Each invocation supervises a finite Laravel worker and sends independent heartbeats while that child executes jobs.

## M8 distributed operation

The short system hostname identifies each node. Use distinct short names. Machine settings come from SQL and are cached in Redis for one hour. The owner queue backlog controls roles, availability, predicted duration limits, capacity and queue grants. Saving invalidates Redis immediately. Finite workers with an older profile revision stop taking work until the next invocation. Keep local copies of the checkout, framework storage, logs and bootstrap cache. Synchronize UTC clocks.

### Registration and scheduler order

On a new installation, start the primary first. The first live node-run registers the short hostname. Scheduler registration or promotion takes the first available rank from 1 through 3 under a SQL lock. Removing the primary promotes the highest-priority standby. Disconnected workers remain registered. Clear their roles to retire them.

Zero or one registered worker uses standalone mode. A second worker enables distributed coordination. Until rank 1 publishes, distributed work waits for a verified release.

### News baseline on all workers

Deploy the same Server release on all nodes. Publish once on rank 1 with `php8.5 artisan trademinator:platform publish` and check `php8.5 artisan trademinator:platform verify` before starting. The existing node cron verifies each worker. This change requires no migration, additional cron entry or environment edit.

While News is off, choose **Start baseline on all workers** in Owner → News Intelligence or run `php8.5 artisan trademinator:news-baseline --start` once. The shared setting overrides any local NEWS_BASELINE value and survives restarts. A second start preserves the existing window. This switch leaves worker revisions, the release and News mode unchanged.

Each verified worker samples once per minute, even when idle or drained. The scheduler records the previous completed minute. CPU is the busy percentage across the host's CPUs from consecutive Linux counters, excluding idle and I/O wait. Memory uses the worker's effective limit and available memory before the calibration reserve. Disk usage is total minus free space on the filesystem containing local `storage/framework`. Each host is reported separately. Shared volumes must not be summed.

Use `php8.5 artisan trademinator:news-baseline --status` for the latest readings or `--report --minutes=60` for per-worker statistics. Allow two to three minutes for CPU. Missing minutes, unreadable values and gaps after reconnecting are excluded from averages. Coverage compares observed minutes with recorded minutes in which the worker was registered. Review sample counts before freezing, especially for intermittent hosts.

After 1,440 complete minutes, run `php8.5 artisan trademinator:news-baseline --freeze` and then `php8.5 artisan trademinator:news-baseline --stop` once. Stopping preserves saved measurements. Active News modes continue their regular resource monitoring automatically.

### Upgrade to one cron entry

1. Back up each /etc/cron.d/trademinator outside cron.d. Leave cron running. On rank 1, deploy WorkerPolicy.php and the worker policy migration first. Clear cached config and run the migration using the previous configuration. It imports shared defaults and active primary queue timings. Inspect custom aliases before upgrading.
2. Deploy the rest of the patch everywhere. Refresh local config, routes and views. Publish the synchronized release once on rank 1 with `php artisan trademinator:platform publish`.
3. On each existing host as its service user, run `php artisan trademinator:node-run --import-cron --preview`, then `php artisan trademinator:node-run --import-cron` to save per-pool counts, niceness and memory limits. Missing pools keep their configured defaults. Grants control eligibility. On new machines skip the import.
4. Inspect `php artisan trademinator:node-run --preview`. Generate one entry using `php scripts/m8-node.php cron --system=dieu` (use --system=apache on Tortulio). As root, atomically replace the scheduler and worker entries in /etc/cron.d/trademinator with that line, preserving unrelated jobs. Never append it to the old consumers. Keep the old file available for rollback.
5. After a tick check storage/logs/node-run.log, child logs and `php artisan trademinator:platform status` before switching the next machine. To revert the launcher restore the saved file atomically. No Redis flush or daemon restart is required.

On a provisioned host with matching code, dependencies, shared SQL, Redis and storage, installing the universal crontab is sufficient to register and verify a worker. The first live invocation registers the short hostname. Each new invocation checks for a valid local marker against the published release. A host lock serializes full verification when the marker is missing, invalid or stale. A failed check prevents claims and retries on a later cron tick. Newly registered workers without grants remain idle until assigned queues in the owner dashboard. Only rank 1 publishes, including at the first transition to distributed mode. Rebuild a role-specific route cache after changing web or API roles.

| Profile | Roles | Scheduler rank | Initial DB permissions |
| --- | --- | --- | --- |
| tortulio | web,api,scheduler,worker | 1 | commercial, signals |
| andres | scheduler,worker | 2 | default, features, history |
| alma | scheduler,worker | 3 | signals, default, history, features, intelligence, tournament, archive |
| tux | worker | — | default, history, features, intelligence, tournament, archive |
| petra | worker | — | default, features, tournament, intermittent with 60 s predicted limit |

The launcher reads the grants on every tick. Each allowed pool starts its configured number of independent processes. The owner queue backlog controls process counts, recycling memory, PHP memory, niceness, reporting IP and shared worker timings. Shared settings edits apply on the next tick without another code publication.

Redis caches each host's permissions for one hour. Saving through the dashboard invalidates that host immediately. Direct SQL edits bypass invalidation. An unassigned pool returns no job. Redis checks the permission again during reservation, so revoking a queue blocks new claims while active jobs finish. A newly granted pool can take work on its next poll without a restart.

Default PHP memory is 512 MiB. Workers recycle at 384 MiB. Signals use redis-signals and tournament uses redis-tournament. Explicit job timeouts take precedence over pool defaults. Allow a 300-second reservation margin.

The launcher invokes schedule:run each minute. Only local CCXT metadata refresh is registered without the scheduler role. The three scheduler ranks target seconds 0, 5 and 10 of each minute. Redis elects one runner per logical command and minute regardless of PHP location. Rank is a preference, so a delayed primary can lose a task to a standby. Overlap locks, feed claims and model generation fences remain in force. If a winning process dies after election, use the next due run and existing domain recovery. There is no guarantee of exactly-once external effects. Slow scheduled Kraken imports, long history audits and cold exports are unique history/archive jobs. Keep sufficient local scratch space on history nodes for Kraken downloads. Their last successful selection is shared. Portable staging and permanent cold archives are separate.

### Shared state and release checks

All nodes require the same authoritative SQL database, APP_KEY, APP_URL, session settings, queue names, release and PHP major/minor. Use Redis for CACHE_STORE, COMMERCIAL_CACHE_STORE and QUEUE_CONNECTION. Share default Redis for queues, worker registry and lock connection. Use a persistent single writable Redis primary with no eviction, private connectivity and matching prefixes. Redis Cluster sharding is incompatible with the multi-key claim transaction. Use host-only cookies with SESSION_DOMAIN=null, secure cookies on HTTPS and shared Redis or database sessions. Keep server.trademinator.com serving both surfaces throughout the transition. Set the platform_settings.api_host column to api.trademinator.com only with matching TLS and host routing. Proxy /api/* to API nodes and web paths to web nodes. Forward the original host and scheme via trusted proxies. Keep existing /api paths on the original hostname until all supported Clients have migrated. Do not redirect bearer requests. A future separate console can use the same canonical web origin behind a proxy. API-only nodes expose /up and the API, including provider webhooks. Keep feature flags consistent. A node can serve enabled intelligence without consuming training work.

Mount INTELLIGENCE_PATH, RESEARCH_PATH, ARCHIVE_PATH and ARCHIVE_PORTABLE_PATH on durable shared filesystems that support same-directory atomic rename. The pure API role only checks model storage. Grant write access for publication, read access for inference and local write access to storage/framework. Use consistent service UID/GID, restrictive permissions and matching SELinux policy. Grant only required credentials. The release probe creates a small hidden file per required root and verifies its SHA-256 through each node's mount. Existing model checksums and publication rules remain authoritative. A probe cannot certify every historical file.

Pause old cron entries and drain all active jobs before cutover. For a desktop move, pause writes, take backups, do the final checksum-based sync of SQL and all four roots after the initial copy, preserve APP_KEY, Redis data and namespaces, then verify files and dependencies. Never run both old and new dispatchers. Apply migrations once on the primary. Install locked dependencies and rebuild local config, routes, views and CCXT metadata per node. Use `php artisan trademinator:platform publish` once on rank 1, then allow the universal worker crontab to verify each worker or run `php artisan trademinator:platform check` for immediate verification. Run the check manually on web-only and API-only machines. Each publication rotates the release token. The checker verifies installed production package references and compares the source, shared configuration and key fingerprint with the SQL and Redis release. It signs a local marker. Recheck after local config changes and Composer installs. Do not change source in place while serving. A stale node must rejoin. Redis loss blocks requests and claims. Restore authoritative data before publishing again. Never flush Redis or clear shared cache during rollout.

Verify `php artisan trademinator:platform status`, /up with the canonical Host, API authentication and existing models before allowing writes. /up includes SQL, Redis and storage proof checks. Restart consumers and dispatchers only after every intended node has joined. Host moves require no model retraining. On rollback pause scheduling, finish all M8 ScheduledMaintenance jobs including delayed retries, stop workers, pause writes, restore code and previous local configuration on all nodes together and rebuild local caches before enabling the old crons. Leave the additive platform_releases table in place. Never discard active queue data.

### Effort, capacity and rate policy

Each known job starts from the CPU, wait and stability estimates in EffortRouter::SEEDS. CPU grades use predicted CPU seconds up to 0.25, 2, 15, 60 and above 60 for E1 through E5. Observed peak memory above 64, 128, 224 and 320 MiB raises the minimum grade to E2, E3, E4 and E5 respectively. After three successful samples per queue and comparable workload, use the running average up to five samples, then 20 percent weight for each new result. Profiles expire after 30 days of inactivity. Released and failed attempts do not teach normal cost. A timeout increases the elapsed estimate immediately. At 60 percent CPU utilization or above, it also raises the CPU floor to 1.5 times measured normalized CPU. The floor decays by 25 percent on success. Network waits alone cannot raise CPU grade.

### Worker capacity version 2

The first eligible node-run launches a separate low-priority calibration after registration and release verification. A new or changed machine defaults to provisional grade 2 and speed 0.65 until measured. Three rounds establish a provisional speed. After five minutes a seven-round test also measures throughput across up to four concurrent PHP processes. Full calibration repeats weekly. Owner → Queue backlog → Request benchmark schedules an earlier run on that host. A pending request survives a disconnect. Duplicate attempts are suppressed for three minutes. Check storage/logs/capacity-cron.log for rejected samples.

The fixed reference in CapacityProbe combines median process CPU timings using a weighted geometric mean. Floating point, vector distance, matrix operations and SMA each contribute 15%. BCMath, sorting, statistics and arrays each contribute 10%. A component with median absolute deviation above 20% invalidates the sample. Parallel throughput counts work in three overlapping wall-clock windows. The median tolerates one outlier. The parallel test measures bounded concurrency, not total saturation. Machine identifiers invalidate stale calibration only. SQL preserves benchmark history and Redis caches the current result for one hour. Redis round trip and shared marker read latency are diagnostics, not Internet speed or disk bandwidth tests.

Score equals single-process speed times the square root of measured parallel gain bounded by the test width. The v2 grade boundaries are 0.65, 0.95, 1.35 and 1.95. Later full tests give new speed 25% weight and require a 10% margin to cross an automatic boundary. Manual grade overrides remain authoritative. Queue permissions, configured counts and intermittent duration limits remain separate. Preview lists configured processes before transient resource checks.

Linux affinity and visible cgroup CPU and memory limits constrain measurements. High pressure defers calibration. The launcher budgets each new worker at its configured PHP limit plus 64 MiB, reserves headroom and rotates eligible launches when memory is tight. It leaves running jobs alone. This is admission control, not an OS memory guarantee. Capacity is sampled independently of scheduled jobs. No extra cron entry is needed.

The v2 effort namespace keeps old timing units separate. After five successful local samples, the host's comparable CPU and wait observations take precedence. Fold and holdout jobs carry a compact hint based on the registered algorithm, settings, target, training and evaluation size bands, feature width and parameter set. Previously queued jobs without hints still run. Multi-stage jobs are timed as a whole. Algorithm-specific timings apply where the queued job identifies the algorithm.

Queue priority, manual positions and aging still order candidates. A recently available smaller compatible stable worker gets a 150 ms head start on fresh work, excluding signals and manual or aged work. Stable workers can take over-grade tasks after 60 seconds or normal aging. Dedicated signals workers can always take signals when stable. Unknown classes receive conservative E3 treatment on stable workers only. Intermittent workers never bypass grade or duration gates. Estimated seconds include a 25 percent margin over the greater of normalized CPU plus wait and a decaying recent wall-time high. Cold feature and tournament tasks need observations first. Long archive, rebuild, labeling, import and full training tasks remain on stable hosts. An overrun continues under the normal job timeout.

The platform_settings.rpm field defaults to `exchange=30,coingecko=20,gdelt=10,kraken-assets=6,stripe=60,paypal=60`. This is application pacing in requests per minute, not a statement of provider entitlements. Append e.g. `,exchange-kraken=15` for a specific adapter. Set conservative budgets for actual API plans, weighted endpoints and other users of the same key or IP. CCXT endpoint limits remain enabled. Redis server time paces physical CCXT requests including pagination and matching Laravel HTTP requests across hosts. Budget waits are bounded to 15 s on CLI and 2 s on HTTP before an exception. Coordinate changes by publishing a new release.

The owner queue backlog shows scheduler activity, worker capacity, current job predictions, observed queue delay and request duration. Queue detail shows estimates, sample counts, stable-host requirements and timeouts. Each series uses the latest 256 observations and expires after one idle hour. Delays include retries and intentional delays measured from first enqueue. Use Drain or `php artisan trademinator:platform drain` for a one-hour pause on new local claims and resume to lift it. Keep cron disabled for longer maintenance. This leaves active jobs, reservations and scheduler duties intact.

## Scheduler rollout

Apply the nullable market_feeds.signal_input_hash migration before starting updated workers. Keep all worker crons and the scheduler at one minute. First runs may scan previously unmarked feeds. An unchanged period, completed feature timestamp, feature revision, model and readiness state can skip recording. Feature completion and model promotion request recording directly. Recovery runs at minutes 02/17/32/47 for features and 04/19/34/49 for signals.

The five-minute scheduled command checks the recent day and due repairs. Every quarter hour it checks outstanding training revisions. The separate --audit command checks full history every six hours at minute 11. Age boundaries are 1 day, 7 days, 1 month, 3 months, 6 months, 1 year, 2 years and 4 years. The successive ordinary intervals are 5, 15, 30, 60, 120, 240, 480, 960 and 1440 minutes. Error backoff and explicit recovery are separate.

Kraken runs Monday 02:15 and on changed selections detected hourly. Exchange metadata checks installed Composer timestamps hourly. Period evaluation runs at :23 and market events every 15 minutes. Weekly coordination runs every 15 minutes, every 5 in the Saturday switch window. Tournament steps run every minute while active and every five otherwise. Fair capture stays every minute, scoring and labels every 30 minutes. Legacy research is unchanged pending verification.

Payments, renewals and availability stay every minute. Account reconciliation runs every 10 minutes with delisting every 30. Financial reconciliation runs every six hours at :43 plus the existing daily full pass. Times use application timezone unless specified.

## Legacy cron reference and independent maintenance

The scheduler and pool examples below describe individual processes for troubleshooting. Do not install them alongside node-run.

The owner/observability update adds `trademinator:prune-access-statistics` to the existing Laravel scheduler at **02:40 Tuesday** (application timezone), with `onOneServer()` and a 60-minute overlap lock. Keep the universal cron entry, no new application daemon or queue is required. `ACCESS_STATISTICS_RETENTION_DAYS` defaults to 90 and removes expired aggregates and daily visitor hashes, while preserving today and the preceding N−1 UTC dates. See [owner, syslog and GeoIP setup](CLI.md#owner-administration-syslog-and-local-geoip).

Action syslog is generated by the application independently of cron's stdout/stderr redirection. Verify it with `journalctl -t trademinator -f -o cat` on each worker/web host. Keep the existing cron log redirections for boot errors and command output. Ensure the PHP process/chroot can reach the local syslog socket and configure OS retention/rate limits for the event volume.

For a local MaxMind City database, use the operating system's `geoipupdate` timer or an operator-managed cron entry such as the following, **only after** configuring its private account/license settings and installing the utility:

```cron
17 2 * * * root /usr/bin/geoipupdate
```

Run this as the account authorized to read `/etc/GeoIP.conf` and replace the configured City MMDB. No credentials appear on the command line. Use the actual binary/database paths for your distribution. Keep `GEOIP_DATABASE_PATH` consistent with that location and readable by the application on each node. The application performs only local MMDB lookups; it never downloads a database itself or sends visitor IPs to an external service. Database updates do not need an application restart because each lookup opens the current file.

Replace `/path/to/trader-server` and `/usr/bin/php` with the deployment's actual paths.

All cron examples use **`/etc/cron.d/trademinator`**, with the application account (`apache` below) after the five schedule fields. Adjust the account and paths for the deployment. Run workers as the account that owns the application's writable storage.

```cron
# Laravel scheduler. This triggers all schedules defined in routes/console.php.
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan schedule:run >> storage/logs/scheduler-cron.log 2>&1

# One Redis-owned slot per host and queue pool; the next minute skips an occupied slot.
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis --queue=default --slot=1 --stop-when-empty --max-time=50 --memory=384 --timeout=600 --tries=5 >> storage/logs/queue-cron.log 2>&1

# Dedicated feature capacity keeps live features moving while training is busy.
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis --queue=features --slot=1 --stop-when-empty --max-time=50 --memory=384 --timeout=600 --tries=5 >> storage/logs/features-cron.log 2>&1
```

These entries cover the scheduler, collection and M2 features. M4 training also requires the intelligence queue worker below, and signal recording requires its own signals worker. Historical backfill uses the additional history worker below. Match queue names to configuration, including `FEATURES_QUEUE`. Do **not** add separate cron lines for each scheduled application command; Laravel's scheduler owns those cadences.

## Commands currently triggered by the Laravel scheduler

| Command | Cadence | Purpose |
| --- | --- | --- |
| `trademinator:dispatch-market-feeds` | Every minute | Queue due shared market feeds that have active subscribers. |
| `trademinator:backfill-ohlcv --scheduled` | Every 5 minutes | Queue bounded older-history passes and recover pending feature/KNN rebuilds after successful imports. |
| `trademinator:dispatch-market-signals` | Events + 15-minute recovery | Queue current immutable Server observations once per actively subscribed shared market on the dedicated signals queue. |
| `trademinator:refresh-market-discovery` | Hourly at minute 10, application timezone | Refresh optional, bounded CoinGecko discovery/context in the background; never subscribe or trade. |
| `trademinator:prune-access-statistics` | Tuesday at 02:40, application timezone | Apply configured retention to access aggregates and daily visitor hashes. |
| `trademinator:prune-portable-archives` | Daily at 04:40, application timezone | Delete expired multipart import/export staging files and database transfer metadata; permanent archives and hot candles are unaffected. |
| `trademinator:dispatch-market-features` | Events + 15-minute recovery | Reconcile feature work for subscribed markets with new completed candles or source-history corrections; successful live ingestion also requests the necessary feature update. |
| `trademinator:collect-market-context` | Hourly | Resolve pending subscription-driven CoinGecko mappings and collect timestamped market context. |
| `trademinator:dispatch-market-intelligence` | Saturday at 06:30 Toronto | Queue one intelligence build per subscribed market and selected period; each build auto-labels all available history once, feeds Action KNN, derives d/H, then trains Outcome KNN when at least 30 valid d observations exist. |
| `trademinator:dispatch-market-intelligence --expired` | Every six hours | Queue relearning for subscribed selected-period models at the refresh threshold (14 days by default), keeping active models available, with unique jobs and one retry generation per model per day. |
| `trademinator:dispatch-lead-lag` | Wednesday at 03:45, application timezone | Reevaluate lead/lag and downstream KNN/pattern intelligence for overlapping shared markets. |
| `trademinator:refresh-exchanges` | Tuesday at 03:20 and after dependency changes, application timezone | Inspect installed CCXT source, refresh access classifications and add missing exchange rows while preserving existing data. |

The schedule source of truth is `routes/console.php`; this document must be updated in the same change whenever that schedule changes.

The weekly intelligence build is also the canonical scheduled Action auto-label / horizon reevaluation. It reads all available history, uses every valid distance, never crosses a candle gap, and requires at least 30 valid opposite-pivot distances before publishing H. No second d/H cron is required.

## Queue and cache requirements

Use `QUEUE_CONNECTION=redis` and a shared Redis cache for managed workers and queue controls. Every node must use the same Redis namespace, database, source version, application database and shared private model/research storage. Set `WORKER_REDIS_CONNECTION` to the Redis database connection used by the queue (normally `default`), not the Laravel queue connection name. A connection consumed by training must reserve jobs for at least the derived whole-build timeout plus **300 seconds**. This timeout covers every enabled algorithm and parameter run, so it can be much longer than **Per algorithm run**. The separate `redis-signals` queue connection reserves jobs for **1200 seconds**, above its recorder's **900-second** timeout.

Composer requires `ext-pcntl`. Install and enable PCNTL for the same PHP CLI binary used by cron and Composer; Laravel's hard worker timeouts depend on it. A CLI worker with a different PHP configuration must also load the extension.

Use a shared atomic-lock-capable cache store such as Redis when multiple application nodes run the scheduler. `onOneServer`, `withoutOverlapping`, database leases, and per-market locks protect shared work from duplicate execution. The every-minute market-feed dispatcher uses a five-minute scheduler overlap expiry to suppress redundant dispatcher runs; its atomic 15-minute database feed lease remains the correctness boundary if that scheduler lock expires. The R3 exchange refresh runs on **every node** because each node owns its installed CCXT files and runtime snapshot; the command uses its own local file lock and a shared cache lock for database inserts. It is offline and does not update the CCXT package or approve changed adapters. Composer install/update also rebuilds local metadata without database access. No additional system cron entry is needed.

Worker cron entries use an ownership-checked Redis slot lease instead of `flock`. The key contains the hostname and IP, queue pool and slot. The worker ID also contains the supervisor PID and a fresh UUID. Containers also need unique short hostnames. Each host may use slot `1`; add a second cron entry with `--slot=2` to permit a second simultaneous worker in the same pool. Plan CPU/RAM capacity before increasing slots. Domain locks for markets, exchanges and model publication stay shared across hosts.

### Worker heartbeat and lost contact

The supervisor renews its owned slot and records child process liveness independently of application progress. Defaults are `WORKER_HEARTBEAT_SECONDS=10`, `WORKER_OVERDUE_SECONDS=30`, `WORKER_LOST_SECONDS=60`, and `WORKER_LEASE_SECONDS=90`; configure them in that increasing order. `WORKER_RETENTION_SECONDS=604800` retains last-known records for seven days. The Owner queue page shows the host, IP, PID, active job, heartbeat and progress separately. A healthy heartbeat does not prove that an algorithm is making progress.

Contact loss does not cancel a job, clear a domain lock or requeue a reservation. A supervisor that loses slot ownership requests that its child stop taking work and waits for the child to exit. A child checks its supervisor and slot before new claims; training checkpoints and publication guards also reject a lost supervisor or lease. A blocked native call cannot check until it returns, so its reservation and domain locks remain in place. The supervisor itself does not use the job's alarm timer. Job timeouts, domain leases and queue `retry_after` remain independent of worker presence.

A slot lease is an ownership guard, not proof that a missing process has exited. After its lease expires, a replacement may start while an orphan finishes work without checkpoints; this can temporarily exceed that slot's intended CPU/RAM concurrency. Shared resource locks and reservations still protect the existing work. Investigate lost contact on the affected host before assuming its resources are free.

When deploying this change, stop the old `flock` workers and replace their cron entries before enabling managed slots. Do not leave old and new worker launchers running together. The managed launcher passes the parent's loaded PHP configuration and `-d memory_limit` to its child; the scheduler's existing command wrapper does the same for scheduled commands.

## Bounded queue memory and worker recycling

PHP's `-d memory_limit` is the hard ceiling **during a job**. The managed command passes `--memory` to Laravel's worker, which checks that recycle threshold **between jobs**. Set both explicitly as in the commands above/below. The worker threshold deliberately leaves room below PHP's ceiling. `--max-time=50` returns control to cron between jobs and allows a running job to finish. The supervisor continues its heartbeat for the child's full lifetime, including a long training job.

Candle workers install only the requested instrument into CCXT's market indexes, disable retained response copies, and reuse unchanged adapter settings. Binance spot metadata is normalized one instrument at a time without building all derivative/currency indexes. Other adapters may still require a complete metadata response from their API; OHLCV ingestion remains paged. Replaced SDK objects and unused allocator pages are reclaimed between jobs on every queue.

| Queue | Bounded work |
| --- | --- |
| `default` | Live ingestion uses a 90-period window; period selection uses the recent 250-candle sample plus boundary allowance. Explicit queued synchronization processes one configured page per job and preserves its queue/connection on continuation. |
| `features` | Feature replay streams 500 source candles at a time and writes batches of 100, retaining only indicator state and a 30-day close-price buffer. |
| `history` | At most five 90-candle requests per pass, with transactional progress checkpoints and the existing 45-second work budget. |
| `intelligence` | Feature replay uses the same streaming path. Training and retained KNN knowledge use every eligible example from all available history; there is no history-age or row-count cap. Larger histories increase model memory and fitting time; application and worker time budgets still apply. Human-review snapshots and their chart payloads are read 25 at a time. |
| `signals` | One pending recorder per actively subscribed market loads its model and recent feature window, then processes up to six new completed source candles. Its worker runs independently of training. |

After deploying these changes, update the configured queue cron commands and add the dedicated signals worker. Inspect `php artisan queue:failed` and the corresponding worker log if a job fails. Keep ingestion batches bounded and size worker resources for the available training history. These budgets are not a benchmark of every exchange adapter or a guarantee about production RSS.

## Deployment checks

After changing application or environment configuration:

```bash
php artisan config:clear
php artisan config:cache
php artisan schedule:list
php artisan queue:failed
```

Use targeted `config:clear` / `config:cache` during this rollout. `optimize:clear` also clears application cache and can erase the uniqueness and recovery locks that protect pending jobs; `cache:clear` has the same lock risk. New cron workers load the refreshed code and configuration, while a worker already running retains its loaded version until it exits. Stop intelligence and signals workers on every host before applying the [targeted legacy backlog recovery](CLI.md#trademinatorrecover-signal-queue).

The historical single-host helper, `scripts/repair-signal-pipeline.sh`, belongs to the earlier pinned signal repair. It generates legacy `flock` workers and does not recognize the managed supervisor/child commands. **Do not use it for this managed-worker rollout or on a managed cluster.** Update `/etc/cron.d/trademinator` using the commands in this document, stop the old consumers on every host, refresh configuration, and use the manual recovery procedure when a legacy mixed backlog needs repair. If lost-contact workers remain in the registry, verify their processes have exited before adding `--workers-stopped`; this acknowledges and removes their stale active-registry entries while retaining available last-known metadata.

## M3 research commands

`trademinator:build-dataset`, `trademinator:dataset-info`, and `trademinator:backtest` run explicitly on demand. The original M3 research implementation adds no schedules, jobs, worker timeouts or required system cron entries. M3 R3 adds the weekly exchange refresh above through the existing scheduler. The scheduler and queue entries above remain sufficient. Each dataset/backtest invocation creates a new immutable experiment, so automatic repetition would consume storage. See [CLI.md](CLI.md) and [M3-README.md](M3-README.md) for the workflow.

The canonical filename is `docs/CRONTABS.md`. This corrects the previous GitHub filename `docs/contabs.md` and supersedes references to the earlier `docs/contact.md`.


## M4 intelligence workers

M4 adds a dedicated CPU-heavy queue. Keep the scheduler on one or multiple scheduler nodes and drain `intelligence` on a worker machine with the same source, database, shared cache and shared private model/research storage. Web nodes do not need to drain this queue. No permanent daemon is required.

```cron
# Add on each chosen intelligence worker, alongside or instead of that node's default-queue worker.
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis --queue=intelligence --slot=1 --stop-when-empty --max-time=50 --timeout=2400 --memory=384 --tries=3 >> storage/logs/intelligence-cron.log 2>&1
```

The training queue is `intelligence`. Worker PHP needs the same Composer extensions as the application, including PCNTL. Memory needs depend on schema/history; 512 MiB is a starting limit, not a production benchmark. Recovery acquires a shared maintenance guard and requires affected consumers on every host to be stopped. Its legacy local lock checks remain for older launchers. A stale heartbeat alone does not prove that an old child exited; use `--workers-stopped` only after verifying all affected processes on every host have exited. The option never bypasses a live slot lease.

Weekly dispatch runs Saturday at 06:30 Toronto using shared scheduler locks. Per-market uniqueness/build locks and the database's unique weekly generation key also protect redelivery after a worker crash. Retries use 300/900-second backoff. Completed generations include abstaining models; failed input/history builds remain visible in normal failed-job reporting. Training snapshots/models are retained for audit and need ordinary backup/storage capacity planning.

The intelligence page shows this next dispatch time in UTC, separately from its conditional data-collection ETA. The displayed schedule does not verify that the scheduler or worker is running. If a weekly model has already completed but is abstaining, newly collected history will be evaluated at the next weekly run; use a direct `trademinator:knn-build` to reevaluate sooner. See [intelligence readiness](CLI.md#reading-intelligence-readiness) for the row targets and validation checks.

Set `INTELLIGENCE_ENABLED=false` to disable weekly dispatch. To populate initial models, after M2 features exist, run:

```bash
php artisan trademinator:dispatch-market-intelligence
php -d memory_limit=512M artisan trademinator:queue-work redis --queue=intelligence --slot=1 --stop-when-empty --max-time=50 --timeout=2400 --memory=384 --tries=3
php artisan queue:failed
php artisan schedule:list
```

Use **Owner → Queue backlog → Shared training limits**. The migration imports the primary machine's effective settings once. The legacy INTELLIGENCE_MAX_SECONDS, RESEARCH_DATASET_MAX_SECONDS, INTELLIGENCE_JOB_TIMEOUT and REDIS_QUEUE_RETRY_AFTER values only seed the migration. SQL governs all four after bootstrap, including when Laravel configuration is cached. The registry caches them in Redis for one hour. The node-specific intermittent eligibility limit is independent.

**Per algorithm run** is the cooperative time allowance for **one algorithm and parameter run**, in seconds (default **1800**). Outcome and Action K selection give each K its own allowance across all folds and rows. Shared preparation and neighbor-search time is charged to every K; time spent scoring a different K does not consume its allowance. Each fixed-K holdout, ablation, pattern learner, lead/lag parameter run, Human Training policy, and enabled CoinGecko learner starts a fresh allowance. Preparation stages are separately bounded. Dataset construction retains its own **Dataset preparation** limit. An explicit audit/caller deadline remains an overall cap.

The hard job timeout is calculated from all possible enabled runs, dataset construction, and cleanup time. **Minimum job timeout** can raise that calculated minimum; `0` means use the calculation. Each training job carries this timeout, which takes precedence over the worker's `--timeout=2400` fallback. The worker cron does not need a new `--timeout` each time the algorithm allowance changes. Database/Redis/Beanstalkd configuration enforces `retry_after >= job timeout + 300`, preserving any larger configured value. Configure SQS visibility separately to satisfy the same reservation margin.

Training cache locks and running database leases use renewable ownership-checked leases. Their duration covers the longest single algorithm, dataset, or feature-replay stage plus cleanup time; progress checkpoints renew them while work is running. They do not retain the potentially very long whole-build reservation after a process dies. Loss of ownership aborts publication. Queue reservations still cover the whole build, so a crashed queued build can need the existing targeted recovery procedure before that reservation expires.

Set **Per algorithm run** to 86400 for a 24-hour allowance. Set both minima to zero for automatic calculation. Keep the signal queue on redis-signals with its separate retry interval. A complete build may take more than 24 hours because its runs have independent allowances. Inspect effective values after loading configuration:

```bash
php artisan tinker --execute='dump(App\Domain\Intelligence\TrainingRuntime::jobTimeout(), App\Domain\Intelligence\TrainingRuntime::lockSeconds(), config("queue.connections.redis.retry_after"));'
```

Owner edits invalidate the shared Redis snapshot immediately. Finite workers take new settings at their next invocation. Already queued payloads retain their serialized timeout; restarting workers alone does not update them. With the consumers stopped as required by its safety checks, the targeted recovery command refreshes retained training payloads while preserving their work. Newly dispatched jobs use the current budget. Existing published models remain unchanged until rebuilt. Keep the signals worker at **900 seconds**, independently of the training allowance.

Algorithmic label builds preserve all eligible history. Their Action passes use temporary disk files with a small candle cache; Outcome rows and finalized Action maps are published in checksummed database chunks. Snapshot readers load only the chunks they need. Temporary storage must have free space for the complete Action context and label output; PHP's `sys_temp_dir` controls its location. The database needs space for all saved label chunks. The history is not truncated to fit RAM, and the worker may keep its 512 MiB PHP limit.

Label publication and reuse validate revisions against the request's fixed `as_of_ms` cutoff. Live corrections strictly newer than that cutoff do not discard completed work or force the snapshot job to regenerate labels. Corrections at or before the cutoff, unknown change bounds, and missing revision records still invalidate the set. Every intervening revision must be accounted for; the global revision alone does not establish that this frozen input changed.

Label and snapshot jobs now keep durable cursors and checksummed chunks in `knowledge_build_checkpoints` and `knowledge_build_checkpoint_chunks` in the shared application database. They save every 512 operations and at phase boundaries, and queued jobs normally yield after 240 seconds (`RESEARCH_CHECKPOINT_ROWS`, `RESEARCH_CHECKPOINT_WORK_SECONDS`). A continuation is released for five seconds without marking the request failed. The existing minute cron restarts stopped workers; no new cron entry is required. The short renewable checkpoint and snapshot feature leases expire 90 seconds after a dead worker stops renewing them. Existing queue reservation delays still apply after a hard kill.

Action checkpoints preserve complete contiguous context, pass position and surviving pivots; Outcome checkpoints preserve their rolling window. Snapshot checkpoints preserve output chunks, rolling context and counters. A retry validates the frozen cutoff, settings, implementation/dependency fingerprint and history revision ledger; snapshots also compare the actual eligible feature contents. Relevant corrections or changed settings require fresh work. Future live corrections do not discard valid progress. Corrupt or missing chunks are rejected. Model training itself still has no partial-fit resume support.

For this checkpoint upgrade, stop intelligence worker launchers and active workers on every host, apply the patch everywhere, run `php artisan migrate --force` once, and rebuild cached configuration before resuming workers. Upgrade pre-existing label queue payloads with the scoped recovery command below while workers are stopped; old serialized jobs may still contain their previous attempt limit. Checkpoints begin with work executed by the patched code; earlier interrupted attempts have no saved progress. Shared NFS remains required for finalized research datasets. Checkpoint chunks add database storage and write traffic; chunks are removed after successful publication, while abandoned unfinished checkpoints remain available for recovery. Completed snapshot headers retain the dataset ID so a retried handoff reuses the same dataset.

The action log emits `knowledge.checkpoint.resumed`, `knowledge.checkpoint.paused`, `knowledge.checkpoint.invalidated`, and `knowledge.checkpoint.completed`. A queue-console `DONE` may mean a successful continuation release; use `knowledge.owner_snapshot_built` or the completed snapshot request to confirm publication. Retries of a snapshot handoff use a stable training generation derived from its dataset ID.

For the chunked-label upgrade, pause intelligence worker launchers and stop their active children on every host. Apply the code on every host and run `php artisan migrate --force` once against the shared database before restarting any consumer. Old JSON label sets remain readable; newly written chunked sets require the patched readers. If an earlier label attempt died from memory exhaustion, inspect it with `trademinator:recover-label-queue` and apply scoped recovery while the workers remain stopped, as described in [CLI.md](CLI.md#trademinatorrecover-label-queue). Then resume the patched workers. A snapshot job's `DONE` can also mean it released itself while waiting for labels; confirm a built snapshot or published model separately.

With `ACTION_SYSLOG_ENABLED=true`, watch the existing structured action log:

```bash
journalctl -t trademinator -f -o cat | grep --line-buffered -E 'intelligence\.human_training\.|job\.timeout|intelligence\.build\.completed'
```

Replace `trademinator` with `ACTION_SYSLOG_IDENT` if customized. Human-training events include `started`, `progress`, `completed`, `timeout`, `failed` and `skipped`. They identify the exchange, symbol, period, dataset, current stage, elapsed/remaining milliseconds, configured budget, memory and available row/progress counts. Stage changes log immediately; continuing loops log at most once every ten seconds. A blocked database/filesystem call cannot emit progress while blocked: the last stage identifies where it stopped, and the worker's existing `job.timeout` event records a hard timeout. `completed` also records the validation status; it does not necessarily mean the model passed validation.

M4 does not change the default queue timeout or M1/M2 collection cadences. `derive-timeframe`, direct `knn-build`, `model-info` and `signal` are on-demand commands. Longer derived timeframes are not automatically retrained by the base-period dispatcher. See [the complete CLI workflow and model contracts](CLI.md#m4-intelligence-workflow-and-upgrade).


## Research tournament worker

Queued fair evaluation steps, legacy research tournaments and shadow publication/prediction/scoring use tournament on redis-tournament. Each dataset retains its own uniqueness and execution locks across worker machines.

```cron
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis-tournament --queue=tournament --slot=1 --stop-when-empty --max-time=50 --timeout=900 --memory=384 --tries=2 >> storage/logs/tournament-cron.log 2>&1
```

The worker drains the existing queue populated by `trademinator:tournament-dispatch`, legacy `trademinator:tournament` and `trademinator:shadow`. The minute scheduler runs `trademinator:tournament-work` to recover and replenish durable fair steps; it creates no new cohorts automatically. Each fair job has a 180-second timeout and 240-second running lease, with a 120-second candidate evaluation budget. Completed folds are not recomputed by redelivery. Legacy shadow publication is moved to the worker and retains a 600-second timeout; duplicate outstanding legacy shadow jobs are deduplicated. Subscriber priority resolves datasets and shadow models to the shared market. M8 routes tournament jobs through the [shared effort and capacity policy](#effort-capacity-and-rate-policy).

The `redis-tournament` connection uses the same Redis store and queue keys as the old `redis --queue=tournament` consumer, with a minimum 1,200-second reservation for the longest legacy 900-second job. Use the owner queue backlog only for a larger value. Do not shorten the default training reservation. Pause/drain old tournament consumers before switching the positional connection, refresh configuration and update all worker code before enabling the scheduler. Do not mix training and tournament queues on this short-reservation connection. No new Redis instance or queue-name migration is required; existing reserved payload scores are not rewritten. If `OWNER_QUEUE_CONNECTIONS` is explicitly set, include `redis-tournament` for its preferred monitoring alias.

M5.4.5 adds minute fair-shadow capture and 30-minute score/independent Action-label refresh schedules to the existing scheduler, only for explicitly published active sessions. They enqueue work on the same tournament connection; no new cron entries are needed. Capture and label slices use 180-second job timeouts (label build slices 120 seconds), scoring 600 seconds; the 1,200-second Redis reservation still covers all jobs. Short candle periods remain sensitive to worker and feature availability: late candles count as misses, not historical predictions. Apply the additive fit/session/evidence migration once and update all worker code before dispatching new fair runs. Existing runs, legacy shadows, current production heads and the deferred E patch remain unchanged.

## Historical OHLCV backfill worker

Apply the migration and refresh deployment configuration before enabling the updated scheduler:

```bash
php artisan migrate --force
php artisan config:cache
php artisan schedule:list
```

`HISTORY_BACKFILL_ENABLED` defaults to `true`; `HISTORY_BACKFILL_QUEUE` defaults to `history`. Keep the existing scheduler, default-queue, intelligence-queue and signals-queue crons. Add this entry on the chosen history worker machine(s), using the same source, database and shared cache:

```cron
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis --queue=history --slot=1 --stop-when-empty --max-time=50 --timeout=120 --memory=384 --tries=1 >> storage/logs/history-cron.log 2>&1
```

Change `--queue` to match `HISTORY_BACKFILL_QUEUE` if customized. `--max-time=50` stops between jobs; a job already running may finish later, bounded by its 120-second timeout. The Redis slot prevents overlapping launches in that host/slot. Multiple slots and worker machines can drain the queue: atomic database leases select one job per market/period, shared market locks coordinate with live collection, a shared exchange lock serializes history workers for that exchange, and page upserts/checkpoints are transactional. CCXT's rate limiter remains enabled. The shared connection's calculated training reservation is already greater than the history timeout. The job allows additional 30-second releases while another collector holds a lock; actual request failures use the saved retry schedule described in [CLI.md](CLI.md#trademinatorbackfill-ohlcv). There is no permanent worker daemon.

A pass makes at most five 90-candle OHLCV requests, starts no new call after 45 seconds, and waits 5–1440 minutes according to cursor age before the next ordinary pass. A full 24-hour window of one-minute candles therefore normally needs four passes when all pages are full; one-hour candles normally need one pass for the same day. This is throughput, not a guaranteed ETA: exchange limits, sparse trading, queues and errors affect timing. Longer candle periods fetch at least one whole candle per logical window.

Inspect collection and start a due pass without waiting for the next scheduler tick:

```bash
php artisan trademinator:backfill-ohlcv --status
php artisan trademinator:backfill-ohlcv
php artisan queue:failed
```

Expected request failures and pauses are recorded in `--status` and application logs; they need not appear in `queue:failed`. A hard worker failure can also appear there. Three empty/out-of-range windows pause automatic probing. Network/rate-limit errors back off without marking history exhausted. Repeated non-network errors pause for review. The status includes the cursor and reason; see [the command reference](CLI.md#trademinatorbackfill-ohlcv) for targeted resume and immediate feature/model rebuilding.


Successful backfill windows also queue **M2 feature rebuild → fresh KNN/pattern build** on `INTELLIGENCE_QUEUE`. Keep the existing M4 intelligence cron running; no extra training cron is necessary and there is no wait until Saturday. Both stages run on the intelligence worker with the derived whole-build timeout. Feature replay keeps its existing 540-second cooperative limit; each subsequent algorithm and parameter run receives its own **Per algorithm run** allowance. Preserve that worker's 512 MiB PHP ceiling and 384 MiB worker recycle threshold, shared private research/model storage, renewable ownership leases, and a queue reservation at least 300 seconds longer than the calculated job timeout. The weekly schedule remains available alongside these history-triggered builds.

Rebuilds combine pending imports per market, retain imports that arrive during training for a follow-up build, and retry after errors without deleting candles. The history worker shares M2's feature lock while inserting older rows so feature replay and dataset snapshots cannot observe history changing under an offset-based scan. `trademinator:backfill-ohlcv --status` reports both collection progress and `build_stage`, pending/trained history revisions, the most recent model ID and any `build_error`. `INTELLIGENCE_ENABLED=false` pauses these automatic rebuilds as well as weekly dispatch; pending history revisions remain available when re-enabled.


## M4.1 weekly cross-exchange reevaluation

Keep the existing scheduler and `intelligence` worker above. No extra system cron entry or permanent daemon is required. At 03:45 Wednesday, `trademinator:dispatch-lead-lag` queues integrated model rebuilds for active feeds with the same spot symbol and selected period on at least two exchanges. Each job relearns empirical timing and rebuilds the downstream KNN/pattern model. Every lead/lag parameter run and downstream learner gets its own **Per algorithm run** allowance. The job timeout and training reservation cover the complete set of enabled runs as described above. Keep the 512 MiB PHP ceiling and 384 MiB worker recycle threshold. Per-day/version generations are idempotent; failed work uses the existing retries and `queue:failed`. This adds CPU/storage work proportional to the number of eligible shared feeds, not the number of users.

Migrate before running the updated scheduler, refresh exchange metadata to seed unambiguous timezone priors, and set explicit IANA overrides where needed. `LEAD_LAG_ENABLED` and `LEAD_LAG_DAILY_REFRESH` default true; the second controls only this extra dispatcher. Both also respect `INTELLIGENCE_ENABLED`. Weekly Saturday training and successful-backfill rebuilds continue and include lead/lag when enabled. Existing M4 models need one rebuild because the pattern validation protocol changed; versioned generation keys allow upgrade redispatch even within the same week. See [M4.1 upgrade and evidence contract](CLI.md#m41-cross-exchange-leadlag-and-m4-completion).

## M4.2 dashboard recording and discovery

Apply the dashboard migration and rebuild frontend assets before serving the new dashboard or running its schedules. Keep the existing scheduler and intelligence worker, and add a **separate signals worker cron**. `trademinator:dispatch-market-signals` runs every 15 minutes and recovers missing inference on `INTELLIGENCE_SIGNALS_QUEUE` (default `signals`). When `QUEUE_CONNECTION=redis`, the signal connection defaults to `redis-signals`; its separate reservation timeout prevents the long training reservation from delaying signal redelivery after a worker crash.

```cron
# Redis deployment: the positional redis-signals connection is required for its 1200-second reservation.
* * * * * apache cd /path/to/trader-server && /usr/bin/php -d memory_limit=512M artisan trademinator:queue-work redis-signals --queue=signals --slot=1 --stop-when-empty --max-time=50 --timeout=900 --memory=384 --tries=2 >> storage/logs/signals-cron.log 2>&1
```

Use signals on redis-signals. The owner queue backlog controls its reservation with a minimum of 1200 seconds.

Recorder jobs allow **900 seconds**, up to two attempts and a 60-second retry delay for retryable failures. A hard timeout fails the job terminally. One pending unique job per market remains locked throughout queue waiting and execution; success or terminal failure releases it for the next scheduled dispatch. The dispatcher also shares a guard with [legacy backlog recovery](CLI.md#trademinatorrecover-signal-queue) and skips safely while recovery holds it. The UI retains actual source/recording times and never invents decisions for missed intervals.

`DASHBOARD_SIGNALS_ENABLED=false` pauses dispatch and queued recorders; `INTELLIGENCE_ENABLED=false` also pauses them. Jobs recheck active subscribers and use the current selected period. Recording is shared per market, not per user. Historical journal rows remain when a user unsubscribes, but dashboard access requires their active subscription. A Server signal and a subscription never send an order; actual Client execution is Unknown until M5 reporting exists.

`trademinator:refresh-market-discovery` runs hourly at minute 10 in the scheduler background and holds a shared cache lock for up to 15 minutes. It does not use a queue worker. `DASHBOARD_DISCOVERY_ENABLED`, `COINGECKO_ENABLED` and `COINGECKO_API_KEY` control optional discovery. A default refresh makes at most 15 CoinGecko HTTP requests across all users, with the existing client timeouts; review your provider quota. Failure keeps previously cached data only while its source timestamps remain within two hours. Discovery creates no feeds, subscriptions or canonical training snapshots. The existing hourly `collect-market-context` schedule remains unchanged.

After deployment, check `php artisan schedule:list`, the signals and intelligence worker logs, `php artisan queue:failed` and the dashboard's latest recorded/source times. The scheduler's timetable is not a worker heartbeat. For an immediate observation, use the dispatch/drain examples in [CLI.md](CLI.md#trademinatordispatch-market-signals). The [M plan](M-PLAN.md) documents the user-facing acceptance contract.

## M4.3 archive export and verification

The Laravel scheduler runs `trademinator:archive-eligible-tickers` Thursday at **04:10** in the application timezone using `onOneServer()`, `withoutOverlapping(120)`, and `runInBackground()`. It exports and verifies complete monthly ticker shards older than `ARCHIVE_AFTER_DAYS`. It never prunes hot rows.

At **04:40** daily, `trademinator:prune-portable-archives` runs as a background Artisan command using `onOneServer()` and `withoutOverlapping(60)`. It removes expired temporary multipart transfer files and associated database metadata based on `ARCHIVE_PORTABLE_RETENTION_HOURS` (default 24); it does not delete permanent archive shards or hot ticker rows. This cleanup does not depend on an `archive` queue worker. You can run it manually using `php artisan trademinator:prune-portable-archives`.

No daemon is required. Keep the existing once-per-minute `schedule:run` cron and ensure `ARCHIVE_PATH` points to durable shared storage when multiple application nodes must read the same cold-history tier.

## Candle-level Server decision charts (October 2026)

The feature dispatcher checks every 15 minutes alongside live ingestion; the dedicated
`signals` worker above drains `trademinator:dispatch-market-signals` jobs independently
of training. Each recorder processes
up to six new completed source candles per run, records the original model and
raw Action/Outcome KNN verdicts, and never backdates its recording time.
If the model was not yet published at a source candle's close, the job records
an abstention rather than inventing a historical trading action. Signals remain
immutable. Supported repeated BUY/SELL signals are stored per candle even when
`is_change=false`; `is_change` is only for the notification timeline.

Worker settings: `RecordMarketSignal` allows 900 seconds. Its unique lock has no
waiting-time expiry and is released on success or terminal failure. Keep the
dedicated `redis-signals` worker at `--timeout=900` and its `retry_after` at least
1200 seconds. The shared Redis/Laravel cache
keeps exchange OHLCV windows for 45 seconds when recent or 10 minutes when historical.
User-specific Human Training labels and Client activity are never cached in that
shared key. No chart endpoint performs live inference.

Deploy: `php artisan migrate --force`, rebuild Vite assets with
`npm run build`, refresh configuration with `config:clear` / `config:cache`, and verify
`php artisan schedule:list`, the `features` worker, the `intelligence` worker and
the dedicated `signals` worker. Follow the targeted recovery procedure for a legacy
mixed queue before restarting its intelligence and signals consumers.
