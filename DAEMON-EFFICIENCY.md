# Daemon efficiency — Audit 13 follow-up

This patch targets `4dad00d` (Audit 13). Apply it to that revision, run
`composer test:daemon-efficiency`, then restart the client. The first writable
ledger opening migrates schema 11 to 12 through the existing verified migration
backup barrier. Keep that backup. Do not run older client code against schema 12.

## Behavior

- Market settlement first reads potential changes, then rechecks under its writer
  transaction. A single batch checks outstanding execution and fresh reconciliation
  evidence. Missing evidence keeps the market STOPPING.
- Component status is collected at most once a second in the timer. Explicit live
  status requests remain fresh. Disk status publishes meaningful changes or a
  30-second heartbeat, using compact JSON. Its tick, uptime and sampling timestamps
  can therefore be up to 30 seconds old; they are not readiness authorities.
- Logging keeps an append handle, checks external rotation once a second, and
  rotates on the exact byte/day boundary. Compression remains recoverable.
- Valuations are captured into a separate FULL-durability SQLite inbox. Workers
  start no more than once every 30 seconds. They process at most 64 captures or
  4 MiB per batch (one oversized capture is allowed), and acknowledge each only
  after the valuation commit. Restart/redelivery is idempotent. Wallet-change
  pairs and historical prices remain intact. The inbox intentionally retains all
  pending evidence during worker outages; monitor disk space if a backlog persists.
  Bounded valuation compaction and hourly queue/review archival continue in workers.
- Routine backups, including VACUUM INTO and full verification, run in a supervised
  child. Manifest trade counts come from the captured database. Migration and
  hard-point barriers remain synchronous. Creation/recovery verification and the
  existing scheduled background verification are preserved.
- Chart workers cache public market/currency metadata for one hour, scoped by
  exchange, adapter and CCXT version. Unknown symbols refresh it. The cache has
  at most eight 8-MiB entries and cannot affect execution/qualification metadata.
- Accepted order observations move once from their legacy JSON blob into immutable
  ordered rows. Updates append one row instead of rewriting the complete timeline.
  Old hard points remain readable; logical snapshots include the full original
  history. Order-history reads load observations only for displayed orders.
- Schema 12 adds indexes for allocation lookups, account/market side/time reads,
  filled-order price lookup, operation kinds and open-order settlement. Existing
  M5 journal archival/indexes are retained; no second retention mechanism is added.
- All SQLite durability remains `synchronous=FULL`. Maintenance stays inside the
  client, including the existing Saturday 23:00 bootstrap and activity learning.

## Memory budgets

Defaults: daemon, paper, execution, calibration and maintenance 512M; general
visual reports 384M; charts, valuation, backup and log workers 256M. Use
`TRADEMINATOR_MEMORY_LIMIT_<ROLE>` for an explicit role override, or the existing
`TRADEMINATOR_MEMORY_LIMIT` for a global override. These explicit settings take
precedence over defaults. A PHP command-line/ini limit alone does not override them.

Optional workers reserve from a shared per-data-directory 768M admission budget;
`TRADEMINATOR_BACKGROUND_MEMORY_LIMIT` changes it. Denied optional jobs wait/retry.
An unlimited role cannot reserve within this finite budget. Linux admission also
checks available memory. Critical trading workers retain priority and do not use
this optional pool: this is not a hard cap on total host/process RSS, and separate
client data directories have separate pools. PHP limits do not cover every native
library allocation. Diagnostic warnings report high usage or a rising six-sample
trend, rate-limited to once per five minutes, without financial payloads.

## Validation

`composer test:daemon-efficiency` includes the existing performance/recovery,
archival, maintenance, scheduling, memory, market, execution and visual suites,
plus failure/rollback, idle writer contention, index-plan, cache-bound, valuation
retry, backup consistency, memory-trend and complete timeline integration tests.
The execution supervision suite requires permission to create a local Unix socket.
