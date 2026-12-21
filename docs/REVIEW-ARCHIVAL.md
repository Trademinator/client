# Transfer and movement review archival

Schema 9 adds compressed, lossless `transfer_label_archive` and
`movement_review_archive` tables to `client.sqlite`. Migration creates empty
archives and candidate indexes, without moving the backlog or changing financial
records. A verified pre-migration backup is published first. Older immutable
hard-point databases remain readable without migration.

## Eligibility and observation

Eligible transfer labels have status `confirmed`, `explained` or `superseded`.
Eligible movement reviews are superseded inventory shortfalls or superseded
machine-generated Kraken ledger reviews with decision `reject` and reason
`kraken_ledger_origin_requires_review`. Any `exchange_event` evidence excludes a
movement review, even if its status is superseded. Pending and rejected reviews,
confirmed/explained movement reviews, and complete operator decision groups stay
active. Neither age nor hard-point promotion establishes eligibility.

Exact-key lookups read active and archived rows in one SQL statement. Archived
payloads retain all original columns, identities, financial fingerprints,
classification/evidence JSON and observation timestamps. Payload digests and
indexed identity fields are checked on reads. Requested damaged evidence raises
an error; unrelated archives are not decoded.

Repeated or weaker observations do not downgrade confirmed/explained transfer
labels or move them back into active storage. New NDAX evidence can reactivate a
superseded label. A recurring shortfall or unknown ledger posting reopens its
original review, preserving `first_observed_at`, updating the current evidence,
and immediately contributing to pending/rejected readiness counts. Moving the
row back, deleting its archive copy and updating it share the existing observation
transaction. Failed updates roll back all three actions.

Confirmed transfer reporting includes both stores with the existing bounded
limit and ordering. Pending/readiness queries continue to read current active
state. Operator movement decisions, their complete posting groups, audit history
and reconciliation/replay logic remain active.

## Bounds and atomicity

Each pass handles at most 32 records and 4 MiB of uncompressed serialized rows
**per table**, across all accounts or one selected account. A single oversized
first record moves alone so it cannot permanently block progress. Both tables
commit in one SQLite writer transaction; a failure in either batch rolls back
the entire pass. No financial revision or activity revision is incremented.

Partial indexes select eligible rows directly. Idle passes do not scan retained
history. There is no persistent history-sized cache, and only the selected batch
is collected for maintenance. Full recovery snapshots still intentionally read
complete review history.

The existing background valuation worker runs one pass when its hourly
maintenance gate permits it. Host resource pressure can defer maintenance. There
is no compression or added history scan in the daemon loop. Each pass is bounded;
a large backlog drains over successive passes. A killed worker rolls back its
uncommitted SQLite transaction.

## Recovery and financial preservation

Snapshots and hard-point capture combine both stores. Recovery merges current
active **and archived** reviews with snapshot records before replacing an account.
Existing rules preserve newer confirmations, explanations, reactivated gaps and
operator audit histories, rejecting conflicting financial evidence or incomplete
decision groups. Restored rows may initially be active; later bounded maintenance
archives eligible rows again. Immutable hard-point files are never rewritten.

Balances, acquisition lots, open orders and financial reconstruction are not
changed by archival. Financial-only snapshots still preserve current reviews;
readiness is checked using current unresolved records after recovery.

## Apply, test and maintain

Stop the Client and its workers before applying the patch, then restart them
with the updated code. Schema 9 migrates automatically on the next writable open.
No dependency update or frontend build is required.

```sh
composer test:review-archive
composer test:m3
php tests/m1.php --suite=ledger,ledger-cache,checkpoint-archive,schema8,schema9,hardpoints,backups,simulation
composer lint
```

For an optional manual pass while the Client is stopped:

```sh
php bin/client.php review-compact --config=config.local.json
# Optional: limit one pass to one account.
php bin/client.php review-compact --config=config.local.json --account=YOUR_ACCOUNT_UUID
```

The command respects the instance lock and reports moved counts for both tables.
Repeat manually if desired, or let background maintenance drain the backlog.
Archival retains all evidence; it is not deletion. SQLite reuses freed pages, so
file size need not immediately shrink. This change does not run `VACUUM`.
