# Telegram interface decisions · TG1–TG40

This is the consolidated specification, not a list of shipped commands. It supersedes earlier Telegram proposals. The [permanent interface requirements](INTERFACES.md) govern every decision. See the [WebUI backlog](WEBUI-PARITY.md) for prerequisites. See the [Telegram Proxy project reference](M-PLAN.md#external-dependency). Delivery, caching, routing, response aggregation and offline queue behaviour below describe expected external service behaviour. Client work covers requests, authorization, response metadata, acknowledgements and presentation only within that integration boundary.

## Architecture and access

### TG1 — Official bot and delivery

Use only the official bot through the independent Telegram proxy. TG1.2 customer-owned bots was withdrawn. Trademinator Server stays outside Telegram messaging. Clients initiate outbound long polls and retain execution authority. Use Client-controlled caching only for explicitly reusable reads. Support ETag revalidation with incremental SHA-256 over report bytes and supply authorization scope and expiry metadata. The external service handles Telegram file reuse and cache storage scoped to authorized user, chat, instance, parameters, format and permission version. Reject stale authorization. Never cache secrets, proofs or actions. Label permitted offline snapshots with generation time.

### TG2 — Remote operations

Offer authorized monitoring, reports, intelligence refresh, account access rechecks, reviews and operational controls within WebUI coverage. Manual BUY, SELL and cancellation require actual shared operations before exposure. Evaluation can have financial effects and is distinct from a user-directed order. Exclude changes to exchange credentials, trading strategies, allocation rules, withdrawals, transfers and administrative security settings.

### TG3 — Pairing

Use a temporary single-use pairing code and explicit local WebUI approval of the numeric Telegram identity and permissions. Allow revocation there. Ordinary pairing does not require TOTP.

### TG4 — Multiple operators

Support several users per instance with independent identities, exchange/account restrictions, notification settings and audit trails. Apply scope limits to discovery and aggregated results as well as writes.

### TG5 — Permissions

Start with Administrator, Trader, Accountant and Observer templates. Allow individual capability overrides in the WebUI. Telegram cannot grant permissions. Even an Administrator remains within the Telegram subset.

### TG6 — Multiple instances

Support a unified overview and instance-labelled results. Each paired Client independently receives requests, checks applicability and permissions, and acknowledges delivery. Resolve actual account, simulation, market and mode identities using the daemon. Never rely on exchange name alone to select a unique trading account.

### TG7 — Grouping and parity

Group independent replies by request reference. Preserve Client attribution. No proxy financial calculations or cross-instance totals absent an equivalent shared report in WebUI. Apply TG7.1 feature parity to every subsequent decision.

## Commands and sessions

### TG8 — Interaction

Use text and reply keyboards only. No callback routines. Missing information after context resolution produces a syntax error with corrective `/use` and/or complete command examples using authorized resources. Do not start an interactive parameter questionnaire.

### TG9 — Positional syntax

Accept `/use binance live` followed by `/orders BTC/USDT` or a complete `/orders bitso live BTC/MXN`. A valid complete command updates applicable context. Show the fully expanded command when inheriting parameters. Never echo secrets. Invalid and unauthorized commands cannot change context.

### TG10 — Remembered parameters

Remember exchange account, live/paper mode, market, timeframe and output format. Inherit only applicable fields. Never inherit date ranges, quantities, prices, financial amounts or confirmations. Follow TG18 for special scope expansion.

### TG11 — Output

Default to `auto`. Offer text, CSV, PNG, PDF and JSON only where the corresponding WebUI operation supports the information and format. List available choices on an unsupported explicit request. Reuse shared report data, redactions and export schemas.

### TG12 — Persistence

Keep non-secret context across restarts until replaced or cleared. `/context` and bare `/use` display it. `/clear` resets it. Context never extends authentication, proof or confirmation validity.

### TG13 — TOTP and restricted commands

Use separate credentials linked to paired Telegram users. The administrator generates an unassigned credential with an enrollment password in WebUI and delivers the secret and password offline. Delete unused credentials after 24 hours. Enroll through `/totp enroll <password> <code>` or by selecting an existing paired user in WebUI and verifying the password and code. Reject ambiguous matches, rate-limit attempts, prevent replay and discard the enrollment password verifier after use.

`/totp unenroll` requires explicit confirmation without a TOTP. Revoke only the user's own credential, invalidate pending protected actions, audit and warn the administrator. Replace by unenrolling and enrolling again. No secret retrieval through Telegram. Never put sensitive arguments in Client logs, history, reconstructed commands, proxy caches or context. Telegram transport still carries submitted secrets. Multiple authenticators per user were left undecided.

Require individual TOTP for manual BUY/SELL, direct cancellations, deposit confirmations and financial classifications where supported. See TG22 for resume. Reject permission failures even with a valid code and show unauthorized trading attempts in WebUI Warnings. Existing daemon proof requirements still apply, including for reviews, rechecks and credit changes.

### TG14 — Confirmation

Show the exact operation, scope, mode and available financial impact before `/confirm <TOTP>`. Use `/cancel` to abort a pending confirmation. Allow one pending protected operation per user per instance for 60 seconds. A new request invalidates the old one. Bind proof to the displayed action and revalidate before execution. Never use a confirmation as permission to alter an order.

## Notifications and control

### TG15 — Notification scope

Inherit preferences from user defaults through account, mode and market overrides. Most specific permitted setting wins. Always apply access restrictions.

### TG16 — Administration

Allow personal preferences through Telegram and WebUI. Administrators set mandatory, optional or prohibited delivery in WebUI. Mandatory delivery cannot reveal unauthorized information.

### TG17 — Delivery and long polling

From detection to submission, target critical within 1 minute, high within 3 minutes, normal within 5 minutes and informational best effort when services are reachable. Administrators set defaults and minimum severity. Users can raise severity. Group related events without postponing deadlines, suppress duplicates and report recovery.

Use outbound long polling with immediate delivery when work arrives. Maximum waits are 5 seconds during critical incidents, 60 seconds normally and up to 300 seconds when idle. The proposed 15-second high interval was not separately approved. Send notifications independently of polling. These intervals never control exchange synchronization.

### TG18 — Unified pause and resume

Use only `/pause` and `/resume` for this purpose. Earlier separate emergency commands are withdrawn. Expand missing scope dimensions to every applicable authorized target, even with narrower saved context. Display every fully expanded command and outcome, splitting long responses as needed.

| Example | Authorized scope |
|---|---|
| `/pause` or `/resume` | All applicable markets across paired Clients |
| `/pause binance` | Every Binance market in either mode |
| `/pause bitso live` | All live Bitso markets |
| `/pause ndax SOL/CAD` | Both configured modes for the pair |
| `/pause ndax SOL/CAD paper` | Exact paper target, or error if absent |
| `/resume bitso BTC/USD` | Matching operator-paused markets |
| `/resume P-1042` | One unambiguous pause record |

Each independently paused target has a unique identifier. Repeating a pause keeps the identifier and records the request. One authorized resume clears that operator pause only. Preserve it across restarts until explicitly released. Never clear an independent commercial, data-gap, financial, authentication or reconciliation restriction. Require the shared operator control in WebUI first. TG31–TG33 govern offline behaviour.

### TG19 — Discovery

Maintain an extensible `/list` catalogue. Start with exchanges, accounts, markets, pauses, instances, wallets, orders, permissions, notifications, formats, timeframes and commands as available. Inherit context and allow hierarchical filters. `/list all` bypasses context for all categories. `/list pauses all` does so for one category. Neither bypasses permissions.

### TG20 — Help

Show authorized commands in `/help`. `/help all` includes restricted commands and prerequisites without revealing private resources. Support command and subcommand help from shared metadata. Never suggest an unavailable financial operation as executable.

## Authorization and routing

### TG21 — Pause effects

Delegate order handling to the shared daemon operation. The earlier configurable default of cancelling BUY orders and preserving SELL orders is a pending Client requirement, not permission for Telegram to cancel anything. The same applies to administrative preauthorization. Until supported and authorized by the daemon and WebUI, do not offer that policy or map pause to a different operation.

### TG22 — Resume proof

WebUI administrators select Telegram recovery restrictions within daemon limits. Default to dedicated permission plus TOTP. Alternatives discussed were permission alone or requester/administrator restrictions. One TOTP covers one frozen, displayed batch per instance. Recheck every target independently. Newly added targets require another confirmation. Do not recreate cancelled orders through the interface.

### TG23 — Multiple confirmations

Use `/confirm andres <TOTP>` to select an instance. Allow the short form only when exactly one pending request is established across instances. If identity or uniqueness is uncertain, require explicit disambiguation. Never share verification credentials across instances.

### TG24 — Automatic responsibility

Ordinary commands need no instance selector or remembered instance. Identify the originating Client in every result. Scope a single-target operation unambiguously. Distinguish intentional multi-target expansion from an ambiguous account. TG23 applies to confirmations.

### TG25 — Response aggregation

Track `ACCEPTED`, `NOT_RESPONSIBLE`, `COMPLETED`, `DENIED`, `FAILED` and `TIMEOUT`. Suppress individual non-responsibility replies. Show a collective no-match warning only if every addressed Client explicitly declines responsibility. Always identify timed-out Clients, including alongside successful results. Preserve genuine denials and failures.

### TG26 — Distributed context

Keep per-user local session state through the owner's Session package. Synchronize opaque context updates through the proxy before interpreting dependent commands after reconnection. Package integration details remain pending. Synchronizing committed context never replays an undelivered action.

## Timing and offline behaviour

### TG27 — Acknowledgement

Default to a configurable 60 seconds from proxy receipt. Acknowledge responsibility independently of completion. Release available responses promptly and warn about missing acknowledgements under TG25.

### TG28 — Response deadlines

Measure configurable UI deadlines from acceptance. Defaults are 1 minute for monitoring, 3 for intelligence refresh, 10 for financial reports, 30 for historical CSV, 30 for reconciliation and 2 for trading. Show unresolved status on timeout. These deadlines never kill a worker, extend a proof, change daemon deadlines or authorize a retry.

### TG29 — Progress

By default edit one progress message after 10 seconds and every 30 seconds thereafter. Show elapsed time, measurable progress and reliable estimates where available. Allow adjustment or disabling of intermediate updates. Replace with the result promptly and deliver attachments separately if necessary.

### TG30 — Late responses

Edit the original timeout message when possible, otherwise identify the delayed result, instance and elapsed time in a new message. Communicate confirmed financial outcomes once to authorized recipients. A late result is never a reason to execute an expired request.

### TG31 — Disconnection

Report known offline Clients promptly and show restoration. Only undelivered `/pause` requests persist until acknowledged. Discard other undelivered commands, including confirmations, context changes and resume. TG1 permits authorized cached reads without queueing. Preserve existing daemon duplicate and uncertain-execution protections. Do not introduce a separate financial replay ledger.

### TG32 — Persistent acknowledgement

Track each Client separately. Receipt alone is insufficient. Acknowledge applicable pauses after durable local suspension. A non-responsible reply ends delivery for that Client only. Report denials and failures honestly. Track any daemon-required outstanding cancellations separately with critical warnings until resolved. An offline request cannot guarantee that trading has stopped.

### TG33 — Return to operation

Process applicable pending pauses before permitting corresponding resumption. Use the daemon's reconciliation and readiness checks when resuming or recovering exchange connectivity. A Telegram transport interruption alone does not establish an exchange outage. Surface outstanding cancellations and per-target failures. Unaffected eligible markets may proceed. Never queue a failed resume for later automatic execution.

## Daemon-owned decisions

### TG34 — Checkpoints

Use existing [M3 recovery](../m3/Runtime.php) and [Hard H eligibility](../m3/HardPoints.php), including the applicable verified checkpoint and soft recovery evidence. Let the daemon assess capture eligibility on pause. Never force promotion, cancel orders to qualify, discard history or block suspension for lack of a new checkpoint.

### TG35 — Account synchronization

The daemon schedules synchronization, observation, reconciliation and recovery for active and inactive accounts. Display its status. Do not add Telegram scheduling, reduce observation frequency or change account work based on UI activity.

### TG36 — Intelligence and entitlements

**Follow the daemon exactly.** Withdraw the Telegram rule to poll until paid expiry and suppress renewal. [M2 Runtime](../m2/Runtime.php) controls scheduled polling and manual refresh eligibility. [CommercialRuntime](../m2/CommercialRuntime.php) applies Server authority. In the reviewed version, stopping disables scheduled intelligence polling and manual refresh requires an eligible active market. Show the result and reason. Never infer permission from prepaid time or alter renewal, ownership, credits or schedules.

### TG37 — Manual trading eligibility

The daemon decides whether trading is allowed. The previously proposed SELL-only default while paused requires a separate shared Client decision if unsupported. No Telegram override, synthetic signal or temporary reactivation. Expose only supported, authorized operations also available in WebUI.

### TG38 — Existing orders and replacement

**Follow the daemon exactly.** Withdraw the independent replacement policy and automatic selection of orders to cancel. Use [Execution](../m5/Execution.php), the [paper engine](../m4/Engine.php) and the [Two-Order Rule](TWO-ORDER-RULE.md) as applicable. Present authorized reservations, conflicts, effects and outcomes. Never choose cancellations, free inventory or calculate replacement terms in Telegram.

### TG39 — Partial fills and cancellation races

**Follow the daemon exactly.** Withdraw the interface choice to abort, resize or require a recalculated replacement. Report the daemon's verified fills, remaining commitments, reconciliation and final outcome, including no order or uncertainty. A new confirmation cannot manufacture an order or resume a completed evaluation.

### TG40 — Order types

Only expose operations and order types the daemon and WebUI already support for the target. The reviewed [live adapter](../m5/CcxtExchange.php) submits limit orders with GTC handling. This is an implementation observation, not an operator order-entry API. Never translate unsupported types or submit directly to the exchange.
