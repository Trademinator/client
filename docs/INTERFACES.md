# Client interface hierarchy and daemon authority

**Permanent requirement for every Client release.** This contract applies to all present and future interfaces. It takes precedence over interface proposals and examples. The [Telegram decisions](TELEGRAM.md) apply it to TG1–TG40. The [WebUI backlog](WEBUI-PARITY.md) tracks missing capabilities.

## Capability hierarchy

**Telegram ⊂ WebUI ⊂ Text UI**

Compare what the same authorized operator can accomplish and learn, including scope, batch operations, reports, fields, exports and recovery. An interface may impose additional restrictions. Having a button, endpoint or menu item with a similar name is insufficient.

| Interface | Required coverage |
|---|---|
| Telegram | The least powerful interface. Expose a restricted selection of operations and reports already available through the WebUI. |
| WebUI | Support every Telegram capability and additional management functions. Ship a missing WebUI equivalent before or together with the Telegram feature. Keep Telegram disabled for that feature until parity is verified. |
| Text UI | The planned most powerful interface. Provide every WebUI operation and report within text presentation limits, plus additional authorized administration, diagnostics and maintenance actions. |

The existing CLI and local control socket do not establish completion of the future Text UI. Record the Text UI equivalent for each WebUI addition now. For example, a text chart equivalent can expose candles, timestamps, values, markers and filters as a table or export. Preserve the underlying information and actions. Pixel layout, keyboard buttons and Telegram message editing are presentation details.

A Telegram user who can act across multiple markets or see results from several instances must have an equivalent WebUI workflow with the same effective reach. A single-market button alone does not cover a batch action. Telegram user management and preferences must be available through the WebUI and eventually the Text UI.

## Authority and boundaries

1. **The daemon owns Client policy and execution.** It enforces Server entitlements and restrictions, account ownership, qualification, authorization, fresh market rules, reconciliation, checkpoints, scheduling, order lifecycle and accounting. The Server retains its existing commercial and intelligence authority.
2. **One implementation per operation.** Interfaces resolve input, request authorization and confirmation, call the same daemon services and present results. They must never call exchange adapters directly, write ledger or market state, reconstruct an order from a signal, or implement independent financial calculations. The [Two-Order Rule](TWO-ORDER-RULE.md) applies across interfaces.
3. **No escalation.** Effective access is the intersection of daemon authority, interface availability, user permissions, resource scope and required proof. Pairing, TOTP, cached context or a local session cannot grant trading authority. Preserve existing freshness, confirmation, audit and disclosure restrictions. Apply them to every result, event, export and cached response.
4. **Missing functionality goes through the Client first.** If an operation is absent, document the gap. If it needs new financial behaviour, resolve that separately under daemon policy before exposing it. An interface decision never silently amends that policy. A discrepancy between approved policy and runtime behaviour requires a daemon review.
5. **Communication is separate from execution.** A timeout, lost connection or expired UI session does not prove cancellation or failure. Preserve the daemon's authoritative state, journal and recovery paths. Do not resubmit an uncertain financial operation from a UI.

## Release checks

Extend the [command registry](../m6/Registry.php) or its shared successor with explicit capability mappings. Include actual controls, reports and exports implemented in the browser. A registry listing alone cannot establish usability.

For each change, require tests or review evidence covering all applicable checks.

- Verify Telegram coverage in WebUI for each action, scope, batch, report and format. Verify WebUI coverage in the Text UI when available. Keep planned mappings in the meantime.
- Exercise equivalent requests against isolated fixtures. Compare daemon effects, eligibility, disclosures and outcomes, including denied, stale and partial results. Confirm extra interface restrictions cannot widen access.
- Verify rejected requests have no financial effects. Check that retries, reconnects, failed cancellations and partial fills preserve existing execution and reconciliation safeguards.
- Keep restricted administration unavailable through Telegram. Verify added Text UI operations remain daemon-authorized. Update capability documentation and tests alongside changes.
