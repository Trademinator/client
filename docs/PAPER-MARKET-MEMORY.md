# Public paper-feed market memory

The policy applies only to `M4/LiveFeed`, including automatic paper discovery.
Private account history, reconciliation and live execution clients are unchanged.

| Exchange | Public metadata policy |
| --- | --- |
| Binance, Binance US, Bybit, OKX, KuCoin, Gate, Bitget | Request only spot market types using their reviewed CCXT `fetchMarkets.types` option. |
| Poloniex | Use CCXT's complete spot-market loader without its separate swap request. |
| Coinbase | Retain CCXT spot parsing and aliases; skip its separate contract-products request. |
| Crypto.com, Bitfinex and other mixed catalogues | Retain only explicitly spot entries in the market and market-ID indexes after loading. The combined response still has to be downloaded and parsed. |
| Bitso, Kraken, NDAX | Existing spot loaders remain unchanged. |
| Binance and NDAX | Share the REST catalogue with the already-enabled WebSocket client at startup and after each successful rule refresh. |

All spot pairs remain available, including inactive pairs and currency-conversion
routes. Filtering never re-normalizes market records: fee, precision, limit,
status and raw evidence values remain intact. Currency metadata and exchange
helper maps are preserved. This does not enable additional WebSocket venues.

The existing 60-second rule-refresh deadline is unchanged. Refresh and metadata
sharing must succeed before the freshness timestamp advances. Existing active
market, rule compatibility, fee, commercial permission, emergency and execution
checks remain in force. No stale fallback authorizes a decision.

The type-selection list is explicit because CCXT option shapes differ: Coinbase,
for example, uses a method-name string for `fetchMarkets`. Do not apply Binance's
option shape indiscriminately. Review new CCXT versions before expanding it.

Regression coverage: `tests/m4-spot-catalog.php`, `tests/m4-feed-memory.php`, and the
existing market-rule, NDAX book, paper recovery and commercial permission suites.
