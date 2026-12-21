# Live cycle-event archival

The live execution journal now stores older resolved cycle events in compressed
blocks inside `live/live-orders.sqlite`. Every original event sequence, account,
exchange, symbol, slot, phase, order list and timestamp is retained. This changes
storage and reporting; it does not submit/cancel orders or change the financial
ledger, balances, acquisition lots, authorizations or Main/Backup relationships.

## Eligibility and recovery

All events in each market's current slot stay in `market_cycle_events`, regardless
of phase. An older slot becomes eligible only when its last event is `complete`
or `awaiting_evaluation`. Older slots ending in `uncertain`, `reconciling`,
`reconciled`, `submitting_main` or `submitting_backup` remain active. Events with
no matching current market-cycle record also remain active for review.

Cycle-event archival never changes `market_cycles`, `managed_orders` or `clustered_backups`.
The separate [managed-order archival](MANAGED-ORDER-ARCHIVAL.md) pass now runs in
the same journal transaction with its own eligibility and batch limits.
The existing interrupted-Backup lookup and shared-currency uncertainty checks
continue to use active recovery evidence. SQLite AUTOINCREMENT continues past
archived sequences. No event is removed by age or a history-retention limit.

## Atomic batches and migration

Each successful journal mark performs one maintenance pass in the same SQLite
transaction as the current-cycle update and new event. Archive payloads, lookup
indexes and active-row removals either all commit or all roll back. Normal live
execution performs this work in its existing worker; there is no new daemon timer.
Offline maintenance uses the same transaction and the existing daemon lock.

A pass backfills at most 64 legacy event rows into the order lookup index and
archives at most 64 eligible event rows. Each stage targets at most 4 MiB of raw
row JSON. A single oversized first row moves alone, preserving its full contents.
The backfill batch is released before staging the archive batch. Memory is bounded
by those batch budgets plus the largest examined record and encoding overhead;
an individual large record or order timeline can still require more memory.

Cycle-event archival introduced `PRAGMA user_version=1`; managed-order archival
advances the journal to version 2 without rewriting cycle-event archives. Initial setup creates
new empty archive/index tables and one index on existing cycle events. Building
that SQLite index is a one-time operation proportional to existing history, so
run the maintenance command while stopped before restarting a large installation.
Payload indexing and archival then proceed in bounded passes; there is no bulk
payload rewrite during schema setup. Old, unindexed journals remain readable.

New events are indexed immediately. A durable backfill cursor advances over
legacy rows transactionally. Reads combine indexed events with an exact-order
SQL filter over the remaining unindexed tail, without duplicate events. Until
backfill finishes, that legacy fallback can still scan old rows in SQLite.

## Complete timelines with scoped reads

The order-history page uses an account/exchange/symbol/order index. Active event
rows and archived blocks containing the displayed orders supply their complete
client timelines. Shared blocks may contain other events, but each block has the
same archival batch bound. Payload digests are verified when blocks are decoded.
A damaged requested block causes an error rather than an incomplete timeline.

Earlier pages and the next-page lookahead use event counts, encoded byte sizes
and latest timestamps. Their archived timeline payloads are not decoded. This
preserves the existing 20-order / 400 kB page boundaries, chronological event
ordering and individual-order lookup. A single order exceeding the existing
response budget still reports `history_order_too_large`; its history is retained.
All journal reads for a page share one SQLite read transaction, including across
concurrent compaction. Managed-order identities are queried by exact order too.

Financial hard-point ancestry and source-order projection retain their existing
behavior; they are not replaced by a new financial pagination model. Orders moved
into permanent hard points still obtain their complete live-journal timelines.
Profit reports and recent matched-sales projections skip client phase timelines
because those computations use financial fills and allocations instead.

## Installation and maintenance

Stop the Client and its workers. Keep a backup of the complete instance directory,
including `live/live-orders.sqlite`; the M1 `client.sqlite` backup alone does not
contain the live journal. Apply the patch from the Client checkout:

```sh
git apply --check /tmp/Trademinator-Client-Cycle-Archive.patch
git apply /tmp/Trademinator-Client-Cycle-Archive.patch
php tests/m5-cycle-archive.php
php tests/m6-cycle-history.php
php tests/m5.php
php tests/m5-financial-handoff.php
php tests/m5-worker.php
php tests/gplus-history.php
php tests/gplus-performance.php
```

Initialize and compact the existing live journal while the Client is stopped:

```sh
php bin/client.php cycle-compact --config=config.local.json
```

No account UUID is required. The command covers all accounts in this instance's
live journal. Repeat until both `indexed` and `archived` return zero, then restart
normally. Zero means no more eligible work; current, unresolved and orphaned
cycles intentionally remain active. A paper-only instance without a live journal
returns zero and does not create one. Future live cycles compact automatically.

All processes reading this journal should use the updated code. Older readers
do not combine active and archived timelines; restore a matching pre-upgrade
journal backup before rolling back code. Keep PHP zlib available for journals
with compressed blocks. No Composer dependency update or frontend build is needed.

This is lossless archival, not deletion. Archive blocks and their lookup indexes
continue to grow. SQLite reuses freed pages; the journal file may not shrink
immediately. There is no automatic `VACUUM` or removal of financial history.

## Validation

The two new suites passed 60 checks covering exact historical reconstruction,
current/unresolved/orphaned evidence, rollback, bounded backfill and archival,
oversized records, restart, concurrent read snapshots, order-scoped lookups,
20-order and byte-limited pages, corruption isolation, and permanent hard-point
order timelines. The M5 execution suite passed 210 checks with the locked CCXT
fork, without exchange requests or real orders. Financial handoff, worker,
strategy provider, two-order lifecycle, history, profit, performance and protocol
regressions also passed. All Client PHP files passed syntax checks.

Focused tests are also available as `composer test:cycle-archive` and are included
in `composer test` and `composer test:m5`.
