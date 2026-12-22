# History scaling follow-up (Audit 19)

This change covers the seven reviewed areas without changing financial semantics,
recovery exports, history retention, decimal comparison, or NDAX's Depth=10000 and
rejectAtDepth guard. SQLite staging, indexes, replay sorting and archive-chain
storage use synchronous=FULL.

1. Backward trade captures give head reconnection and older-history work separate
   bounded request quanta. Fresh-head traversal yields between quanta and is
   published only after joining the older prefix, oldest records first. A one-page budget
   can now make backward progress after validating the fresh head.
2. Kraken persists records, duplicate markers, opaque continuation and completion
   together. Restart no longer walks every cached response from cursor zero.
   Crypto.com uses disk identity indexes for subdivision evidence and funding
   deduplication. Source completeness and fresh-tail verification remain mandatory.
3. NDAX, Binance and Bitso may reuse a confirmed fully filled local order only when
   its complete newly observed fills, quantities, fees and identities match exactly.
   Explicitly known/current orders are excluded. Recovery-only M5 does not reuse
   these proofs. Kraken and Crypto.com retain their specialized order verification.
4. With durable staging enabled, mutable funding traverses fresh pages in request
   quanta, yielding to the event loop at each budget boundary. This intentionally
   continues within the SAME capture rather than claiming old pending statuses
   are fresh. Restart begins a new mutable scan. Thus history_max_pages remains a
   bounded work quantum instead of a permanent volume ceiling for these sources.
   Without staging the existing fail-closed page cap remains. Provider errors,
   timestamp saturation, repeated cursors, conflicting identities, cancellation,
   and worker timeouts still reject the capture. No partial capture is accepted.
5. Balance calculations stream query rows. Quote-inventory SELL lookup filters by
   owning inventory market in SQL using an expression index. Replay events are
   sorted on disk with the original financial comparator and stable insertion
   ties; only one timestamp group is materialized at a time.
6. Archived reconstruction stores the snapshot chain on disk. A transfer matching
   pass can reuse its verified operation projection while its transactional
   dependency token is unchanged; it releases that projection at pass completion.
   Weekly before/after projections compare disk records instead of hydrating two
   further full recovery exports. Hard-point verification remains intact.
7. Reporting probes only candidate operation IDs against newer sources, regardless
   of date. Corrections moved outside the displayed interval still suppress older
   versions, without enumerating all newer operation IDs.

## Boundaries

These changes bound auxiliary history reads and collections, not every public
array API. Completed capture DTOs, active acquisition inventory, an individual
legacy hard-point document, a receipt and a same-timestamp execution group can
still be large. Nothing is truncated to make it fit. Full recovery exports remain
complete. This patch does not claim constant memory for the entire financial
pipeline or provide resumable stale funding across process death.

Run composer test:seven-history and the existing capture, financial, exchange,
archive and weekly suites. Fixtures make no live exchange requests or orders.

Validation: 119 of 123 suites passed in the executor. The native Unix control
socket is prohibited here, preventing m1, m5-supervision, m6-daemon and m61g from
completing. Rerun those integration suites on the Client host. Additional focused
checks cover interruption during head reconnection, fresh mutable funding across
quanta, oversized identity evidence and exact replay ordering.
