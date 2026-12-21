# Skipping unchanged accounting replay

Normal reconciliation ingests the fresh exchange evidence, then calls
`Accounting::rebuildIfChanged()`. It reuses a completed projection only while the
account's financial rows and derived allocations remain unchanged. Fresh wallet
comparison, movement review, uncertain-order resolution, checkpoint checks and
reconciliation readiness still run. A balance mismatch still blocks readiness.

`Accounting::rebuild()` remains an unconditional full replay. Recovery, hard-point
verification, historical expansion, transfer propagation and weekly audits retain
their explicit reconstruction calls. Changed history still replays the whole
account because shared currencies, fees and transfers can affect other markets.

## Invalidation and lifetime

The connection installs SQLite TEMP triggers on accounts, markets, orders,
operations and allocations. Changes advance a small per-account counter. Exact
SQL no-op updates do not. Account labels, observation timestamps, wallet totals
and reconciliation readiness fields are excluded; those are checked separately.
Other ledger changes conservatively invalidate the projection, including metadata,
cost basis, FX evidence, market definitions, baseline lots and deleted output rows.

Successful replay markers include the counter, SQLite `data_version` and profit
package identity. External commits invalidate reuse even if the writer did not
advance the application's financial revision. This conservatively includes
external commits affecting other accounts. A normal local write to another
account does not invalidate an unrelated projection.

The decision runs inside the financial write transaction. TEMP markers roll back
with transactions and savepoints, including installation of the tracking tables.
They contain no historical row cache, are absent from persistent snapshots and
backups, and disappear when the connection closes. A restarted Client performs a
full replay before it can skip another one. Cooperative audit replay does not
publish a reusable marker.

## Inventory preview

After completeness and movement-review checks, an identical incoming batch and
policy can reuse a successful inventory validation while the live ledger remains
unchanged. The fingerprint streams the incoming batch; it does not load or hash
the stored account history. It includes exchange-specific validation evidence.
Only `at_ms`, `since_ms`, `balances` and `quotes` are excluded, because they are not
inventory-ingestion inputs. If ingestion begins using another such field in the
future, its exclusion must be removed.

Status reports `stage: unchanged` and `reused: true` when no scratch database is
opened or replayed. The retained preview path is diagnostic, not financial
authority. Reuse belongs to the current Reconciler instance, and failed previews
are never recorded as successful. A newly applied batch may change the live
ledger after its preview, so one more full preview can be needed before reuse.

## Scope and validation

This change removes unchanged accounting and scratch-ledger replay. It does not
make ingestion, balance calculation, market-state calculation or checkpoints
incremental. No schema migration, Composer dependency update or frontend build is
required. Restart the daemon when ready to load the new code.

Run from the Client checkout:

```sh
php tests/m3-accounting-replay.php
php -d memory_limit=512M tests/m3.php
php tests/m3-financial-preparation.php
```

The dedicated regression suite observes allocation deletions, rather than merely
checking identical final balances. It covers no-op sync, fresh balance failure,
late history, funding and basis changes, output deletion, external SQL commits,
transaction/savepoint rollback, cold restart, explicit replay, and preview reuse
and invalidation. Existing transfer, currency-role, profit, movement-review,
inventory, M1 ledger/hard-point/simulation and weekly-audit suites also passed
during patch preparation. The M3 fixture includes 10,000 events.

The wider Kraken exchange-reader and M6.1E model suites could not run completely
in the preparation environment because full CCXT and Rubix dependencies were
unavailable. The daemon IPC suite was blocked by its Unix-socket restriction.
No real exchange requests or orders were used for validation.
