# Load matched sales omitted from dashboard snapshots

The operations snapshot strips `sales` when a market exceeds 16,000 bytes (or
when the global frame budget is exhausted), setting `sales_omitted=true`.
Previously, the paper market screen never fetched these omitted records. This
hid both the relationship graph and its text, even though Order history worked.

The selected market's Recent matched sales tab now requests `sales.read` when
its summary omits the sales. The existing asynchronous reporting worker reads
confirmed order/fill matches through OrderHistory, scoped to mode, account,
simulation and symbol. It returns the five most recently executed matched SELLs
from the active ledger. Stored match costs/profits and individual allocation rows
are preserved; the sale price is taken from the SELL execution. No ledger or
simulation mutation, exchange request or trade action is added.

The dashboard frame limits remain unchanged. The separate reply has a 400,000-byte
bound; oversized/unavailable evidence produces an explicit retryable error rather
than a false empty-history message. Pending reads are coalesced, successful reads
are briefly cached, changed accounting totals invalidate the cache, and stale
responses cannot populate a different account or simulation. Loading and retry
states are visible.

## Validation

- Confirmed on the affected Binance ETH/USD simulation, using read-only access:
  dashboard market size 17,597 bytes; five recent SELLs; 68 matching rows.
- The new read returned those same five SELL IDs and all 68 rows (16,964 bytes).
- Expanded PHP history regression suite passed: 22 checks, including oversized
  histories, five-sale selection, exact stored accounting and scope isolation.
- A headless Chrome test on andres passed using synthetic data and the full app:
  omitted-data loading, 68 rows, refresh coalescing/cache, error/retry, and stale
  response rejection after changing simulations.
- PHP/JavaScript syntax and patch-application checks passed.

The test files and modified source were run in an isolated temporary directory;
the running Client checkout and daemon were not changed.

## Apply and verify

Apply after the graph patch and test correction, against main 144b7d1:

```sh
git apply --check ~/Downloads/Trademinator-Client-Matched-Sales-Loading-Fix.patch
git apply ~/Downloads/Trademinator-Client-Matched-Sales-Loading-Fix.patch
php tests/gplus-history.php
M61G_CHROME=/usr/bin/google-chrome-stable node tests/webui/sales-loading.mjs
```

Restart the daemon using your normal configuration and data directory, then
reload the browser. Open Markets → Binance ETH/USD → Recent matched sales.
The separate read may briefly show a loading message before the graph appears.
No npm build or database migration is required.
