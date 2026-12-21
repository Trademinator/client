# Paper history archival

Paper execution now reads a compact active state. Historical data remains available
for replay, event export, reports, order history, matched BUY/SELL views and profit
calculations. Real-account accounting in `client.sqlite` is unaffected.

## Storage and scheduling

`paper/paper.sqlite` contains two additional tables: `archived_events` and
`archived_state`. Payloads are compressed with PHP zlib when it produces a smaller
record; otherwise they are stored verbatim. Reads validate the original payload
digest. Keep zlib available when moving a database containing compressed records.

Archival runs inside the paper worker's existing writer gate and SQLite transaction.
Archive inserts, removal from active storage, the resulting state and newly applied
events commit or roll back together. It does not run on the main daemon thread.
No external archive files or cross-database commits are involved.

A pass runs after at least 256 new committed events. Each pass moves at most 512
records and 4 MiB of uncompressed payload per history kind and for the event stream.
Individual records larger than 1 MiB remain active. This bounds the additional
archival work; decoding and examining an existing large state still costs memory
and time until its backlog has been compacted.

- The latest 12,000 events remain in `events`, preserving the tournament replay
  tape's existing lookback. Events since the last pass and legacy backlog can add
  to this count; it is a retained minimum, not an immediate hard cap.
- Active state keeps all pending, open and cancelling orders, their parent chains,
  and orders referenced by pending cancellation or retention decisions.
- All unspent acquisition lots and all lots referenced by retained orders remain
  active. Numeric lot positions, order/fill identities and order iteration order
  are preserved. Compaction never releases funds or changes financial values.
- The last 128 fills, decisions and gaps remain active, plus the latest decision
  and gap for each market. Paused state, books, candles, pending actions, campaigns,
  FX information, balances and live-observation counters are retained unchanged.
- Event IDs and their digests remain permanently indexed, including in the archive.
  An exact retry is ignored; different content under an existing ID rejects the
  entire batch.

`Store::activeRun()` supplies execution with compact state. `Store::run()` restores
the complete historical state under one SQLite read snapshot. Full historical
reports still require memory proportional to the requested history. Live inventory
and truly open positions can also grow; they are never discarded to meet a cap.

This is lossless archival, not deletion. The archive and its ID indexes continue
to grow. SQLite reuses freed pages, so the database file need not shrink immediately.
There is no automatic `VACUUM`, retention expiry or truncation of financial history.

## Apply and maintain

Stop the Client and its paper workers, apply the patch and run the tests below,
then restart normally. Existing runs migrate automatically when opened and compact
as new events arrive. All processes accessing this paper database must use the
updated code; an older binary does not understand compact state. No Composer or
npm dependency change is required.

```sh
git apply --check Trademinator-Client-Paper-Archive.patch
git apply Trademinator-Client-Paper-Archive.patch
php tests/m4-archive.php
php tests/m4-store.php
php tests/m4.php
php tests/m61c.php
php tests/gplus-history.php
php tests/gplus-profit.php
php tests/gplus-performance.php
```

An optional bounded maintenance pass can compact an idle run or accelerate an
existing backlog. It uses the same writer gate and is safe with updated workers:

```sh
php bin/client.php paper-compact --config=config.local.json --run=YOUR_RUN_ID
```

The output contains cumulative archived state counts and the last compaction
sequence. Repeat as needed for a large backlog. Normal execution needs no cron job.
Keep the complete SQLite database in backups; the archive tables are part of it.
Before rolling back to older code, restore a backup from before the first compaction.
