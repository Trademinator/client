# Order history

The Orders page keeps current orders in its upper table. Historical orders use a separate **Exchange and mode** selector with one entry per exchange and Live/Paper mode. Current and saved paper simulations are selected automatically; users do not choose simulation IDs or date-labelled runs. The upper table's account filter does not exclude saved histories from the lower view.

History starts with the last 30 local calendar days, including today. **Activity from / Through** include orders placed or filled during those days. Clear either date for an open bound, or both for all history. A Through date includes the entire local day, including daylight-saving changes. Results combine matching histories, sort by placement time, and display 20 orders per page. Search, role, side and status filters apply to the entire loaded date selection. Exports use the same selection.

Each read retains the daemon's account, mode, market and simulation checks. Repeated order IDs in separate simulations remain distinct. Date bounds reach the reporting worker as decimal millisecond strings (`from` inclusive, `to` exclusive) and use existing history indexes. Reads do not modify the ledger, matching algorithm, trading permissions or market-rule checks.

Opening a non-cancelled order shows **Buy / sell compatibility**. Green acquisition lots connect to red sales using the daemon's recorded allocations and net realized profit. Selecting a sale shows all linked lots, including those beyond the graph's normal first page. A buy lookup follows its recorded lot IDs within that account, simulation and market, including sales outside the list's date range. Matching evidence does not imply that every sale was profitable. Unfilled orders and orders without verified matches show a standalone bubble and an explicit explanation; they never receive invented links or profit. Cancelled orders retain their ordinary details without the compatibility graph.

History discovery, date queries and match lookups display progress. Stopped or failed searches do not present partial results as complete. Empty results explicitly say that no orders or confirmed matches were found. Changing the scope or dates invalidates earlier requests. The market graph and order inspector have independent graph state.

Verification: `tests/gplus-history.php`, `tests/webui/order-history.mjs`, `tests/webui/inspector.mjs`, `tests/webui/sales.mjs`, and the M6 protocol/capability/operator tests. Browser tests use synthetic data and no exchange connections.
