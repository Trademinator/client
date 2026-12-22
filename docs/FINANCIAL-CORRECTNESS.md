# Financial correctness upgrade

Base: Client Audit 15 (`6283f6b`). No schema version change. SQLite `synchronous=FULL` remains unchanged.

## Behavior

- Historical CCXT estimates use the containing candle's **open**, never its future close. Each direct/inverse/bridge leg records its period and opening time. Daily candles and CoinGecko daily history require explicit confirmation. These remain estimates; interpolation between an opening and a future closing price is deliberately excluded.
- Managed transfers retain the original acquisition prices of received lots. The source transfer records the quantities and original basis consumed by withdrawal and receiving fees. M6 reports expose `transferFeeBasis` separately; this is not deducted again from the existing market-valued fee expense.
- Conversion total basis is divided by the net acquired quantity. The exact total cost is retained independently of rounded unit cost. Existing conversion postings that already express a net quantity with no separate fee keep that convention.
- Fees alone accept signed decimals. Base/quote maker rebates adjust acquired quantity, cash spent, or net sale debit/proceeds. Third-asset rebates create evidence-linked inventory with unknown basis until reviewed. They cannot fund their own trade. Ordinary amounts stay unsigned; unsupported negative funding fees fail with an explicit evidence requirement. Crypto.com credits require matching incoming ledger evidence; order cumulative fees cross-check magnitude because that endpoint uses a separate sign convention. Kraken retains signed fees from its trade/ledger cross-check.
- Same-timestamp accounting events compare textual identifiers with `strcmp`, with a unique final tie-breaker. Profit package LIFO key rules remain unchanged.
- Legacy and mixed-version paper results are marked noncomparable. `paper-replay` still uses the historical engine. A current-engine comparison creates a separate run and leaves the source untouched:

  ```sh
  php bin/client.php paper-compare --run=OLD --new-run=NEW --data-dir=DIR
  ```

## Existing accounts: offline review before live readiness

Existing accounts enter `financial_semantics_review_required`. Normal exchange capture can continue, but the old accounting baseline cannot establish live readiness. New accounts carry the current accounting version immediately. This version is separate from the immutable profit-package identity.

Stop the client before the following commands. The tool acquires the same directory lock as the daemon. Use the actual data directory, usually `$HOME/.local/share/trademinator/client` on Linux.

```sh
php tools/financial-corrections.php \
  --data-dir="$HOME/.local/share/trademinator/client" \
  --output=/tmp/financial-audit.json
```

The audit contains a `plan` template, historical `price_reviews`, timestamp groups, and the current balances/lots/matches. Copy the `plan` object into `/tmp/financial-plan.json`. Keep its fingerprint and add a review reason. Every listed operation needs an explicit `retain` or `replace` decision. Previously user-confirmed prices and identity currency rates are not automatically reopened. Additional explicitly selected operations may also be corrected.

Retaining an estimate is an explicit confirmation, including a pending daily estimate:

```json
{
  "fingerprint": "COPY_FROM_AUDIT",
  "reason": "Reviewed historical prices and deterministic replay",
  "operations": {
    "OPERATION_UUID": {
      "action": "retain",
      "reason": "Verified the original acquisition price against my records"
    }
  },
  "rebates": []
}
```

To replace a price, use `action: "replace"` and add `basis` with `price`, `quote`, `source`, and `at_ms` (the operation timestamp). Preserve and review `cost_amount` when supplying an exact conversion total; it must agree with the net unit basis at ledger precision. Original basis evidence remains in `m3.financial_reviews`. The reviewed basis is labeled `user`, retaining its provider as `reviewed_source`.

An optional `fx_rates` map replaces transfer conversion evidence. Keys identify the **source quote currency**, while each rate's `quote` identifies the receiving inventory's quote currency. Each rate needs `price`, `quote`, `source`, and `at_ms`. Inspect the audit's existing map before changing it. A retained rate is also explicitly confirmed by the operation decision.

For third-asset rebates, an optional entry in `rebates` supplies `order_id` (internal UUID), `trade_id`, `currency`, `quote`, `price`, and `reason`. The credited fill and inventory denomination must match existing evidence. This never fabricates a deposit or changes the original fill.

Preview the entire corrected replay:

```sh
php tools/financial-corrections.php \
  --data-dir="$HOME/.local/share/trademinator/client" \
  --plan=/tmp/financial-plan.json --output=/tmp/financial-preview.json
```

Inspect `before` and `after`, including linked accounts. The `before` projection is the current retained ledger; `after` is reconstructed full history, so archived matches may appear only in `after`. Balances must remain unchanged when the correction is installed. The preview does not mutate the live database. Missing archive evidence, unexplained inventory differences, missing price decisions, or stale fingerprints stop the operation.

Apply exactly that reviewed plan:

```sh
php tools/financial-corrections.php \
  --data-dir="$HOME/.local/share/trademinator/client" \
  --plan=/tmp/financial-plan.json --apply=yes \
  --output=/tmp/financial-applied.json
```

The CLI creates and fully verifies a manual backup before applying. Corrections to all accounts are committed in one SQLite transaction. Transfer links are refreshed in dependency order; original hard-point files, checkpoints, fills and paper events are preserved. Existing archive readers overlay reviewed operation metadata, prices and sale receipts from newer baselines. Historical sales therefore reflect corrected receipts without altering their published source archives.

Full before/after review documents are saved in `DATA_DIR/financial-reviews`, with their hashes referenced by the committed account baseline. Keep that directory with the rest of the Client data directory and its hard-point archives when copying state to another machine. A failed/rolled-back apply can leave an unreferenced preview document; only a committed baseline reference establishes application.

Restart the client and allow a **fresh reconciliation and fresh checkpoint/readiness checks**. Unknown acquisition costs, unresolved movements and open-order constraints continue to block their usual actions. Restoring an older hard point without the current accounting version requires another review; it is never silently certified.

## Validation

```sh
composer test:financial-correctness
composer test:profit
composer test:m3
composer test:m4
composer test:performance-iteration
```

The focused suite covers candle opening/inversion/bridging, daily confirmation, rebates, fee-basis conservation across multiple lots, gross/net conversion basis, deterministic ordering, historical correction preview/apply/staleness/rollback, immutable hard points, archive-aware corrected reads, and legacy replay/comparison isolation.

Validation on the prepared patch: 115 of 119 Composer test entries passed, including 42 focused financial checks. Four entries could not complete native IPC in the execution environment (`Operation not permitted` for Unix sockets): `tests/m1.php`, `tests/m5-supervision.php`, `tests/m6-daemon.php`, and `tests/m61g.php`. The M2 console suite passes with its existing explicit native-socket skip. These are not claimed as passed; rerun on the client host:

```sh
php tests/m1.php
php tests/m5-supervision.php
php tests/m6-daemon.php
php tests/m61g.php
```

Two older test fixtures were updated alongside the regressions: the dependency-free bootstrap fixture now copies the diagnostics/budget classes it actually loads, and invalid JSON evidence is accepted as rejected either by SQLite's expression indexes or by the strategy reader.
