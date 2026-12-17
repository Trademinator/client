# M6.1A installation and verification

Apply the Server patch first. It adds POST `/api/v1/client/markets/{subscription}/replay/hypothetical` alongside replay inference. Refresh cached Laravel routes after installing it. No schema migration is required. Use a shared persistent Laravel cache across HTTP workers. A lost context disables that Backup until the next evaluation.

The Client update applies on top of 3f8a0e6, which already contains the initial M6.1A patch. Install the locked dependencies, including Rubix ML, before restarting the Client. Use a separate checkout for staging when a paper daemon is running. Keep its current checkout and vendor directory intact until the planned restart.

## Offline checks

Use a disposable checkout with PHP, BCMath, ctype and PDO SQLite.

```sh
composer install
composer validate --strict
composer test:m61a
composer test:profit
composer test:m5
composer test
```

The seven-day simulation advances a fixture clock over 21 scheduled evaluations. Real-time paper acceptance requires a separate uninterrupted observation period. Keep real-money testing disabled pending M6.1B visibility and explicit owner authorization.

## Inference and accounting

- An eligible signal supplies a private expiring context, model identity, confidence and closed-candle volatility. The Client gathers shorter completed candles and keeps partial volume separate. It sends one candidate at a time, binding the model, context, observed candle, elapsed milliseconds and projected instant. Missing evidence, expiry and incomparable answers prevent a new Backup. The first same-side answer with strictly greater confidence must also pass the financial and exchange checks.
- The Server verifies access and model identity, extends observed extrema, checks volume and runs isolated inference. Forecasts never become training candles or production signals. Paper captures the answers for offline replay.
- The Client uses free balances and remaining holds for the pair limit. Profit checks SELL lots. A confirmed managed Main can acquire a Backup on a later actionable review. Unresolved writes block further submissions. During interrupted Backup recovery, an unexpired confirmed Main stays open pending exchange and ledger verification. An unidentified outstanding order requires reconciliation.
- Weekly financial review runs only on configured live accounts. It starts Saturday at 23:00 local time and adapts to observed activity and duration. It releases the trading lease while downloading history, excludes calibration, and checks the financial generation again before applying history. A concurrent change forces a retry. Existing M3 discrepancy handling can suspend the account.
- The calibration process scores directional regression and historical fallbacks on completed windows. It prefers lower volume and range in the last day of each week, and can run early on sustained normalized error. The initial CPU ceiling is 5 percent where process CPU accounting is available. Representative hardware benchmarks and tuning remain outstanding.
- The WebUI reads worker snapshots. Manual evaluation requires administrator confirmation. Feedback stays in the browser. Paper corruption recovery quarantines damaged state and starts a fresh simulation. The live journal is separate.

## Release limitations

The weekly review still needs a fixed historical cutoff with per-market isolation under concurrent writes. Retention is conservative when repricing Main, when cancellation races occur and when an exchange cannot identify an order. Exchange-specific rejection classification and all dedusting boundaries still need venue fixtures. Historical calibration uses candle excursions and asymmetric errors without historical order-book execution reconstruction. Validate countdowns, market links and decision displays in a browser before relying on them operationally. The acceptance criteria in TWO-ORDER-RULE.md remain authoritative.
