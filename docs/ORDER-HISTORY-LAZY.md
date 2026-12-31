# Lazy order history

Order history displays at most 20 rows per page, newest first. The WebUI requests
small list batches (at most five rows), renders progressively, and stops when the
page is full. Next continues from daemon cursors; Previous and previously visited
pages use the browser cache. Refresh or changing a filter starts a new search.
The page reports rows shown and whether more are available, without scanning all
history for a total.

Each account/simulation remains separately scoped. A bounded head buffer from each
matching scope is needed to merge overlapping histories chronologically; at most
two requests are in flight. Live histories also merge authoritative hard-point
ancestors with the active ledger, preserving archive verification and suppression
of superseded records. Date filters still include orders placed **or filled** in
the selected local days.

`orders.history` accepts `view: "list"`, `count` (1–20), and an opaque `cursor`.
The result contains lightweight `orders`, `more`, and `next`. Search, market, role,
side and state filters run before pagination. Cursor ties follow the database's
text ordering. Opening an order and requesting an export retain the existing
full-evidence path, including financial details and compatibility graphs. An
export explicitly reads all matching history, independently of the visible page.

Reporting indexes are added by normal writers on startup. Readers never migrate
or change financial records. Legacy paper archives without completed metadata
require a temporary disk sort until normal maintenance completes their indexes.
Archive integrity checks and necessary lookahead remain in place.

Apply the patch to the matching checkout, restart the Client in its existing
screen session, and hard-refresh the WebUI.

Validation:

```sh
npm --prefix tests/webui ci
composer test:lazy-orders
php tests/gplus-history.php
php tests/m6-cycle-history.php
php tests/m6-protocol.php
php tests/m63a-capabilities.php
php tests/m63bc.php
php tests/seven-history.php
```

The browser suite `node tests/webui/order-history.mjs` also covers compatibility
graphs, local-day/DST filters and mobile layout. Set `M61G_CHROME` if a custom
Chromium path is needed. DOM tests check behaviour, not browser layout.
