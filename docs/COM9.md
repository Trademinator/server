# Commercial activation and recovery

## Existing credit installations

If the credit model is active and F1 through F4 are installed, preserve the database, wallets and Client identities. F5 adds isolated acceptance tools. F6 updates the operating contract. Neither requires a schema migration, provider change or repeat activation. Check the read-only cutover preview and the [diagnostic commands](CLI.md#trademinatorcommercial-doctor) if status is uncertain.

## Credit lifecycle

The informational site can display the public package catalogue. Authentication, agreement changes, receipts, credit accounting and intelligence access belong to the Server. Local execution and exchange credentials stay with the Client.

1. Choose an active, ready fallback. A free customer can normally switch once every 24 hours. A permanent delisting permits replacement. A funded customer can change it immediately. The fallback gets first renewal priority.
2. A verified one-time or recurring capture issues credits once. Match provider, environment, reference, currency and total. Never infer payment from a browser return or a webhook alone. A paid package does not itself authorize an exchange order.
3. Consume promotions, owner grants, compensation, recurring purchases and one-time purchases in that order, oldest first within a source. Preserve entries, original lots and allocations. A refund revokes the applicable credits and records unrecoverable consumption separately.
4. Each eligible exchange and pair uses one credit per paid hour, including the fallback. Eligible partial activation includes the remainder of the UTC hour before the paid hour. The default rolling bonus window is 24 hours. A 10:20 activation with a bonus buys through 12:00 UTC. Reconnecting at 11:30 does not buy the same hour again.
5. Renew online eligible markets in priority order. Already purchased time survives a zero wallet balance. After expiry the free fallback retains paper access. Stop or explicit shutdown disables renewals. Missing presence reaches the default offline boundary at 3,600 seconds. Returning later cannot create charges for missed hours.
6. A delayed renewal can preserve a verified continuous start for up to 60 seconds. Record actual execution separately. The [three-second permission rule](API.md#commercial-session-and-ownership) is much shorter. Neither allows an override of commercial restrictions.

## Voluntary refunds

One free paper market is available for evaluation. Only confirmed payment fraud qualifies for a voluntary refund. An owner must verify the purchase, document the evidence or case reference and explicitly confirm fraud in Billing. Never include payment credentials. A duplicate charge report requires investigation and reconciliation. A dispute outcome does not authorize refunds of other purchases.

Restart commercial queue workers when deploying this policy. Unsubmitted legacy requests move to review. Check the provider record before taking any further action, especially after a timeout. Requests with provider references continue to be tracked. Mandatory reversals, credit notes and credit adjustments still follow verified provider records. Retain previously accepted disclosures when reviewing earlier purchases.

## Monitoring and recovery

Run Laravel scheduling every minute and supervise the dedicated `commercial` queue. Keep Redis private to the Server. The SQL ledger and policy revision remain authoritative. A commercial restriction invalidates previous cached authority. When permission cannot be determined, withhold actionable intelligence.

Check **Owner → Commercial → Commercial diagnostics**. The default view shows review cases. Filter by account UUID, category or status to inspect retrying items, warnings, unverifiable evidence, resolutions and recent recovery activity. The monitor checks service health each minute, emergency state every five minutes, billing and due payment retries every 15 minutes, and ownership, changed wallets and payment checks hourly. Full audits run Sundays at 03:00 UTC.

| Symptom | Recovery and verification |
| --- | --- |
| Missing or delayed payment | Let automatic reconciliation check fresh provider evidence. The recovery monitor makes up to three attempts with at least 15 minutes between attempts. Never resubmit an uncertain charge or manually issue duplicate credits. Review unresolved cases against the original receipt and provider reference. |
| Failed recurring collection | Collection retries on days 1, 3 and 7 are separate from reconciliation. A late success prevents another collection. Final failure suspends recurring billing and preserves existing credits. |
| Balance mismatch | Run doctor for the account and compare the consumption report against the immutable entries. The monitor rebuilds derived balances only when evidence agrees. Preserve contradictory history for investigation. |
| Missing intelligence | One compensation credit requires a fully unavailable paid hour with 60 consecutive, same-period minute samples. Any healthy sample rules it out. Missing samples alone establish no entitlement. Check the availability scheduler before investigating a claim. |
| Dispute or partial cancellation | Verify Server holds immediately. Check outstanding receipts and the exchange. A modified or disconnected Client can leave orders open. Clear only the dispute hold on a seller win. A customer win closes the account. Follow [emergency recovery](M6-F2.md). |
| Stale worker or scheduler | Inspect heartbeats, queue backlog and failed job identifiers. Restore the affected process and verify the next run. Inspect committed payment and ledger state before retrying a job. Never restore only the wallet or flush unrelated Redis data. |
| Notification failure | Check the stored warning and mail worker. Mail uses four attempts with delays of 60, 300 and 1,800 seconds. Verify delivery status before resending. |

Use [commercial acceptance](CLI.md#trademinatorcommercial-acceptance) in a separate test checkout. It does not validate production provider configuration.

## First activation only

Deploy matching Server and Client versions and run pending Server migrations. Preview with
`php artisan trademinator:commercial-cutover`. Review provider modes, active sandbox agreements,
unspent units, wallet coverage and missing fallbacks. Keep sandbox enabled during testing.
Review package prices, currencies, tax rules, document versions, webhook delivery, queue and scheduler health.

Back up the database and quiesce account and payment writes, including scheduled workers.
Run `php artisan trademinator:commercial-cutover --apply --owner=OWNER_UUID` once.
This deletes legacy paid plans, old plan grants and legacy payment references. The current Free row
remains for account foreign keys. Credit package receipts and ledgers are separate. A retry fills
missing wallets without repeating cleanup. Restore a coordinated backup to undo activation.
Run commercial-doctor and preview again. Resume workers. Users with no fallback must select one
before new hours are charged. Use owner credit grants for initial balances.

## Later production switch

Stop new sandbox checkouts, cancel sandbox recurring agreements, drain and reconcile provider events,
then disable both sandbox providers. Never reuse sandbox mandates. Require fresh live checkout consent.
Preview with `php artisan trademinator:commercial-cutover --sandbox=preserve`. Add repeatable
`--user=UUID` to restrict scope. With no user filter all remaining sandbox purchase balances are selected.
Add `--owner=OWNER_UUID --apply` to convert to internal grants. Use `--sandbox=reset` to discard
remaining sandbox units. For selective gifts, preserve selected users first and reset the remainder.
Each wallet commits independently. Resolve frozen accounts separately and rerun after interruptions.
Verify zero remaining sandbox units before enabling live providers. No command enables live billing.
