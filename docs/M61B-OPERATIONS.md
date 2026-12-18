# M6.1B operational WebUI

This update applies to the Client at cc0cfa6 with both M6.1A patches installed. It adds no Server dependency, schema change or Composer package. Restart the Client once to load the new command and worker code. Reopen the existing Client URL and sign in. Tensor acceleration is optional.

## Monitoring

- **Dashboard** opens after sign-in. Counts follow the selected mode, account and search. Paper simulations and exchange wallets have separate identities. An exchange account can be visible with live execution disabled.
- **Markets** shows the simulated book midpoint or last exchange trade, the Main and Backup limits with remaining amounts, and the next evaluation. Select a pair to inspect its signal, forecast, order relationships, distances, estimated fill times and matched sales. Clock labels use the daemon schedule. A due time never initiates an evaluation in the browser.
- **Orders** includes partial fills and unrecognized orders. Orders awaiting reconciliation appear separately from confirmed open quantities. Only journal identities scoped to the account, exchange and pair can label a live order Main or Backup.
- **Wallets** shows available, reserved and total amounts in each currency. Paper holds use the engine's remaining reservations. Live values come from the last account synchronization. Missing balances stay unavailable.
- **Decisions** shows the latest observations. The inspector separates the signal timestamp from the latest execution review. An older live review can predate the current signal. The latest five matched sales are shown when available. Aggregate returns cover all matched sales in the underlying snapshot.
- **Warnings** lists stale or incomplete observations, account reviews and unresolved order identities. When data is incomplete, use Activity for the underlying events. Absence of an order in a partial view cannot establish its exchange status.

## Boundaries

The six new views use authenticated, read-only WebSocket commands. Activity and Instance keep their existing controls and authorization rules. Opening a monitoring view never refreshes the exchange, requests intelligence or changes a trading schedule. No credentials are needed in the browser beyond the existing Client sign-in.

Visible monitoring pages request a local snapshot approximately every three seconds and coalesce activity notifications. The paper worker answers asynchronously. The first view can show a waiting message. The worker caches a projection by event sequence. An unsuccessful read is marked stale. Switching to Activity or Instance stops monitoring requests. Locking the session clears the displayed data.

Large responses omit detailed sale matches before omitting markets and report the omission. The existing Server status cache supplies schedules for at most 50 configured exchange markets. The Client reports limited coverage when this cap is reached. Exchange chart links use the existing supported venue mappings.

## Verification

Run the following in a disposable checkout with the locked dependencies installed.

```sh
composer test:m61b
php tests/m4-config.php
composer test:m6
```

The WebUI does not grant live authorization or complete the seven-day M6.1A paper trial.
