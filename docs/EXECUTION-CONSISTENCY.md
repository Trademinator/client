# Execution, reconciliation and paper consistency

This change is based on Audit 16 (`3ed2f8fb564fb949ac8f7921290459dda2b87fcd`). It leaves SQLite `synchronous=FULL`, historical records, checkpoints, recovery snapshots and replay settings intact.

## Balance comparisons

Execution and qualification compare total, free and used balances numerically per currency at the ledger's 24-decimal precision. Currency order, field order and equivalent decimal formatting no longer cause aborts. Missing fields/currencies, inconsistent totals and actual changes still block execution. No tolerance is applied.

## Exact residual review

Reconciliation still requires exact equality. Residual diagnostics include the signed difference, snapshot completeness, fee-ledger verification status, a bounded sample of fee references, their full count and an evidence digest. A small difference alone is never classified as rounding and never generates a financial posting.

No verified general Kraken per-fill rounding rule was established for automatic corrections. The supported correction path requires an operator's external statement/support reference, reason and the exact current approval token. Confirm that history is complete and that the reference explains the entire difference before approving it.

Inspect `exchange-status`, then use the existing adjustment command with the new classification:

```sh
php bin/client.php exchange-status --config=config.local.json
php bin/client.php exchange-adjust --config=config.local.json \
  --account=ACCOUNT_UUID --currency=CURRENCY \
  --classification=rounding --evidence="Exchange statement/support reference" \
  --reason="Explanation of the exact residual" --approve=DISCREPANCY_TOKEN
```

Open orders must be resolved first. Incoming base-asset inventory also requires `--price=REVIEWED_UNIT_ACQUISITION_PRICE`. Stale evidence is rejected. The correction preserves the original residual and approval evidence, participates in ledger replay and recovery, and requires fresh reconciliation before readiness. It cannot be linked as an internal transfer. Reports identify rounding corrections separately from external contributions, with debits positive and credits negative in rounding expenses. Ordinary manual adjustments retain their existing behavior.

## Paper market rules

Paper uses the live market-limit interpretation and existing evidence-backed venue exceptions. Missing minima differ from explicitly published zero; unknown activity does not authorize orders without the supported Bitso order-book evidence. Unsupported or unverified fee policies block new activity.

Current market evidence is checked at startup and before evaluations, with market metadata refreshed at most once per minute. Existing runs retain their recorded settings. Runs whose precision, limits or fee policy cannot safely satisfy current evidence stop or pause new activity with an explanation; create a new run with verified settings. Historical replay continues using recorded settings and events.

## Exact public market data

Public clients request numeric strings. Binance and NDAX use decimal-safe order-book indexing, comparisons and deletion; NDAX nested WebSocket JSON and deltas preserve prices and quantities without float conversion. Other paper venues use rate-limited REST snapshots until their Pro delta adapters are qualified. Binance and NDAX retain WebSocket support. This can change feed latency and REST request volume at other venues.

## Reporting

The previous fee/profit ratio is replaced by **net trading fees / traded notional**, using matching fills and currency conversion. Charges and rebates are also displayed separately. Losses do not distort the denominator; net rebates may produce a negative ratio. Missing valuation, incomplete execution evidence or zero turnover produce an unavailable ratio. TWR and XIRR retain their display-oriented float calculations.

## Validation

The complete Composer PHP test inventory ran: 116 of 120 entries passed. Four entries require native Unix sockets unavailable in the build environment: `tests/m1.php`, `tests/m5-supervision.php`, `tests/m6-daemon.php` and `tests/m61g.php`. Run these on the deployment host; their environment failures are not claimed as passing tests. The M2 suite also reports its existing native-socket skip.

The focused `test:execution-consistency` suite has 50 checks, including the full NDAX nested-message dispatcher, exact residual review, transaction rollback, snapshot recovery and replay. Execution integration covers reordered/padded wallet snapshots. Reporting regressions cover losing trades and rebates. PHP lint, JavaScript syntax and patch applicability are checked separately.
