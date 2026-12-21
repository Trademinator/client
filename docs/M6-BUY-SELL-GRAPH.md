# BUY / SELL relationship graph

Open a market, then **Recent matched sales**. Rounded square BUY-lot and SELL-order
nodes show confirmed matches. Click a BUY to highlight its linked SELLs and show
only that lot's matching text rows. Click a SELL to show its contributing BUY lots
and all its matching text rows. **All recent matches** restores the original list.
Selection and expanded details survive snapshot refreshes; selections are scoped
to mode, exchange, account, simulation and market. Leaving the operations view or
signing out clears graph state.

Multiple fill allocations between the same BUY lot and SELL order share one line.
The detailed rows retain the individual allocations and their stored costs,
profits, percentages and sale prices. Decimal quantities, costs and profits are
summed exactly for presentation; execution and ledger matching are unchanged.
A BUY selection's summary covers only its matches in the displayed recent sales.
Each SELL header continues to show the whole SELL's totals, explicitly labelled
when its rows are filtered to one BUY. Unknown inventory remains unknown.

The server currently supplies up to five recent matched SELL orders. This graph
uses that same window; it does not imply that all inventory or all historical
sales have been loaded. BUY nodes represent acquisition lot IDs, not a claim to
have grouped every fill of an original BUY order. Unmatched lots and unfilled
orders have no realized-match edges. If a matched SELL is still in the current
open-orders snapshot, its unfilled amount is labelled separately. The existing
Orders and Order history views remain available for complete order/fill evidence.

Square size is fixed, not proportional to quantity. Line quantities appear on
selected links when space permits, and exact quantities always remain in the text.
More than eight BUY lots are paginated; SELL selection still includes all matching
text rows, including lots on other graph pages. Controls support native keyboard
focus and activation. Resize observers are disconnected when the view unmounts.

## Apply

Baseline: Trademinator/client main `5b1dba1f90c27e179712e4f2feb9a340630c34b2`
(M6.1G-plus.1 included). From your Client checkout, with the patch downloaded:

```sh
git apply --check ~/Downloads/Trademinator-Client-Buy-Sell-Graph.patch
git apply ~/Downloads/Trademinator-Client-Buy-Sell-Graph.patch
```

No database migration, Composer install or npm build is needed. Restart the Client
normally when ready so its static asset allowlist includes the new sales.js file,
then reload the browser. Preserve the same configuration and data directory.

## Validation

Passed: JavaScript syntax checks, JSON validation, patch whitespace checks, clean
baseline patch application, and 17 DOM checks using happy-dom 21.0.4. The DOM suite
covers many-to-many partial fills, exact 18-place quantities, selection and text,
refresh and collapse state, account scope, unknown inventory, inert identifiers,
paging, observer cleanup, and integration through the shipped application's
Recent matched sales tab and reset path.

DOM geometry checks use supplied widths; they do not validate browser rendering.
The browser suite could not run in the preparation environment: its Chromium
launcher had no executable and the browser download was blocked. The separate
cloud browser could not access the local test server. PHP and the full daemon
suite were not available in this workspace. The Listener change adds only a
static JavaScript asset to the existing allowlist.

A real-browser regression test is included and added to `composer test:m61g-plus`.
After the existing M6.1G browser test setup, run just the new test with:

```sh
M61G_CHROME=/usr/bin/google-chrome-stable node tests/webui/sales.mjs
```

Omit M61G_CHROME if Playwright already has its own Chromium installation.
Optional DOM-only reproduction (test dependency only; not needed to run Client):

```sh
npm install --prefix tests/webui --no-save --package-lock=false --ignore-scripts happy-dom@21.0.4
node tests/webui/sales-dom.mjs
```
