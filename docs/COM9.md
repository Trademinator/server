# COM9 activation

Deploy both COM8-based patches and run migrations. Preview with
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
