# Trademinator Client milestone plan

**M6.3B and M6.3C are complete. Pause before M6.3D and move to the separate Telegram Proxy project.** [Implementation, validation and scope](M6.3BC.md). Client integration resumes after the external delivery/context and Session package contracts are available.

## Starting point

M6 established the [WebUI and command boundary](M6-foundation.md). M6.1 added [operational views](M61B-OPERATIONS.md) and [order lifecycle rules](TWO-ORDER-RULE.md). [M6.2](M6.2.md) covers conversion reconciliation. M6.3 builds on those Client milestones without renumbering Server work or reopening trading policy.

The [permanent requirements](INTERFACES.md) govern all releases. Telegram is the least powerful interface. The WebUI must cover every Telegram operation and report before or with its release. The planned Text UI must cover WebUI capabilities within text presentation limits and add authorized controls. The daemon remains authoritative. Use [TG1–TG40](TELEGRAM.md) for behaviour and the [WebUI backlog](WEBUI-PARITY.md) for missing features.

## External dependency

**Telegram Proxy** is a separate project. Its implementation, deployment and operation are outside every Client milestone. M6.3 consumes its published interface and tests Client behaviour with fixtures.

## M6.3 — Shared capabilities, WebUI parity and Telegram

Work in independently testable steps. W1–W10 refer to the numbered backlog entries. A later dependency blocks only the affected feature.

| Step | Work and dependencies | Evidence required to close |
|---|---|---|
| M6.3A · Complete | W1. Inventory existing commands, reports, exports and controls. Map the planned Telegram and Text UI equivalents. | [125-entry catalogue, executable parity checks and reviewed gaps](M6.3A.md). M6 and browser regressions passed; no permissions or execution behaviour changed. |
| M6.3B · Complete | W2, W4. After A, add WebUI pairing approval, revocation, identities, role templates, account restrictions, redacted history and warnings. | [M6.3B/C tests](M6.3BC.md) verify distinct grants on one account, redaction, stale/revoked denial and existing proof enforcement. |
| M6.3C · Complete | W5, W6. After A and B, expose scoped multi-instance views, filters, context controls and shared report data and exports in WebUI. | [Shared scoped reports and two-instance browser tests](M6.3BC.md) verify exact rows/totals, redaction, formats, source consent, partial/late results and explicit account/mode/simulation scope. |
| M6.3D | W5, W8. After B and C, connect the Client to the [external interface](#external-dependency) and the Session package. Deliver read-only commands, help, lists, context, outbound polling, report validators and request status. | Fixture requests verify Client scope checks, context recovery, response attribution, authorization and timeout display. No remote writes enabled. |
| M6.3E | W7, W8. After B, implement notification controls and connection status in WebUI. Connect delivery after D. | Verify mandatory and prohibited settings, severity deadlines, access filtering, recovery messages and independent delivery during a long poll. |
| M6.3F | W3, W4. After B, implement credential enrollment and confirmation in WebUI. After D, expose only supported protected actions such as eligible review confirmations. | Verify expiry, revocation, replay rejection, frozen scope, cross-instance disambiguation and existing reauthentication rules. No secrets in history, logs or cache. |
| M6.3G | W9. After D and F, verify daemon support for operator pauses and implement WebUI controls before Telegram pause and resume. | Demonstrate durable idempotent pause, offline delivery, independent batch results and safe recovery. No resumption clears an unrelated restriction. |
| M6.3H | W10. After A, assess shared manual order entry and cancellation. Require existing or separately approved daemon support, WebUI controls and F before any Telegram exposure. | Distinguish evaluation from order entry. Test permitted and denied paths in fixtures, including uncertain fills. Document unsupported operations and keep them disabled. |
| M6.3I | Verify each delivered capability against the hierarchy and record deferred gaps explicitly. | Run interface, WebUI, authentication, reconciliation and execution regressions with isolated fixtures. Report supported scopes and formats. Do not mark deferred features complete. |

### Completed first implementation patch · M6.3A

1. Use [Registry](../m6/Registry.php) and [Foundation](../m6/Foundation.php) to enumerate commands, arguments, proof levels and handlers. Cross-check [daemon dispatch](../m1/Daemon.php) and local-only operations. Preserve the distinction between today's CLI and the future Text UI.
2. Inspect [WebUI controls](../m6/web/app.js), [order exports](../m6/web/inspector.js), [charts](../m6/web/charts.js) and [performance](../m6/web/performance.js). Include browser-only features that cannot be inferred from an RPC name.
3. Produce a machine-readable mapping with capability, scope, daemon service, required proof, visible fields, output formats, interface coverage and evidence. Separate implemented, planned and unavailable entries. Record missing services without granting access.
4. Add automated checks for unmapped commands and for Telegram actions, batch scopes, data or formats exceeding WebUI coverage. Include a failing-case fixture for a Telegram-only capability. Require a planned Text UI mapping for each WebUI feature, without claiming the Text UI exists.
5. Run the new checks, `composer test:m6` and relevant [WebUI tests](../tests/webui/acceptance.mjs) in isolation. Record results and update W1. Do not connect a bot, change the running Client or place live orders for this patch.

## Later dependencies and open points

- **Before D:** obtain the Session package contract from the owner and check compatibility with the external project's published delivery and context protocol. Use fixtures meanwhile. TG17's suggested intermediate high-severity polling interval remains unapproved.
- **Before F:** clarify whether multiple authenticators per Telegram user are required. Keep per-user credentials separate from WebUI administrator authentication.
- **Before G and H:** check for shared operator controls. TG21's BUY-only cancellation preference and TG37's SELL-only preference cannot authorize new daemon behaviour. Record any missing policy for separate Client review. Do not add Telegram-specific financial options.
- **Throughout:** TG36 follows daemon intelligence and commercial eligibility. TG38 and TG39 follow daemon order replacement, cancellation and partial-fill reconciliation. Test the outcomes without implementing parallel rules.

## Following interface milestone · Text UI

Use the M6.3A mapping as the acceptance checklist. Implement equivalent reporting, exports and controls for all WebUI features, with accessible text equivalents for charts. Add daemon-authorized diagnostics, maintenance and administration. Verify the complete capability hierarchy before declaring parity. Track Windows validation independently.
