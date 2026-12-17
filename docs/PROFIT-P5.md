# P5 — Client profit integration

Implemented against Client `d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d`.
The lockfile installs `trademinator/profit` `dev-main` at
`9ab396a4565a4591235f4bfb3b45f65ea55ae54a`, using `strict-lifo-v1`.
No other dependency version changes. This delivery is a patch for Client `main`.

## Active behavior

`m3/Profit.php` resolves Composer's installed version and full reference, adapts
ledger lots, normalizes UTC timestamps, and preserves original acquisition order.
There is no environment setting that selects a different algorithm and no silent
fallback when the package is absent.

| Path | Shared calculation |
| --- | --- |
| `m3/Lots.php`, legacy BUY normalization in `m1/Ledger.php` | Acquisition quantity and cost from actual fills and fees; quote receipts also retain their evidenced denomination |
| `m3/Accounting.php::profitableSellDecision()` | Strict newest-first capacity, unknown-cost and quote barriers, Main reservations and competing spends |
| `m3/Accounting.php::rebuild()` | Actual-sale matching and signed profit; consumption for withdrawals, third-asset fees and quote payments |
| `m3/Transfers.php` | Exact source splitting, original quantity/cost ratio, unallocated cost, identity and ordering through transfer chains |
| `m5/Planner.php` | Conservative SELL reservation rounded upward; accepted order plans include normalized capacity and reservation records |
| `m5/PaperDecision.php`, `m5/StrategyProvider.php` | Algorithm/package identity in input digests and new reports; incompatible captures rejected |

The Client still owns temporal availability, account scope, reconciliation,
exchange fee evidence, steps, ticks, minimums, funding, cancellation, Main/Backup
sequencing and execution authorization. Actual losses remain valid history.
Profit calculations do not authorize trading.

### Numerical corrections and incomplete evidence

- Buying 100 at 0.33 with a 1-unit base fee retains `A=99`, `C=33`. A full
  same-quote transfer retains all 33 of cost; partial transfers retain the same
  original ratio and their separately allocated remaining money. SELL at 0.34
  with a 2% base fee remains exact break-even and is blocked.
- A final consumption receives the entire unallocated cost remainder. The P0
  two-exit fixture realizes exactly `1.459455`, with total allocated basis 3.
- Transfer fees consume inventory separately from the received principal. They
  do not count as sales or add a fictional profit.
- A third-asset fee without evidenced quote valuation leaves total acquisition
  cost or sale profit **unknown**. The directly evidenced quantities and costs
  remain in the normalized inputs. This can make readiness stricter than old
  code that omitted such fees from the acquisition basis.
- Historical cross-quote FX evidence remains mandatory. Both the original split
  and FX rate are auditable. Conversion truncates totals to the ledger's 24
  places; a resulting fragment inconsistent with its original ratio is rejected
  for review rather than accepted with an invented rounding correction.

### Persistence and historical boundaries

No SQLite schema version change is required. Versioned derived records live in
existing JSON metadata under `m3.profit_accounting`, keyed by the actual event.
Each record contains package identity, normalized inputs and the result. For an
observed debit, inputs retain the complete consumed LIFO prefix selected after
the chronological funding gate; untouched older lots cannot affect that debit.
Capacity receives the entire same-base inventory, including incompatible quotes.
Exact consumption receipts supply remaining cost when reading current inventory.

New paper decisions are `m5-paper-decisions-v2`. Captures without the current
profit identity, or with a different algorithm/package reference, cannot be
silently replayed as current calculations. Existing saved captures are unchanged.
Frozen `m4-paper-v1` engine code and its saved results are unchanged. P5 does not
simulate M5 paper fills. P6 remains the separate removal/parity milestone.

## Existing installations

Install dependencies from the committed lockfile:

```bash
git apply --check /tmp/trademinator-client-P5.patch
git apply /tmp/trademinator-client-P5.patch
composer install --no-interaction --no-plugins --no-scripts
composer test:profit
```

These commands assume the patch is saved at the shown path and the shell is in
the Client checkout. Use the installation's normal PHP/Composer binaries. Keep
the configured data directory and its complete `hard-points/` archives.

At the next normal shared financial preparation, `ProfitUpgrade` reconstructs
legacy Hard H0/Hard T1 carry balances from verified original archives. It upgrades
existing linked transfers from original fill evidence, uses the normal audited
cost-correction path, validates ledger integrity, and marks the active baseline
with the package identity. The preparation result reports
`profit_baseline_upgraded=true` for that transition. Later preparations skip it.
This first reconstruction can take longer than an ordinary synchronization.

Published archive files, old checkpoints and historical decisions are retained.
Wallet amounts must remain identical. Active derived allocations/checkpoints
advance to a new revision, and pending H1 candidates require fresh verification.
Missing archives or incomplete provenance block preparation; a rounded legacy
transfer price is never promoted to exact acquisition evidence. Other affected
accounts require their own fresh wallet reconciliation before use.

There is no deployment, daemon restart, exchange write or authorization change
in applying this source patch. Restart the Client through its normal mechanism
when ready to load the new code. Keep the pre-upgrade source and normal data
backup together for rollback; do not pair an older executable with new derived
accounting and assume numerical equivalence.

## Validation — 16 December 2026

Local runtime: PHP 8.4.28 with BCMath and PDO SQLite. No exchange credentials or
production ledger were used.

- `composer validate --strict` and all Client PHP syntax checks pass.
- `composer test:profit`: **107 checks pass**, including four ambient BCMath
  scales, original and transferred equality, partial/fee/chain transfers,
  reservation bounds, legacy link upgrades, exact final costs, observed losses,
  unknown fees, audited FX, both H0 and T1 archive upgrades, immutable archive
  hashes, unchanged wallets, idempotence and incompatible revision rejection.
- `composer test:m3` passes, including the 10,000-event replay and archive,
  transfer, currency-role and financial-preparation suites.
- Final focused runs pass for M1 ledger/hardpoints, M5 execution, financial
  preparation/handoff, qualification, and frozen M4. M5 paper/live strategy
  parity passes **104 checks** with identical plans.
- The broad runner executes all **72** configured test scripts independently:
  **68 pass**. M1 daemon, M5 supervision, M6 daemon and M6 log-worker tests also
  fail on untouched Client `d14c938` in the same environment. The three daemon
  cases encounter prohibited native Unix sockets; the log-worker fixture cannot
  complete in this isolated runtime. These are not reported as passing checks.
- No Windows/macOS runtime or controlled live exchange qualification was run.
