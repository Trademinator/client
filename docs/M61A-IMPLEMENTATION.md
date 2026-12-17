# M6.1A Client implementation status

Review patch against Trademinator/client main at 912b834. The approved design is in TWO-ORDER-RULE.md. This patch remains under development. Leave real-money execution disabled.

## Running the offline checks

Use a disposable checkout with the locked Composer dependencies, PHP BCMath and PDO SQLite.

```sh
composer install
composer test:m61a
composer test:profit
composer test:m5
composer test
```

The short simulation runs seven daily candles and three evaluations per day. The separate real-time paper trial still needs seven days of continuous operation. Live tests require M6.1B visibility and separate authorization.

## Client changes

- Newly created runs use TwoOrderEngine. Historical M4 events retain their original simulator until an event tagged with the newer version. Replay applies that transition at the same event. Paper simulation UUIDs live outside the deterministic financial state. Invalid stored run JSON is quarantined under a new name when ensure checks the run.
- BUY sizing limits ordinary aggregate exposure using the original free quote reference and handles a residual below the minimum. The Profit package checks SELL capacity against remaining lots. Existing partial fills remain eligible for retention. Live order review checks the journal, exchange observations and the M3 account snapshot before keeping orders. Unknown outcomes still require reconciliation.
- The paper worker records hypothetical answers for offline playback. New production Backups require a positive comparable response. The previous signed-speed projection in the M5 strategy API is only a legacy candidate. Execution replaces it before submitting a production Backup.
- WebUI paper evaluation details show the observed book midpoint and recent sales with lot-level matches. Percentages use aggregate matched cost. Feedback is stored locally in the browser and export covers the selected decision only. The CPU control requires administrator reauthentication.
- A weekly review uses a full M3 history read for explicitly enabled live accounts. It preserves the normal H1 verification and candidate capture path. The deadline starts at local Saturday 23:00, persists over restart and advances only on success.

## Proposed Server interface

Server main does not advertise this capability. Until it does, the Client continues with Main only. The Server must validate the subscription, authenticated account, market, active model version, historical context and projected time, and isolate all derived features from stored candles and training. No request may alter trading state.

The production signal and replay inference signal need numeric confidence, model_id, expires_at_ms and backup_context. A supported context supplies supported=true, a version-bound context_id and server_atr as a positive decimal string. The wider ATR contract also needs ATRP, timeframe, lookback, smoothing and closed-candle timestamp. Server volume fallback uses observed, an OHLCV array for the current candle, and elapsed_ms. The Client prefers completed local observations.

Proposed POST endpoint `/api/v1/client/markets/{subscription}/replay/hypothetical` accepts one model_id, context_id, projected_at_ms and candle array per request. It returns those same identifiers and projected time, the tested decimal price, comparable=true, action and numeric confidence. An unsupported partial candle must return comparable=false. The Client requires a matching action and strictly greater confidence. It checks prices and eligibility again before submission. The endpoint must participate in the existing commercial and rate-limit controls.

## Provisional choices and release gaps

- The current estimator uses local least squares in PHP with a provisional R-squared floor of 0.10. Rubix integration remains open. Direction adjusts the distance by up to 10 percent. The initial residual tails are 15 and 85 percent. Concentration detection uses a MAD multiplier of 3 with a 50 percent median floor. Radius coefficients are both 0.5. Retention uses one tick or 0.25 times local ATR where available.
- The daemon scores regression lookbacks and residual tails in cooperative steps with a measured CPU budget. The current scoring proxy uses candle ranges and double weight for missed prices. Full historical execution simulation, competition against the historical fallbacks, normalized deterioration, activity-aware scheduling, dedicated worker isolation and representative benchmarks remain open.
- Weekly review still uses the financial lease. Independent cutoff-based historical comparison alongside trading, adaptive quiet-window selection and per-market discrepancy isolation need further work.
- Complete independent live scheduling, manual evaluation coalescing, reconciliation of external and missing orders on every restart, selective replacement after cancellation, exhaustive dedusting and per-exchange rejection classification remain open. The initial cooldown treats three confirmed unknown Backup rejections as a trigger, doubling from one minute to one hour. Uncertain writes retain the existing recovery fence.
- Whole-file SQLite corruption recovery, lightweight checkpoint compaction, complete live WebUI details, per-market links, automatic refresh of an open countdown and full end-to-end validation remain open. This implementation only isolates malformed individual paper run state. Do not enable live trading from this patch.

## Verification in the build workspace

PHP 8.3 was available with BCMath. A temporary dependency loader used the pinned Profit v1.0.0 source and version information from composer.lock. The complete Composer dependency tree and PDO SQLite were unavailable. The new arithmetic, paper timeline and competition tests passed, as did the existing strategy, fill estimate, activity and language tests. PHP storage, full financial integration, commercial regression, UI and exchange testing remain outstanding. SQLite SQL compilation was checked separately. No order was transmitted.
