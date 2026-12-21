# Managed-order and cluster-marker archival

`managed_orders` and `clustered_backups` now have lossless archival in the same
`live/live-orders.sqlite` database. Each archived identity retains all original
fields, its cluster flag and the reconciliation receipt that established closure.
No financial rows, balances, acquisition lots, authorization gates or readiness
checks are replaced by these receipts.

## Eligibility

Existing M5 reconciliation examines at most 64 managed identities per snapshot.
Only an explicitly terminal order in that fresh, complete, successfully applied
M3 snapshot can obtain a receipt. The exchange order ID, account, exchange,
symbol, LIMIT type, side, price and any supplied client ID must match. Terminal
means `filled`, `cancelled`, `expired` or `rejected`. An elapsed evaluation deadline,
a missing open-order entry, a `history_only` summary or a READY account alone is
insufficient. Generation checks run before and immediately before committing the
receipts. Failed reconciliation produces no new eligibility.

The receipt records the managed identity fingerprint, terminal status, snapshot
time, account revision and financial generation. It certifies a historical
observation; it never substitutes for current financial verification. The existing
financial lease and account lock cover production receipt capture. Financial
apply and journal receipt commit are separate transactions: a crash between them
leaves extra active rows, never an unsupported archive deletion.

Each completed/awaiting cycle mark considers another bounded archival batch.
Uncertain, submitting, reconciling, reconciled or missing current cycles do not
archive managed identities. Every order reference anywhere in the current slot
and every reference in an unresolved older slot stays active. A Main stays active
while an active Backup names it as parent. Orphan cluster markers stay untouched.

Legacy identities acquire receipts only as existing successful reconciliations
explicitly encounter their terminal evidence. This patch does not request extra
historical exchange pages, sweep old hard-point databases or infer closure from
an order disappearing after a hard-point rebase. Consequently some legacy rows
will remain active. A receipt is not an instruction to erase an order immediately.

## Transactions, bounds and reads

A managed archival pass examines at most 64 rows and moves at most 4 MiB of raw
archive JSON. Indexed, account/exchange/symbol-scoped keyset cursors rotate over
active identities, so unproven or protected records cannot starve later rows.
Evidence staging also has row and byte limits. Oversized legacy identities remain
active; SQL checks their lengths before PHP loads their variable-sized fields.
Recovery protection uses the existing order-to-cycle index. If legacy cycle
indexing is incomplete, managed archival defers until the bounded cycle indexing
passes catch up; it does not repeatedly scan raw event history. There is no
unbounded in-memory cache or full-history PHP collection.

Each order's compressed payload (or plain JSON when compression is unavailable),
digest, cluster-marker deletion, receipt deletion, active identity deletion and
cursor update commit together. Automatic moves share the cycle-mark transaction;
any failure rolls back the cycle mark too. Normal execution performs these small
passes in its existing worker. No maintenance timer or exchange polling is added.

Identity readers use an exact composite-key lookup across active and archived
records in one SQLite statement. Order history, including permanent financial
hard-point history, dashboard open/pending orders, role filters and recovery keep
the same identities. Cluster lookups preserve their execution meaning. Requested
archive corruption raises an error instead of silently losing identity or
cluster qualification. Readers do not migrate old journals.

SQLite triggers keep archived exchange IDs reserved against duplicate active
insertion, including `INSERT OR IGNORE`. A cycle reference, renewal, cluster write
or reparenting can restore an archived identity atomically. Backup restoration also
restores its Main; restored or changed identities lose their old eligibility and
must be reconciled again. Remembering a new Backup restores its archived parent.

Archives remain part of the live journal and its existing backup/restore scope.
Historical metadata is preserved permanently, so total disk usage is not capped.
SQLite may reuse freed pages instead of reducing the file's physical size. The
benefit is a smaller active working set, not a guaranteed immediate disk shrink.

## Apply and maintain

Stop the Client before applying the patch and restarting. Schema version 2 adds
empty archive/receipt/cursor tables, duplicate-reservation triggers and an index
on active parent relationships. Index creation is a one-time SQLite operation
proportional to existing managed identities; migration does not bulk-archive them.
The previous Client rejects the newer journal schema rather than ignoring archived
identities. No Composer dependency update or frontend build is required.

Automatic maintenance starts on the next live evaluations. Optional offline
maintenance consumes existing receipts only, one market and one bounded pass:

```sh
php bin/client.php managed-compact --config=config.local.json \
  --account=ACCOUNT_UUID --exchange=bitso --symbol=XRP/USD
```

It respects the daemon lock and live account lock and does not create a live
journal for a paper-only instance. Because cursors wrap and eligibility is
conservative, `archived: 0` is not a promise that every later pass will also be
empty. There is deliberately no unbounded drain loop.

## Validation

```sh
composer test:managed-archive
composer test:cycle-archive
php tests/m5-financial-handoff.php
php tests/m5-strategy-parity.php
```

The new offline suite exercises real M3 financial preparation, failed snapshots,
generation drift, terminal identity matching, protected parents/cycles, crash
rollback, concurrent readers, indexed row/byte bounds, cursor progress, legacy
migration, corrupt archives, duplicate reservations, restoration, dashboard
projection and verified H1 promotion with permanent order-history reads. Fixtures
make no exchange requests and submit no real orders.
