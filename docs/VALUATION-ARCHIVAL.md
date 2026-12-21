# Lossless valuation archival

`valuations.sqlite` now keeps recent observations in `valuations`, the latest
observation per scope in `current`, and older observations in compressed
`valuation_archives`. Scope continues to include mode, account and paper
simulation identity. All original timestamps, wallet digests, event flags, USD
values (including nulls) and raw wallet/market-price payloads are retained.

The former hourly downsampling deleted selected historical observations. It is
replaced by lossless archival: no additional observations are discarded. Data
already removed by an older release cannot be reconstructed by this patch.

## Eligibility and bounded work

A sample can move when it is more than 24 hours old and is not the scope's
current observation. `current` stays unchanged, including for stopped accounts
or simulations. Retaining this observation lets a later wallet change preserve
the exact before/after pair even after a long pause.

Each pass examines at most **128 candidate records**, and archives at most
**4 MiB of uncompressed serialized records**. Protected rows count toward the
scan limit. A persistent `(timestamp, scope)` cursor prevents a protected prefix
from starving later samples. The cursor wraps in a separate finite pass so newly
eligible or backdated observations are revisited. Selection uses a time index,
with no historical window functions or history-sized PHP collection.

Oversized legacy records remain intact in the active table and are reported as
`oversized`; they do not block later records. A pass stops before the next normal
record would exceed its byte budget. Archive insertion, active deletion and cursor
advancement share one SQLite writer transaction. A failure or interrupted worker
leaves either the complete committed move or the original records.

The additive migration creates empty archive/cursor tables, identity guards and
one time index. Building that index is a one-time operation over existing rows;
subsequent maintenance passes use bounded index seeks. Migration does not move
the backlog or rewrite observations.

## Reporting and subsequent observations

Range reads apply scope and date filters to both stores before decoding, using
one SQLite read snapshot. The existing `current` observation is included once.
Historical currency conversion uses the same inclusive lookback window and
latest-at-or-before rule as before; later prices and unavailable prices are not
substituted. Old valuation stores remain readable without migration.

Wallet-change pairs remain logically complete even when a batch boundary leaves
one member active and the other archived. Atomic moves and snapshot reads prevent
a missing-record window. Subsequent writes are archive-aware: revisiting an
archived timestamp restores it before applying the existing upsert semantics,
inside the observation transaction. Current-only observations between periodic
samples still become the before-event record when the wallet changes.

Checksums validate requested archived evidence. Corrupt requested evidence causes
an explicit report failure; unrelated scopes and dates are not decoded. Exact
raw payloads preserve historical prices, source timestamps, free/used balances,
missing-value evidence, daily extrema and the inputs used for returns and fees.
No financial ledger, acquisition lot, open order or readiness state is changed.

Reports still calculate over the requested history. This patch scopes archive
reads and streams decoded rows; it does not place an artificial cap on a user's
requested reporting period or change the reporting formulas.

## Scheduling and operation

The existing background valuation worker runs one bounded pass after each
valuation job when host resources permit maintenance. It no longer waits for the
hourly flag used by other maintenance tasks. There is no new timer or process and
no archival/compression work in the daemon loop. Backlogs drain over successive
passes; recent samples, pinned heads and oversized records remain active.

Stop the Client and its workers before applying, then restart with the updated
code. Old code does not read valuation archives. No financial schema migration,
dependency update or frontend build is required. Archive installation happens
automatically on the next writable valuation-store open.

```sh
composer test:valuation-archive
php tests/gplus-performance.php
composer lint
```

An optional manual pass while the Client is stopped:

```sh
php bin/client.php valuation-compact --config=config.local.json
```

The command respects the instance lock and reports `scanned`, `archived`,
`bytes`, `pinned`, `oversized` and `wrapped`. Zero archived rows alone does not
prove that the backlog is empty: a pass can visit only protected records.
`wrapped=true` marks the end of one cursor traversal; later passes start again.

The archive and cursor live in the same valuation database, so retaining that
SQLite database retains all valuation history. This does not change the coverage
of the separate financial backup system. SQLite can reuse freed pages; the file
need not immediately shrink. No `VACUUM` or expiry-based history deletion runs.
