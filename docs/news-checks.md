# Extra intelligence checks

Use the matching Server patch. Apply this patch at the Client repository root with
`git apply --check trademinator-client-news-49f35ef.patch`, then repeat without
`--check`. Restart the daemon and reload its web UI after updating. Normal Composer
autoloading covers the new classes. Refresh the class map on authoritative installations.

## Operation

The commercial owner can open the credits view and use **Extra intelligence checks**.
Paper defaults on for current production models on the same exchange and subscription.
Live defaults off. A global switch and a per-subscription permission must both
allow the mode. Changes require administrative reauthentication. Enabling live can
lead to real orders through the existing M5 strategy. The Server must allow the
corresponding mode and market. A pending check alone cannot issue an order.

The Client advertises active workers, mode and next evaluation times through
the existing heartbeat. The Client reads the API appendix at `meta.news`, with
a top-level `news` fallback. A failed or stale heartbeat cannot add timers.
Delivery latency includes the heartbeat interval.
Schedules and acknowledgements are kept in a local SQLite file in the commercial
directory, scoped to the instance and Server credential context. Keep this
directory private. Closed records are pruned after 90 days. Keep system clocks
synchronized. A stale registration stops advertising automatically.

An extra timer never claims a regular scheduler slot. When a regular or manual
check is about to run within five seconds, the Client waits if the timer will
still be valid. A coincident check requests fresh evidence once. A failed
combined check falls back to the ordinary request within existing deadlines.
An extra request uses only the latest open exchange candle on the selected
trading period. No synthetic candle enters closed history. Missing candles,
expired evidence, an inactive subscription or wrong model prevent extra action.
A transient failure may retry once with the same request ID and body before
expiry. After worker handoff a crash can leave an unknown outcome. The Client
does not replay that handoff. A restored pending timer still requires fresh
Server validation. Never restore an old copy of the timer database over an
active instance.

Review timers and recent responses in the credits view. A checked status records
an intelligence response, not an execution. Order history carries the trigger
when captured. Owner charts can show or hide N markers for orders with this
evidence. To roll back, disable both modes, allow active workers to settle, then
stop the daemon before reversing the patch. No financial schema changes are needed.

## Offline validation

Run `php tests/news-checks.php` for a fake-clock paper simulation with a mock
Server. The test creates its own temporary directory. No exchange or network
access is needed.

For the portfolio experiment run
`php bin/news-compare.php capture.json fixed-seed`. Supply a JSON object with
the usual validated paper settings in `config` and chronological paper replay
events in `events`. Include common book, trade, candle and FX observations.
Each evaluation needs the normal m6.1c event fields and recorded signal evidence
including decision time. Label `intelligence.trigger` as scheduled, news or
control. Supply independent non-news checkpoints with point-in-time Action
Intelligence outputs, recorded with the same model policy and assumptions.
Ordinary logs alone do not contain these control evaluations. Avoid manual or
combined slots in the experiment. Freeze the candidate grid and seed before
inspecting returns.

Three isolated TwoOrderEngine instances replay the same market observations.
All receive scheduled evaluations. Only the second receives news checks and
only the third receives a deterministic equal count of control checks per
symbol. Missing controls reject the comparison. Output includes the selected
control times, balances, realized profit, fees, drawdown, coverage and ending
equity at fresh direct bids where available. A bid mark ignores slippage and
liquidation fees. Review gaps and coverage before interpreting returns.
Compare 7, 30 and 90 day windows separately. No report automatically enables
live trading.
