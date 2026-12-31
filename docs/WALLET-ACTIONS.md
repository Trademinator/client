# Wallet actions

The Wallets page offers **Sync & reset** for connected live accounts and current paper accounts, including a failed paper worker. **Add money** is available only in paper mode. Archived simulations are read-only.

## Add money (paper)

Choose any available currency on the execution exchange, including currencies with no current balance, and enter a positive amount. Amounts retain up to 24 decimal places. Administrator confirmation records the deposit timestamp; the worker obtains historical price evidence for each configured paper market in which that currency is a base or quote. Quote-currency evidence uses the inverse rate. The existing historical-price estimator supplies the applicable candle's opening price, never a later candle or closing price. A missing required rate prevents the entire deposit.

The deposit creates one physical currency lot with its dated rates. Spending the currency as a quote reduces that same inventory. Compatibility checks use the recorded basis; replay uses recorded evidence without another network lookup. Deposits count as external contributions in performance reports, not trading profit. Repeated delivery of the same request cannot credit the wallet twice.

## Sync & reset (paper)

Choose a connected account on the same execution exchange and confirm the destructive action. The Client requests fresh exchange synchronization and waits for a completed, consistent wallet snapshot. It then atomically replaces the selected simulation's wallets and active orders, removes its previous events, fills, archived operations and history indexes, and assigns a new simulation identity. Other paper accounts and live data are preserved.

Free and reserved balances are retained. Copied active orders subsequently execute only in the simulator. Unknown acquisition costs remain unknown; they cannot authorize new automatic sales or become fabricated realized profit. Existing exchange sell orders can be simulated even if they were placed at a loss. Existing permission checks, fresh market rules and automatic-order profit checks still apply.

An active exchange order must have a configured paper market and a usable limit price. If it does not, the action explains the missing requirement and preserves the simulation. Add the required paper market before retrying. An unavailable, stale or inconsistent exchange snapshot likewise leaves existing paper data intact.

## Sync & reset (live)

In live mode this button opens **Sync from exchange**. It only schedules the existing exchange refresh and reports success after a fresh successful reconciliation. It does **not** reset or rebuild local data, erase history, create a recovery job, or place/cancel exchange orders. Normal reconciliation may ingest new exchange history and update current wallets and order states. Blocked credentials use the existing access-recheck rules.

This is an exchange refresh, not database repair. A database problem that prevents the daemon from starting must be addressed using the existing backup/recovery tools.

## Progress and verification

The dialog loads currencies/accounts asynchronously. After confirmation, Wallets displays progress and the final success or failure. Request IDs and simulation identities protect against duplicate deposits, duplicate resets and stale browser actions. Reload Wallets after a disconnect before retrying. Mutations use the existing administrator reauthentication boundary; reset also uses the critical-operation confirmation/TOTP rules.

Run `composer test:wallets` for deposit, reset, live-refresh and WebUI DOM integration checks. The WebUI checks require `npm ci --prefix tests/webui`. Related regression suites include `tests/m4.php`, `tests/m4-store.php`, `tests/m4-archive.php`, `tests/m4-market-checks.php`, `tests/m61a.php`, `tests/m3-runtime.php`, `tests/m3-access-recheck.php`, `tests/m63a-capabilities.php`, `tests/m6-protocol.php`, `tests/m6-wallet-activity.php`, `tests/gplus-profit.php` and `tests/gplus-performance.php`.

After applying the patch, restart the Client daemon in its existing screen session and hard-refresh the WebUI. Database additions are created automatically by the paper store; no exchange action is performed during installation.
