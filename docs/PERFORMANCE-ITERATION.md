# Performance iteration — Audit 10 follow-up

Base: `fd3cef7c6fe96fcfc608e456e234bfb277ea1f9c` (Audit 10).

All six items belong to this iteration. Financial state, recovery evidence and historical reporting remain authoritative; the new indexes and connection-local proofs are disposable projections.

| Item | Implementation | Validation |
| --- | --- | --- |
| 1. Transfer matching | Rollback-safe, bounded result/provenance-upgrade caches; currency/time-indexed counterpart selection; linear ambiguity counting. Evidence-only history expansion does not rebuild accounting. Actual linking still performs full provenance reconstruction when needed. | Matching ambiguity, changed evidence, rollback, existing archived/cross-currency transfer and rate-refresh fixtures. |
| 2. Cycle archival | Persistent scan cursors examine at most 64 candidate identities, including protected rows. Eligible payloads have a separate 4 MiB budget; one oversized first record moves intact. Cursors wrap to revisit unresolved cycles. | Oversized records, protected prefixes, later resolution, atomic rollback, complete timelines, existing recovery tests. |
| 3. Paper/order history | Stream orders and fetch their fills, decisions and acquisition lots through archive references. Indexed paper recent-sales selection reads five order histories. Live recent-sales reads omit hard-point archives and stop once remaining execution-time bounds cannot enter the top five. | Before/after page and sale equality, sparse fill identities, unrelated corrupted fill isolation, existing history/queue fixtures. |
| 4. Performance reporting | Scope order/fill and movement reads by account and dates. Resolve pre-period acquisition timestamps by lot identity. Newer records suppress older archive copies even when newer dates are outside the report. Reuse private, verified archive copies within a report. | Historical reporting/valuation fixtures, date-filter precedence, immutable verified copy reuse, source corruption rejected by a new report. |
| 5. Reconciliation work sets | Indexed uncertain-submission lookup; cached missing deposit-price/FX work with fresh incoming evidence; bounded, transactional movement-decision validation cache. Readiness, wallet observations and checkpoint checks remain fresh. | Existing financial-preparation, movement-decision, review-archive and late-denomination fixtures; cache capacity/rollback checks. |
| 6. Incremental accounting | Replay affected inventory currency components and copy only those components into scratch validation when independence is proven. Quote-only cash does not couple inventories; an inventory role for that quote does. | Differential comparison with full replay: financial rows, allocations, balances and lots; untouched independent allocations; rollback and external-writer invalidation. |

## Conservative paths retained

- Full replay remains mandatory for explicit recovery/audit, changed baselines or market structure, complex funding events, third-currency fees, external commits, and cases without a reusable independence proof. Connected inventory components replay together, including historical corrections; this is component-level replay, not a time-prefix checkpoint shortcut.
- Cold transfer matching can still reconstruct archived evidence. Unchanged preparations reuse the completed result. Actual links and cost corrections retain the original full reconstruction and verification path.
- Work caches retain at most eight results of at most 2 MiB each per cache. Larger results are computed without retention. They contain no readiness or wallet authorization decisions.
- Report verification is reused only within one report, using immutable private copies (at most eight / 256 MiB). A new report verifies source files again; files over the cache budget use ordinary verified readers. Creation/recovery verification is unchanged.
- Legacy unindexed paper archives remain readable by streaming. Full paper replay/export still uses the full, integrity-checked history path. Full-history reports and exceptionally large individual orders naturally require work proportional to their requested contents.

## Migration and backfill

Restart after applying the patch. The ledger migrates from schema 9 to schema 10 with a verified pre-migration backup. Financial rows are unchanged. The reporting index backfills at most 64 source orders / 4 MiB per pass, with an oversized first source row handled alone. Further bounded passes run during reconciliation, including unchanged reconciliations. Fill changes maintain their index entries transactionally.

Paper lookup indexes backfill at most 64 archived records / 4 MiB per compaction pass. Normal paper compaction, or the existing `paper-compact` command, advances this cursor. New archives are indexed in the same transaction. Until a run's backfill completes, reads use the compatible streaming path. Neither migration eagerly expands the full history.

## Validation commands

```sh
composer run test:performance-iteration
```

This runs the focused iteration tests plus the relevant financial, migration, archival, history and reporting regression suites. For the native daemon integration test on a host allowing Unix sockets:

```sh
php -d memory_limit=512M tests/m1-daemon.php
```

The implementation environment denies Unix socket creation (`Operation not permitted`), so that integration check must be reported as environment-blocked, not passed. No exchange orders are submitted by the focused iteration tests.
