# Account WebSocket reconnect memory

The December 27, 2026 crash occurred in the main daemon while CCXT parsed
Kraken's market catalogue. The saved diagnostic reported a 512 MiB limit and
repeated Kraken WebSocket failures immediately before exhaustion. The preceding
Binance paper event was forwarded output from a separate paper worker.

Every account channel used to reset the same shared connection independently.
Closing one connection can reject its sibling subscriptions; those callbacks
could reset newly created connections again. Each replacement also loaded its
own market catalogue alongside the account's REST catalogue.

The account runtime now retires all callbacks from the failed WebSocket before
resetting it, and applies the existing `ws_retry_ms` delay to the whole account.
Late results cannot remove replacement watchers or update account observations.
Synchronous failures use the same path. Authentication and permission errors
still block the account, and a failed connection still invalidates financial
readiness and requests authoritative REST reconciliation.

The account adapter shares its complete REST market and currency metadata with
CCXT Pro, including helper maps, inactive markets and non-spot history. It waits
for the existing REST market-load promise before the first subscription and
rejects subscriptions whose connection was retired during that wait. Reconnects
reuse loaded REST metadata. Retired clients release their catalogue and cached
loading promise; cycle collection runs before creating the replacement.
Pending Pro subscriptions are cancelled, including authentication requests that
have not yet opened a socket. Retirement does not cancel the shared REST
catalogue load used by reconciliation.

This applies to account WebSockets across exchanges. It does not change the
memory limit, execution permissions, fresh execution/paper market-rule checks,
history coverage, pagination, NDAX depth guard or reconciliation calculations.

Run `composer test:account-websocket` for offline regressions covering sibling
failure cascades, backoff, late callbacks, synchronous failures, permission
blocking, catalogue sharing, pending-load retirement and repeated replacements
using the installed CCXT Kraken implementation. The new test is also included in
`composer test` and `composer test:m3`.
