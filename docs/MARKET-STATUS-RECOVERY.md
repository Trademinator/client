# Paper market status and model recovery

Automatic current-production paper runs recover from a recognized HTTP 409
`model_unavailable` response by discovering the unique ready current production
model for the affected subscription, exchange and period. Legacy automatic runs
whose settings already contain a resolved model ID are supported. Explicit model
IDs in custom runs, historical runs and shadow models remain pinned.

Recovery uses the existing permission-checked Server requests and bounded retry
schedule. Discovery failures, denied permissions, malformed or ambiguous model
catalogues, and a catalogue still naming the rejected model do not authorize a
decision. The worker checks its lease before persisting the replacement. It then
re-enters normal evaluation, including fresh book, market-rule and permission
checks. A paused market resumes only after inference succeeds.

Only the resolved model pointer is updated under the paper writer lock. Original
settings, simulation identity, balances, orders, fills, acquisition lots and past
events are retained. Recorded inference responses preserve deterministic replay.
Restarting retains a successful replacement.

Inference warnings include the HTTP status and an allowlisted model failure code.
Raw Server messages, response bodies and credentials are not copied into status.
The market view retains the inference warning across price updates and model
discovery; successful evaluation clears it.

Paper-market freshness uses the next scheduled observation and a 30-second grace
period while the worker sample is current. A worker sample older than 15 seconds
is still reported as stale. Views without scheduling evidence retain the existing
age-based fallback. The price timestamp remains visible, and these presentation
rules do not relax execution freshness or change network polling frequency.

Run `composer test:market-status` for recovery, permission, rule-change, worker
status and UI freshness regressions. Run `composer test:m4` for the complete paper
trading suite. After applying the patch, restart the Client and reload its WebUI;
no database migration or history reset is required.
