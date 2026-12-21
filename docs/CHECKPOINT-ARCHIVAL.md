# Checkpoint archival and compaction

Every qualifying checkpoint remains reconstructible. Schema 8 adds
`checkpoint_archive` to `client.sqlite`; old checkpoint payloads move there in
the same SQLite transaction that removes their active rows. The latest
checkpoint for each market always stays in `checkpoints`. Financial history,
balances, acquisition lots, open orders and reconciliation rules are unchanged.

Each archived record retains its original ID, account, market, financial
revisions, timestamp, state JSON, wallet JSON and reconstruction references,
including predecessor checkpoint IDs. Identity metadata remains indexed and
the original row is stored losslessly with a SHA-256 digest. PHP zlib compresses
payloads when doing so saves space; otherwise the original JSON is stored.
Keep zlib available when moving a database that contains compressed records.

## Work and memory limits

A successful new checkpoint triggers one compaction pass for its market inside
the existing checkpoint transaction. An unchanged sync creates no checkpoint
and performs no compaction. There is no new timer or full-history verification
in the daemon loop.

A pass moves at most 32 records, targeting at most 4 MiB of uncompressed row
JSON. A first record larger than that moves alone so legitimate large records
are never discarded or stranded. The implementation holds only a batch plus
the next examined record; memory and time can still scale with an individual
large checkpoint. There is no retained PHP history cache. Newly generated
history normally leaves one active row per market; older backlogs drain over
multiple passes. Restoring an account performs only one initial bounded pass.

Readiness still queries the latest active checkpoint directly. Checkpoint IDs,
currentness, wallet reconciliation and T1 eligibility are never taken from an
archived state or cached readiness verdict. Compaction does not increment
financial revisions, change an unchanged approval token or authorize trading.

`Ledger::checkpointHistory()` reads both stores in one SQL read snapshot.
`accountSnapshot()` retains its existing complete `checkpoints` array format.
These explicit full-history operations still allocate memory proportional to
the history requested. Compression reduces storage; it does not impose an age
limit or stop total historical storage from growing. SQLite reuses freed pages
and the file may not immediately shrink. No automatic `VACUUM` is introduced.

## Hard points and backups

M1 T0/T1 capture and recovery include complete checkpoint history. A physical
move between active and archived storage does not change the logical snapshot
or its digest. Approved T1 promotion clears captured history from both stores
only after permanent hard-point files are published, then creates the existing
fresh baseline checkpoints. The existing pending-intent recovery protocol still
handles a crash between database commit and pointer publication.

M3 H1 capture and approval preserve the same complete history. Promotion removes
only its captured prefix from both stores. Checkpoints created after capture
remain available, including any that were subsequently compacted. Existing
balance, lot and readiness checks still run during promotion.

Whole-database backups contain the archive table. Old permanent hard points and
schema-7 snapshots remain readable and recoverable. Recovery continues to clear
historical reconciliation approval and requires fresh exchange readiness checks.

## Apply and maintain

This patch follows the paper archival patch. Stop the Client and its workers
before applying it; all processes opening this ledger must use the updated
code. Then, from the Client checkout:

```sh
git apply --check Trademinator-Client-Checkpoint-Archive.patch
git apply Trademinator-Client-Checkpoint-Archive.patch
php -d memory_limit=512M tests/m1.php
php -d memory_limit=512M tests/m3.php
php tests/m2-storage.php
php tests/m3-schema4.php
php tests/m3-schema5.php
php tests/m3-schema7.php
php tests/m3-transfer-labels.php
php tests/m3-accounting-replay.php
```

Restart normally after the checks pass. First writable open creates and fully
verifies a pre-migration backup, then applies the additive schema-8 migration.
It does not compact the entire legacy backlog during migration. Older Client
binaries reject schema 8; rolling back code requires restoring the matching
pre-upgrade database backup. No Composer or npm dependency update is needed.

To compact an idle account or accelerate an old backlog, keep the Client stopped
and run one bounded pass:

```sh
php bin/client.php checkpoint-compact --config=config.local.json --account=YOUR_ACCOUNT_UUID
```

The command uses the existing exclusive daemon lock and runs hard-point recovery
before maintenance. It returns the number moved as `archived`. Repeat until it
returns zero; a nonzero pass can be smaller than 32 because of the byte budget.
The newest checkpoint is always excluded. Normal operation needs no cron job.

## Preparation checks

The dedicated archival and migration suites passed 50 checks. Existing M1 ledger,
cache, hard-point, backup and simulation suites, M2 storage migration, M3 schema
and transfer-review regressions, accounting replay, and the M3 10,000-event
reconciliation suite also passed. H1 tests include rollback and preservation of
both active and archived post-capture checkpoints. Tests used synthetic data and
no exchange requests or real orders.

The preparation environment denies native Unix sockets: the daemon suite passed
14 non-IPC checks with its explicit unavailable-IPC option; native IPC lifecycle
must be tested on the target with the normal `tests/m1.php` command above. Full
exchange-client and model suites were not run; preparation used the required
locked dependency subset.
