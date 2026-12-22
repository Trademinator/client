# Durable capture sessions and bounded reads

Capture staging lives in `reconciliation/forward-history.sqlite`, with WAL and
`synchronous=FULL`. It is disposable evidence, not the ledger, a recovery archive,
or permission to trade. No stored cursor or completed source certifies an account.
A successful exact reconciliation retires its staged sources only after application
and the ownership/generation checks. A crash before retirement causes extra reads,
not a missing ledger write. Weekly captures retire only after a successful comparison.

Session identity covers the reader/account, history policy, original boundaries,
financial semantics and profit-library identity. Changed boundaries cannot inherit
an unrelated continuation. Unaccepted evidence expires after 24 hours. Retirement
is logical first; deletion is limited to 256 records per transaction. The existing
scheduled Client maintenance worker drains at most 32 batches per pass, and capture
startup also drains a batch. Archives, backups and authoritative financial rows
are never removed by this cleanup.

## Provider coverage

- Forward trade pagination resumes its durable cursor and re-reads the last tail.
  Raw records and identity checks remain in SQLite. Completed sources survive a
  subsequent source failure instead of restarting from the hard point.
- Kraken persists fixed-range cursor responses. A retry traverses the verified
  cursor chain locally and spends its request budget only on missing pages. The
  current tail is fetched separately with a two-second boundary overlap; conflicting
  overlap, repeated identities/cursors and incomplete trade/fee-ledger matching
  still block reconciliation.
- Crypto.com persists exact fixed-range trade/ledger requests, including subdivision
  responses. Retrying reconstructs the interval traversal from those responses;
  cached requests do not consume its network budget. The current tail remains fresh.
  All four sources, retention, saturated timestamps, missing subdivision evidence
  and ledger/funding verification remain mandatory.
- Bitso trade pagination reconnects a freshly fetched backward head to the saved
  older marker. A head that no longer joins the prefix fails closed. Original
  order-fill verification and account-wide coverage remain in place.
- Funding and other mutable records are fetched again. Generic funding/ledger
  sources use fresh disk staging for duplicate checks and reads, but **do not resume
  old statuses or numbered pages as current evidence**. Crypto.com funding likewise
  retains a fresh broad scan. Exceeding a fresh-source budget remains an explicit
  incomplete-history error; this patch does not invent safe pagination for an
  endpoint whose contract does not provide it.
- NDAX retains `Depth=10000` and `rejectAtDepth=true`. No local `since` filter is
  treated as server pagination. The daemon shares exact-reconciliation watermark
  policy with M5, but startup/recovery, reviews and expired coverage still force
  broad verification. A startup must still detect changed historical fees.

## Memory and historical views

Resumed generic raw histories use keyset reads of at most 64 records and about
1 MiB per batch, with at least one complete record. An oversized single record is
returned intact rather than truncated or skipped. Duplicate checks are indexed
lookups; `load()` reads cursor metadata only. The cursor is released before rows
are yielded, so iteration does not pin a staging WAL reader across consumer work.

Archived transfer matching builds a disk projection containing accounts, markets
and operations, reading one verified hard point at a time. It no longer restores
orders, checkpoints or all wallets' profit replays just to find transfer candidates.
Profit receipts are omitted only from this disposable matching projection; original
receipts and archive verification remain unchanged. Cost reconstruction continues
to use the complete history path, now with disk-backed SQLite storage.

Weekly comparison uses disk-backed replay and SQL identity comparisons instead of
additional full-history PHP maps. Full recovery exports remain unchanged. This is
not a constant-memory claim for the entire financial pipeline: normalized account
captures, individual hard-point JSON documents, weekly frozen snapshots and full
replay still materialize their complete financial inputs. For a persistent Client ledger, weekly freezing, exchange capture and replay run
in a budgeted child process. The child checks the expected account header inside
one read transaction before freezing, releases that transaction before network I/O,
and returns only a bounded summary. A changed cutoff defers the review. Credentials
travel through a private pipe, not command arguments or a persisted job file. The
in-process path remains for injected test readers and ephemeral fixtures.

## Verification

`composer test:durable-captures` covers restart continuation, source retention,
new tail coverage, backward head joins, fresh funding, atomic conflict rollback,
logical retirement, bounded cleanup, oversized records and FULL durability.
Run the existing accounting, transport, provider, archive, weekly audit and
financial-handoff suites as well. All fixtures are offline and submit no orders.

Validation against Audit 18 (`9fc21cb`): 118 of 122 Composer suites passed,
including 30 new durable-capture/worker checks. `m1`, `m5-supervision`, `m6-daemon`
and `m61g` could not complete in the test executor because native Unix control
sockets are prohibited. These integration suites should be rerun on the Client
host. No live exchange requests or orders were used for validation.
