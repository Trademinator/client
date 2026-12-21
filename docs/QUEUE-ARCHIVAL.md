# Queue-estimate archival

The live `positions` and paper `origins` tables in their respective
`queue-estimates.sqlite` files now archive older estimates without losing their
original values. Archives remain in the same SQLite file as the active records.
Live records retain the exact `initial` and `current_json` strings, original
model/decision metadata and last observation timestamp. Paper records retain
simulation identity, original ETA and original quantity ahead.

## Eligibility and limits

Live estimates qualify only when the matching managed identity is already in the
verified managed-order archive and its market is complete or awaiting evaluation.
The managed archive supplies the previous patch's reconciliation, parent and
recovery protections. Missing financial orders, elapsed time and expired
estimates are not closure evidence. Unknown/unmanaged IDs remain active.

Paper origins qualify only when an exact order in the same simulation has been
preserved in the paper state archive with a terminal status and closure time.
Active paper state, open orders, missing IDs and unidentified/retired simulations
are not inferred closed. This deliberately leaves some otherwise historical
estimates active until the existing financial/paper archival establishes evidence.
There is no new exchange polling or full historical reconciliation.

Each maintenance pass scans at most 64 keys per table and processes at most 4 MiB
of raw row JSON. Durable composite-key cursors use the existing primary-key
indexes and wrap across protected prefixes. Oversized legacy payloads remain
active; their size is checked in SQLite before PHP loads them. Archive payloads
are individually compressed where useful, with a plain JSON fallback and a digest.
There is no history-sized PHP collection or persistent cache.

Archive insertion, active-row deletion and cursor advancement share one writer
transaction. The live and paper databases have separate atomic transactions;
there is no claim of atomicity across databases. Eligibility uses read snapshots
of the source journals. These moves change reporting storage only and never
write to those journals, financial balances, lots, trading readiness or replay.

A later observation restores the archived estimate atomically before updating.
Live updates retain the original observation and change current metadata only
for a strictly newer timestamp. Paper duplicate observations retain the first
ETA/ahead values, including after archival. Reused IDs in a different account,
market or simulation remain independent.

## History reads

Queue lookups combine active and archived records in one exact-key SQL statement,
so a concurrent move cannot create a missing-record window. Legacy queue databases
remain readable without migrations. Paper order history no longer collects every
origin for the simulation: it prepares an exact `(simulation, order_id)` lookup
and reads each order as it is projected. Symbol/order filters precede that lookup.
Live history and dashboard queue lookups use account, symbol and order identity.

Requested corrupt archives produce an explicit history error; unrelated archives
are not decoded. Optional dashboard telemetry remains nonessential to trading.
Original live model metadata retains the existing owner-only access rules.
Financial hard-point history uses the same queue reader as current financial
orders. This change scopes queue-estimate reads; it does not replace the existing
financial/paper-history reconstruction or pagination architecture.

## Apply and maintain

Stop the Client and its workers before applying, run the tests, then restart all
readers/writers with the updated code. Old code does not read queue archives.
Migration adds empty archive/cursor tables on first write or maintenance; it does
not rewrite the complete history. No dependency update or frontend build is needed.

Automatic bounded maintenance runs in the existing background valuation worker
when its existing maintenance gate permits it, independently of a browser. No
new timer or daemon-thread history scan is added. Instances without those worker
runs can use the offline command while stopped:

```sh
php bin/client.php queue-compact --config=config.local.json
```

It takes the existing daemon lock, handles both tables, and creates no telemetry
databases for absent histories. `scanned` and `archived` counts describe one pass.
A zero archive count can mean protected records or cursor wrap, not an empty
history. Do not infer that unproven records are disposable.

Keep both queue-estimate database files with complete instance-directory backups.
This retains historical evidence permanently, not a cap on total disk use. SQLite
reuses freed pages; no automatic VACUUM or physical file-size reduction is promised.

```sh
composer test:queue-archive
php tests/gplus-history.php
php tests/m4-archive.php
php tests/m5-managed-archive.php
```
