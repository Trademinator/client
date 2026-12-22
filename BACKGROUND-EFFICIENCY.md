# Background efficiency — Audit 14 follow-up

Base: `f0dd450` (Audit 14). Apply the combined patch, run
`composer test:background-efficiency`, then restart the client. No new environment
variables, external cron jobs or financial-ledger migration are required.
All new SQLite stores and maintenance connections use `synchronous=FULL`.

## Changes

1. **Log archival:** rotation prompts compression immediately. Backlogs continue
   promptly; failures retry. An initial recovery sweep and hourly retention sweep
   replace unconditional idle launches every minute. Retention expiry still runs
   without new logs; its maximum scheduling delay is now about an hour, plus any
   resource-pressure deferral.
2. **Calibration:** enqueue publishes a small notification; the parent checks it
   every five seconds and performs a recovery sweep every minute. Job selection
   uses a streaming oldest-file search, without a glob/sort array. The child no
   longer scans its directory every 25 ms. Completed/invalid jobs are still removed.
   Scheduled maintenance moves scopes unused for 90 days to
   `calibration-history.sqlite`, up to eight scopes per pass and 32 MiB per scope.
   Oversized scopes remain untouched. Pending jobs and held worker/scope locks
   prevent archival. Winners, training bars, forecast-error evidence and attempts
   retain their exact bytes and every archived generation. A durable manifest
   precedes source removal. Reuse verifies/restores the full generation, including
   after interruption. Tiny permanent scope locks remain in place to avoid splitting
   lock ownership; archived history is intentionally not deleted.
3. **Commercial contents:** at most eight decoded files / 8 MiB of encoded content
   are cached per process, also limited to 16 MiB of measured decode allocations.
   Larger decoded objects are returned without caching. Local atomic writes invalidate explicitly. External
   atomic replacements are detected using file identity, size and timestamps;
   retained descriptors prevent inode reuse. Missing, malformed or concurrently
   replaced state never returns stale cached authority. Expiry, ownership and
   permission decisions are evaluated afresh on every request. Windows (and
   filesystems without useful inode identities) bypass this descriptor cache so
   readers cannot block atomic replacement. Commercial writers must continue to
   publish atomically; arbitrary external in-place edits are not a supported cache
   invalidation protocol.
4. **Replay selection:** the paper store adds an indexed exchange/symbol projection
   maintained by transactional triggers. Legacy backfill handles at most 32 configs
   / 4 MiB per opening, permitting one oversized config. Until complete, SQL-filtered
   legacy candidates are merged with indexed candidates. Newest matching selection,
   damaged-run exclusion, resolved configuration and original event/replay limits
   are preserved. Original configurations and event history are not deleted.
5. **Reports:** operation supersession uses a request-local on-disk identity index
   with a 2 MiB SQLite cache, rather than retaining every newer archive connection.
   Report rows are checked in batches of at most 128 / 1 MiB (one oversized row is
   allowed). Account-wide identity scans include corrections outside the report
   dates, so older versions cannot reappear. This adds temporary disk usage
   proportional to distinct operation identities, released when the report ends;
   it avoids the previous per-row traversal of all newer databases. Failure to
   build the index fails the report rather than silently returning partial history.
6. **Diagnostics:** samples still publish every 30 seconds. New records and failures
   request immediate retention; ordinary samples share a five-minute cleanup gate.
   Retention keeps at most 16 candidates per category in memory while scanning,
   rather than collecting/sorting the whole directory. Failure records remain a
   separate category. Concurrent busy cleanup is retried on later samples.
7. **Charts:** cache hits coalesce access timestamps into one-minute updates, with
   read-only prechecks. Pressure eviction deletes at most 512 rows per pass without
   a full COUNT and protects the displayed window. A smaller configured limit
   prevents further cache inserts while the physical file remains oversized.
   Scheduled maintenance performs up to 32 eviction batches and physical shrinking;
   requests never VACUUM. Existing cache bytes may remain above a newly reduced
   limit until maintenance succeeds. Completed/forming candle freshness is unchanged.

## Validation

The combined test command includes the prior 46-suite efficiency/recovery set,
calibration, paper-store contention, commercial and daemon tests, plus new tests
for cache replacement, idle workers, lossless archival/rollback/reactivation,
partial replay-index backfill, out-of-range supersession, bounded identity memory,
chart writer contention, eviction bounds and diagnostic cleanup gating.
The native daemon/supervision tests require Unix socket permission.
