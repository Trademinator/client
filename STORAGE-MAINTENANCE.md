# Storage maintenance (schema 11)

Apply the combined patch, run `composer test:storage-maintenance`, and restart the Client before running maintenance. The first writable ledger open makes a fully verified pre-migration backup and upgrades schema 10 to 11 atomically. Old binaries cannot use schema 11; rollback requires the pre-migration backup. No historical checkpoint, event or financial evidence is deleted by this change.

## Checkpoints

Archived checkpoints retain their original IDs, digest and exact serialized row. New archives point to an immutable content-defined tree in `checkpoint_nodes`. Leaves contain at most 8 KiB and branches at most 64 children; reads validate every block and the original complete-row digest. Tree depth is limited to 16, independent of checkpoint age. Shared blocks belong to one account and cascade with that account, so account-specific hard-point exports do not retain another account's checkpoint data. Legacy J/Z archives remain readable, including immutable old hard points. Active/latest checkpoints retain their original representation and fresh readiness checks.

Content-defined splitting shares unchanged regions even when preceding bytes move. It reduces duplication; it is not a universal guarantee of linear storage for arbitrary changing snapshots. Constructing and returning a full checkpoint still costs time and memory proportional to that checkpoint. Dependency reads now select candidate rows through market/metadata indexes instead of hydrating every account row. Full-history exports still necessarily scale with the requested history.

Existing archives can be converted in passes of at most 32 rows/4 MiB of decoded input. One oversized first row is processed alone. Conversion, shared blocks and root replacement commit together. A partial index avoids rescanning already converted history. There is no automatic garbage collection of blocks: ordinary checkpoint history is permanent.

## Separate scheduled maintenance

The CLI accepts exactly one existing database per invocation. Run it as the Client user, with the same PHP extensions. Schedule active stores only, never backup or permanent hard-point files. Examples (replace paths with your configured paths):

```sh
php tools/sqlite-maintenance.php --database="$HOME/.local/share/trademinator/client/client.sqlite" --repack-checkpoints
php tools/sqlite-maintenance.php --database="$HOME/.local/share/trademinator/client/paper/paper.sqlite"
php tools/sqlite-maintenance.php --database="$HOME/.local/share/trademinator/client/live/live-orders.sqlite"
```

Schedule these commands every 15 minutes, staggered, using cron or Task Scheduler. Include active `valuations.sqlite` and `queue-estimates.sqlite` stores at their actual configured locations. Add `--optimize` to a separate daily invocation. No scheduler is installed by the patch. `--max-load=4` is the default one-minute system-load threshold on systems exposing load averages; adjust it for your host. Skipped runs return JSON and can be retried at the next interval. On platforms without load averages, the overlap lock and non-waiting checkpoint still apply.

Maintenance uses PASSIVE checkpointing with zero busy timeout, a per-file nonblocking overlap lock and reduced process priority where available. It reports SQLite version, WAL bytes, busy result, log/checkpointed/remaining frames, page/free-page counts, synchronous mode and elapsed time. PASSIVE may perform substantial I/O; it has no strict execution-time guarantee. Repeated remaining frames indicate readers or ongoing write load and should be investigated rather than forcing readers to close.

All relevant writer connections retain `synchronous=FULL`. Automatic checkpointing remains enabled (500 pages for paper, 1,000 for the others). A 16 MiB `journal_size_limit` controls recycled WAL allocation, not WAL growth while readers pin frames. Checkpointing and optimize never weaken durability.

Only after stopping users of a database, use `--idle-truncate` to request TRUNCATE checkpointing. A busy result means it could not finish. Never delete a WAL file manually. Database free pages are normally reused; VACUUM is deliberately not scheduled. If physical database shrinking is necessary, stop all users, verify a backup, ensure enough free disk for a full rewrite and run VACUUM in a maintenance window. Retained history itself is not reclaimable free space.

## Paper compaction and observation

The existing periodic compactor now moves oversized records without truncation. Records above 1 MiB use the existing uncompressed J representation, avoiding the bounded legacy compressed decoder. A pass has a shared 4 MiB input budget, at most 512 records per kind, and permits one oversized first record alone. Kinds rotate priority and an events-only turn prevents starvation. Processing one oversized item necessarily requires memory for that item; this is not a hard memory ceiling.

Open orders, pending dependencies, parent orders, nonempty/referenced acquisition lots and recent tails remain active. Archived event IDs still detect duplicates and their full payloads still drive replay. State, archive and duplicate evidence commit atomically in the same FULL-durability store.

Use `--paper-run=RUN_ID` with the paper database for on-demand active JSON bytes, per-kind counts, oversized counts, open orders, nonempty lots and eligible event backlog. These diagnostics scan the selected run and are deliberately outside the daemon. Large retained active state may be valid protected trading state; a growing eligible backlog needs operational attention. The existing Store compaction API can drain idle-run backlog safely; this maintenance CLI does not execute the trading engine.

## Validation

`composer test:storage-maintenance` covers schema upgrades, shared-block reconstruction and corruption, rollback, legacy repacking, pinned readers, oversized state/events, replay, checkpoint recovery, hard points, financial preparation and archive-aware reporting. No live exchange orders are submitted by these fixtures.
