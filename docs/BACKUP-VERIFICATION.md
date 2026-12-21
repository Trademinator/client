# Backup scheduling and verification

The daily and every-1,000-completed-trades backup schedules are unchanged.
The daemon's maintenance check reads the newest usable manifest in each category
and checks that its database exists at the recorded size. It does not hash or
open retained databases. Missing or malformed metadata, missing/truncated files,
and failures recorded by the background verifier cannot satisfy the schedule.
Existing snapshots need no migration.

Creation still uses `VACUUM INTO`, full SHA-256, SQLite `integrity_check` and
`foreign_key_check`, with another full check before publication. Recovery always
verifies candidate bytes again and falls back to an older valid snapshot. A
previously successful background check never authorizes recovery by itself.

The daemon supervises one separate PHP verifier process. It runs when no completed
verification is recorded, after a new backup is published, and every 24 hours
after the last completed sweep. The saved schedule survives a daemon restart.
Each sweep checks daily, trade, manual and pre-migration snapshots without opening
the live ledger. Full-file checks use a single SHA-256 pass per verification.

Retention cleanup also runs in that process. It keeps seven **freshly verified**
daily snapshots and seven trade snapshots independently. Manual and pre-migration
copies are preserved. There can temporarily be more than seven scheduled copies
until the worker completes; corrupt copies are preserved for inspection and do
not count toward the seven good copies.

The verifier respects the background resource budget before starting. It holds
the backup lock while checking and pruning; a due automatic backup defers to the
next maintenance check instead of waiting on that lock in the daemon. Manual
backup commands may wait for the lock. Only one sweep can run per data directory.
Shutdown stops the child; a stopped/failed sweep cannot advance its saved schedule.
A failed worker retries after 15 minutes, a busy backup lock after one minute.
An unusually long worker is stopped after six hours and reported as unavailable.
Backup creation itself remains synchronous when a snapshot is due.

Events appear as `backup_verification_complete`, `backup_verification_failed`, or
`backup_verification_unavailable`. The latest summary and up to 20 failure details
are saved under `backups/verification-status.json`. Every checked snapshot also
has `verification.json`. The full failure count is retained even when the summary
list is capped. A failed latest snapshot is replaced by the normal schedule when
no other usable copy satisfies the current day/trade threshold.

For an immediate check, using the same data directory as your Client:

```bash
php tools/verify-backups.php --data-dir="$HOME/.local/share/trademinator/client"
```

Exit codes: 0 for a completed healthy sweep or a `busy` result, 1 for completed
verification with invalid snapshots, 2 for a worker/argument failure. No cron,
Composer dependency changes, database migration or npm build is required.

Run the focused tests with:

```bash
php tests/m1.php --suite=backups,hardpoints
```
