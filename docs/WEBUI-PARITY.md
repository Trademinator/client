# WebUI capabilities required for Telegram

Baseline audit of Client `d1ec23a`. W1 is implemented in [M6.3A](M6.3A.md). [M6.3B/C](M6.3BC.md) delivers W2 and the management/report foundations of W4–W6; later transport, credentials and operational controls remain open. Apply the [interface contract](INTERFACES.md) and [TG decisions](TELEGRAM.md). Deliver each WebUI workflow before or with the matching Telegram workflow. Capture equivalent actions and report fields for the planned Text UI.

See the [Client milestone plan](M-PLAN.md) for implementation order and acceptance checks.

## 1. Shared access and administration

- [x] **W1 · Capability catalogue and parity tests** (TG2, TG7, TG19–20, TG40). [Registry](../m6/Registry.php) exposes the [shared catalogue](../m6/capabilities.json); [M6.3A](M6.3A.md) records 125 entries, source/contract drift checks, failing parity fixtures and real browser export validation. Current CLI, planned Text UI and disabled Telegram mappings remain distinct. Actual per-user and cross-interface equivalence must be tested as later features ship.
- [x] **W2 · Pairing and operator management** (TG3–5). Add a WebUI Telegram section with pairing code generation, approval, revocation, user identities, role templates and scoped overrides. Test two users on the same account with different grants. Filter every view, warning, attachment and aggregate before delivery.
- [ ] **W3 · Individual credentials and confirmations** (TG13–14, TG22–23). Add offline provisioning, expiring orphan records, enrollment against an existing user, reset, revocation, metadata, pending confirmations and cancellation. Reuse [Auth](../m6/Auth.php) and [Totp](../m6/Totp.php) where applicable. Keep the browser administrator credential separate. A Telegram code cannot substitute for an unrelated WebUI proof.
- [ ] **W4 · Audit and Warnings** (TG5, TG13, TG25, TG31–32). Extend existing Activity and Warnings with redacted command history, denials, user and instance attribution, enrollment changes, failed delivery and unresolved operations. Never expose codes, secrets or enrollment passwords.

## 2. Monitoring and reporting

- [ ] **W5 · Multi-instance scope and results** (TG6–10, TG12, TG18–20, TG23–26). Extend discovery and existing filters to support authorized cross-instance views, explicit target previews, context inspection/reset and grouped per-instance results. Preserve partial coverage, distinguish timeouts from declines and avoid double counting. Verify that WebUI can cover the same selection and batch as Telegram.
- [ ] **W6 · Report and export parity** (TG1, TG7, TG11, TG19). Inventory formats per report. [Order inspector](../m6/web/inspector.js) already exports CSV, JSON and PDF. [Charts](../m6/web/charts.js) render data. Add missing equivalents such as chart image export before enabling them remotely. Share data, calculations and field restrictions. Compare actual exported values and authorization with the screen. Do not promise every format for every report.
- [ ] **W7 · Notification settings** (TG15–17). Add administrator policy, severity floors, user defaults, account/mode/market overrides, personal preferences, delivery settings and recovery visibility. Verify mandatory alerts cannot override account permissions.
- [ ] **W8 · Connection and request status** (TG25–32). Display Client connection state and status reported through the [external Telegram Proxy interface](M-PLAN.md#external-dependency), including last contact, queued pauses, acknowledgements, progress, timeouts and late outcomes. Expose configurable deadlines and progress preferences. Show known offline state separately from an unconfirmed execution result.

## 3. Operator actions requiring shared services

- [ ] **W9 · Pause and resume** (TG18, TG21–23, TG31–35). Expose durable operator pauses, unique identifiers, source and scope, idempotent repeats, authorized bulk preview, per-target results, configured recovery proof and outstanding cancellation status. Test overlapping scopes, restarts, disconnected delivery and independent commercial or reconciliation blocks. [Market stop](../m2/Markets.php), paper data gaps and [commercial emergency instructions](../m2/Emergency.php) have different meanings. Do not alias them to user pauses. Resolve any missing pause cancellation behaviour in the daemon first.
- [ ] **W10 · Manual order entry and individual cancellation** (TG2, TG13–14, TG37–40). Provide shared, daemon-authorized operations and WebUI controls before offering them remotely. Verify scope, price, quantity, order identity, applicable proof, execution outcome and stale requests with fixtures. [Evaluate orders](../m6/web/app.js) requests a strategy review and can affect orders. It does not accept a user-directed side, price and quantity. Resolve unsupported requests in the Client project. No new order types, replacement rules or partial-fill policy follow from this backlog.

## M6.3B/C delivery status

W2 now has versioned independent grants, single-use pairing, explicit local approval/revocation and WebUI management. Verified identity claims await the authenticated transport in D. W4 has redacted audit and warnings; credential and delivery events follow F/E. W5 has scoped grouped reports, independent source-window consent and local context controls; help/lists/distributed Session integration remain D. W6 has shared scoped data, exact exports and candle PNG. Current-simulation and whole-account reporting limits are recorded in [M6.3B/C](M6.3BC.md); no broader scope or private chart overlay is implied. Keep remaining checklist items open until all their later dependencies are delivered.

## Existing workflows to reuse

Use [Foundation](../m6/Foundation.php) and the services behind the registered commands. Verify actual role-scoped WebUI parity before enabling any integration.

| Workflow | Existing entry points |
|---|---|
| Monitoring and history | `status`, `operations.snapshot`, `market.detail`, `wallets.activity`, `orders.scopes`, `orders.history`, `orders.estimate` |
| Performance and charts | `sales.read`, `performance.read`, `chart.read` |
| Reviews, including account access recheck and batch confirmation | `reviews.account`, `reviews.action` and [ReviewDesk](../m3/ReviewDesk.php) with existing ticket, reason, revision and busy-state checks |
| Intelligence and evaluation | `intelligence.refresh`, `market.refresh` and `market.evaluate` are distinct. Preserve eligibility and confirmation requirements. |
| Commercial settings | `credits`, `priority` and `fallback` with existing authorization |
| Discovery and activity | `commands`, `instances.list`, `activity.history` and `activity.subscribe` |

No additional WebUI policy selectors are required for TG36, TG38 or TG39. Present existing daemon results, including restrictions, unchanged orders and unresolved financial outcomes.
