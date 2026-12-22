# Storage maintenance (schema 11)

Apply the combined patch, run `composer test:storage-maintenance`, and restart the Client before running maintenance. The first writable ledger open makes a fully verified pre-migration backup and upgrades schema 10 to 11 atomically. Old binaries cannot use schema 11; rollback requires the pre-migration backup. No historical checkpoint, event or financial evidence is deleted by this change.

## Checkpoints

Archived checkpoints retain their original IDs, digest and exact serialized row. New archives point to an immutable content-defined tree in `checkpoint_nodes`. Leaves contain at most 8 KiB and branches at most 64 children; reads validate every block and the original complete-row digest. Tree depth is limited to 16, independent of checkpoint age. Shared blocks belong to one account and cascade with that account, so account-specific hard-point exports do not retain another account's checkpoint data. Legacy J/Z archives remain readable, including immutable old hard points. Active/latest checkpoints retain their original representation and fresh readiness checks.

Content-defined splitting shares unchanged regions even when preceding bytes move. It reduces duplication; it is not a universal guarantee of linear storage for arbitrary changing snapshots. Constructing and returning a full checkpoint still costs time and memory proportional to that checkpoint. Dependency reads now select candidate rows through market/metadata indexes instead of hydrating every account row. Full-history exports still necessarily scale with the requested history.

Existing archives can be converted in passes of at most 32 rows/4 MiB of decoded input. One oversized first row is processed alone. Conversion, shared blocks and root replacement commit together. A partial index avoids rescanning already converted history. There is no automatic garbage collection of blocks: ordinary checkpoint history is permanent.

## Client-managed scheduled maintenance

The Client now schedules maintenance itself. Restart after applying the scheduling patch. No cron or Task Scheduler job is required; remove any external jobs you previously configured for `tools/sqlite-maintenance.php`. The manual CLI remains available for diagnostics.

The initial weekly window is Saturday at 23:00 in `America/Toronto`, with daylight-saving changes handled by calendar time. For an installation started on December 21, 2026, the initial date is December 26 at 23:00 EST. The schedule is persisted in `maintenance-schedule.json`; a missed window remains due after restart. Nothing runs while the Client is stopped. Due work starts once current resource measurements show normal headroom. Failures, contention or unfinished legacy repacking retry after 15 minutes rather than marking the week complete.

Once per minute the supervisor samples existing host CPU/loop-lag measurements and a lightweight ledger-change indicator. It stores aggregate counts and activity scores in 30-minute weekly buckets, retaining four weeks. Unknown measurements and offline time are not zero activity. A candidate window needs at least 20 observed minutes in each of three weeks, as does the current window. A switch requires an average score at least 20% lower, and is chosen only after a completed run. The score is CPU percentage plus capped loop-lag penalty plus a penalty for observed ledger writes; it is a resource/activity heuristic, not a prediction of market volume. At least six days separate successful runs when moving weekdays. Routine runs remain weekly thereafter. Unobserved windows are never selected.

The daemon only samples small counters and supervises one child. PASSIVE checkpoints, bounded optimize, and legacy checkpoint repacking run in that child, with reduced priority and resource checks between stores and batches. The worker covers existing `client.sqlite`, `paper/paper.sqlite`, `live/live-orders.sqlite`, `valuations.sqlite`, and the two paper/live `queue-estimates.sqlite` files under this instance's data directory. It never traverses backups or permanent hard points. One pass repacks at most 32 batches of 32 checkpoints/4 MiB each, preserving the existing one-oversized-record exception. Remaining backlog is retried in another pass.

A per-instance nonblocking worker lock and per-database locks prevent concurrent maintenance. A child exceeding 30 minutes is stopped; shutdown also stops the child. SQLite transactions preserve rollback/recovery on interruption. Completion is persisted only after all present stores finish successfully. Client status includes `ledger.maintenance` with next local date, timezone, last success, observed weeks and running/adaptive state; structured logs record starts, results and retries.

All writer connections retain `synchronous=FULL`. Automatic checkpoints continue between weekly maintenance windows (500 pages for paper, 1,000 elsewhere), so WAL handling does not wait a week. The 16 MiB journal-size limit controls recycled allocation, not growth caused by pinned readers. A PASSIVE checkpoint may still perform substantial I/O; no strict duration is promised inside one SQLite call.

The scheduled worker never runs VACUUM or forced TRUNCATE. Free pages are normally reused. If physical shrinking is required, stop all users, verify a backup, ensure enough space and use an explicit maintenance window. Never delete WAL files manually. Backup verification retains its existing independent supervision and verification at creation/recovery.

## Paper compaction and observation

The existing periodic compactor now moves oversized records without truncation. Records above 1 MiB use the existing uncompressed J representation, avoiding the bounded legacy compressed decoder. A pass has a shared 4 MiB input budget, at most 512 records per kind, and permits one oversized first record alone. Kinds rotate priority and an events-only turn prevents starvation. Processing one oversized item necessarily requires memory for that item; this is not a hard memory ceiling.

Open orders, pending dependencies, parent orders, nonempty/referenced acquisition lots and recent tails remain active. Archived event IDs still detect duplicates and their full payloads still drive replay. State, archive and duplicate evidence commit atomically in the same FULL-durability store.

Use `--paper-run=RUN_ID` with the paper database for on-demand active JSON bytes, per-kind counts, oversized counts, open orders, nonempty lots and eligible event backlog. These diagnostics scan the selected run and are deliberately outside the daemon. Large retained active state may be valid protected trading state; a growing eligible backlog needs operational attention. The existing Store compaction API can drain idle-run backlog safely; this maintenance CLI does not execute the trading engine.

## Validation

`composer test:scheduled-maintenance` covers scheduling, learning, DST, restart, resource deferral, locking, failure retries and child supervision. `composer test:storage-maintenance` covers schema upgrades, shared-block reconstruction and corruption, rollback, legacy repacking, pinned readers, oversized state/events, replay, checkpoint recovery, hard points, financial preparation and archive-aware reporting. No live exchange orders are submitted by these fixtures.
