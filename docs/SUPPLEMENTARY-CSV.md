# Supplementary spot history

Stop the Client before patching. The first startup backs up an existing ledger before upgrading it to schema 14. Restart all Client processes from the same revision. Older executables cannot read schema 14.

In Reviews, choose the connected exchange, open Review account and select Import exchange CSV. Choose the native file directly. For multi-row exports, filter locally and select the complete event, including both ledger legs and any fee rows. Select every fill of the same pair and direction in a given UTC second together. The filter shows up to 200 matches and retains checked rows across searches.

Verify the account, direction, exact net amounts and UTC date. Authorize with a fresh administrator proof and any configured second factor. If any exchange holds the ledger lock, the Client queues one confirmed document per account in memory. Keep the daemon running until the review shows the document was saved. A restart discards unsaved requests. The Client checks for conflicts again before saving and schedules a fresh synchronization. Check the review again after the exchange responds. An accepted document alone does not grant trading readiness. Other missing transactions, basis reviews, permissions and wallet differences still apply.

To withdraw a selection, choose the same file and the same rows again. Use Withdraw CSV evidence and reauthenticate. The source stays in the account archive. The next successful replay retires that projection. Financial history already sealed into a hard point cannot be changed this way.

## Recognized CSV layouts

| Exchange | Supported spot rows |
|---|---|
| Bitso | Conversion exports with Unix timestamp, trade exports with received total, completed two-asset swaps |
| Kraken | Spot trades with zero margin and quote-denominated fee, paired trade ledger rows sharing a reference |
| NDAX | Trade reports with size, price and received-asset fee, or paired TRADE and TRADE / FEE ledger rows |
| Crypto.com | App exchange rows with a signed debit and To Amount, or Exchange trade rows with Trade ID, Fee Currency and either Instrument/Quantity/Create Time (UTC) or Market/Volume/Time (UTC) |
| Binance | Date(UTC), Pair, Side, Price, Executed, Amount and Fee with asset suffixes |
| Coinbase | Exchange fills with trade id, product, side, created at, size, price, fee and price/fee/total unit |
| Poloniex | Date, Market, Side, Amount, Total, Fee Currency and Fee Total |

Use UTF-8 comma-separated exports with a header on the first line and one record per line. The browser opens files up to 16 MB. A selection may contain up to 100 rows and 12,000 bytes including the original header. Only the selected records and their header are retained. The current per-account document budget is 256 KiB including withdrawn selections.

For any other exchange, a shared conversion layout is available. Required fields are timestamp (Unix seconds or milliseconds), from_currency, from_amount, to_currency and to_amount. Use positive net amounts. Optional fields are exchange, conversion_id, price and price_currency. The local datetime field is specific to Bitso.

Standalone deposits, withdrawals, staking, balance snapshots, margin, third-asset CSV fees and unpaired ledger entries are outside this importer. They must not be converted into synthetic funding. A rejected selection changes nothing. Check time zones and the fee currency before approving any selection.

## Matching and accounting

The account owns the evidence. SHA-256 identifies a selected document. Within the account, both asset directions and the UTC second identify an event. Stable references can identify API fills across clock differences. A record without a shared identifier needs matching time and exact amounts. Distinct same-second transactions can be ambiguous. Do not import partial groups or records with shifted dates and no shared ID.

When compatible evidence overlaps, retain the explicit ID, precise time, execution details, fees and quoted rate. The ledger uses exact currency movements. In particular, NDAX display VALUE can round a fill, so the parser uses size times price. API fills remain intact, including split fills, order lifecycle and third-currency costs. A conflicting amount, partial overlap or incompatible identity fails closed. A CSV-only conversion creates one history-only execution with no exchange submission. Exact API evidence supersedes this derived row inside the same transaction that rebuilds allocations. Incremental API windows consult persisted fills.

The weekly audit and hard-point verification validate the derived fill against its retained CSV separately from the API history comparison. Current wallet totals and all normal reconciliation rules still apply.

Run `php tests/supplement.php`, `composer test:m3` and `composer test:m6`. The browser acceptance test uses the existing tests/webui Playwright setup and M61G_CHROME.
