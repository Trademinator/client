# Accounting scaling (Audit 17 base)

This patch changes storage and reusable computation, not financial policy. Exact reconciliation, fresh exchange evidence, strict LIFO, transfer expenses, historical checkpoints, hard-point recovery and deterministic replay remain required. All SQLite stores touched by this patch use `synchronous=FULL`, including disposable inventory previews and forward-history staging.

## Deployment

Stop the Client, apply to Audit 17 (`792183ffa46f3fd003707c97ca1032228387e0bb`), then restart it. Avoid mixing old daemon code with new workers during this schema upgrade. The first writable open performs additive schema migration 13 with the existing verified pre-migration backup and transactional rollback protections. Do not run an older Client against schema 13. No Composer dependency update or external cron job is needed.

Migration creates accounting proofs, normalized receipt evidence, history watermarks and transfer matching indexes. Existing financial records and inline receipts remain readable. Existing receipt rows are compacted in bounded atomic batches by the built-in scheduled maintenance worker; new rebuilds write normalized receipts immediately. A maintenance pass processes at most 32 batches of 50 source rows. An individual oversized source record is processed intact, never truncated.

## Reconciliation and history

Completed accounting proofs persist across workers. Persistent SQL triggers invalidate them for financial input/output changes, including writes from another connection; rollback restores the prior proof. Package identity, financial semantics and schema version also participate. Explicit audit/recovery rebuilds still force a full replay. Proofs never authorize an exchange action or replace fresh readiness checks.

Inventory preview identity excludes observation timestamps and worker identity, while retaining financial evidence and settings. Capture freshness remains separately checked in live reconciliation. Disposable previews copy rows under one consistent source transaction without constructing an account-wide PHP snapshot, historical checkpoint history or hydrated observation history. Complete recovery exports remain complete.

After exact reconciliation, supported Binance/NDAX live readers use the configured trade overlap (normally five minutes) when complete per-order fill verification is available. Recovery, uncertain submissions, changed baseline/settings and expired full-scan coverage force the broad path. Funding history retains its original boundary to catch late-settled movements. Kraken, Crypto.com and Bitso retain their existing broad history requirements; this patch does not claim those adapters have safe incremental ledger proofs. Existing scheduled historical audits remain active, and live coverage also expires after seven days.

Forward/time-based private trade pagination can save completed pages in `reconciliation/forward-history.sqlite`. Reaching the per-attempt page budget remains an incomplete reconciliation, but the next attempt resumes the stored continuation and deduplicates overlapping identities. Conflicting evidence is rejected. Staging uses exact strings and atomic FULL transactions, expires abandoned captures and discards completed scans. Backward-marker, Kraken-ledger, Crypto.com and non-trade pagination retain their existing fail-closed budgets. No pagination limit is silently removed. Initial capture APIs still return complete arrays; the patch bounds page requests and preview copying, not the size of every exchange's initial complete capture.

## Profit evidence and replay

A financial row now references an immutable receipt. The receipt retains matches, totals and algorithm identity, while normalized lot evidence stores each acquisition definition once and separately preserves receipt-time remaining quantities/costs. Complete receipts are reconstructed on demand and checked against their content identities. Market lot reads select consumption evidence by the actual lot identities. Inline historical receipts remain supported until compaction.

Snapshots and hard-point exports hydrate references into self-contained evidence. They do not depend on a different machine's receipt tables. Isolated account archives discard unrelated accounts' normalized evidence and derived matching caches. Rebuilds accumulate compact receipt references rather than full repeated lot prefixes.

The replay loop maintains active LIFO queues per currency and running available quantities. Future lots enter only at their availability time; execution credits enter only after the execution's debits are funded. Depleted lots leave active matching, while the evidence pool remains available to diagnostics and dust-conversion provenance. The immutable calculator and package identity are memoized per process.

## Transfers

Matching fields are indexed transactionally. Changed operations dirty only their old/new candidate windows; stored candidate edges are updated before global uniqueness/confidence is assessed. Original JSON evidence remains authoritative. Missing strong evidence, conflicting identifiers and ambiguity still prevent automatic linking.

Linked-transfer proofs depend on the source withdrawal receipt and destination basis evidence. Unchanged links avoid financial rewrites. Basis changes propagate through affected descendants; source projections are rebuilt before consumption, and destination rebuilds are deferred across propagation where dependencies allow. Cycles that cannot converge still fail and roll back. Recovery snapshots intentionally omit these disposable link proofs, causing safe reconstruction.

## Verification

`composer test:accounting-scale` covers receipt sharing and integrity, recovery/replay equivalence, cross-worker proofs, external-write invalidation, exact history coverage, resumed pagination, same-timestamp funding, 5,000 sequential debits, transfer propagation and ambiguity, rollback, migration failure and bounded legacy compaction.

The full inventory ran with 117 of 121 test entries passing; the four native-socket entries below were blocked by the build environment. The 50 new focused checks also pass after clean patch application. The full Composer PHP test inventory covers historical archives, hard points, pricing, financial preparation, live execution and reports. Native Unix socket tests need a host that permits local IPC: `tests/m1.php`, `tests/m5-supervision.php`, `tests/m6-daemon.php` and `tests/m61g.php`. The M2 suite retains its native-socket environment skip.
