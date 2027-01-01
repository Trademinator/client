# Trademinator Client two-order rule

M6.1A design record · Approved through 6.1A15.27 · 17 December 2026

These decisions describe intended behaviour for paper and live execution. Live testing remains deferred. The examples illustrate calculations only.

## 6.1A1 — Roles and eligibility

Each exchange account and market can have at most one Main and one Backup. Both must share a side. A new Backup requires an acknowledged Main. After rounding, a BUY Backup must be strictly cheaper than the Main and a SELL Backup strictly more expensive.

The Main has priority. Insufficient resources, invalid pricing or failed profitability checks for the Backup cannot block a valid Main. If the Main fills, leave the existing Backup in its original role until the next scheduled evaluation. Do not promote or replenish it on that fill. Reconcile actual fills before deciding what comes next.

## 6.1A2 — Main pricing and submission

Before submitting a new limit, compare its rounded price with both the latest execution and the quantity-weighted gross price of consecutive fills on this market and account. BUY must be strictly lower than both and SELL strictly higher. A partial fill counts even if the remainder is later cancelled. Only an opposite fill resets the sequence. A Backup must also improve strictly on Main.

Preserve existing Main pricing, precision, fees, profitability and Comptability checks. The Backup never changes the Main price. Both orders are limit orders. BUY uses GTD with GTC fallback. SELL uses GTC.

1. Reconcile orders and fills, run Comptability and evaluate intelligence.
2. Calculate Main price and quantity. Reserve its funds or inventory first.
3. Calculate the optional Backup using only remaining eligible resources. Validate each order independently.
4. Submit the Main first. Submit the Backup only after Main acknowledgement.

A failed or rejected Main blocks Backup submission. Reconcile an uncertain Main response before retrying. If the Backup fails, leave the accepted Main intact.

## 6.1A3 — Backup pricing

### 6.1A3.1 — Linear projection

Use 6.1A15.1 to select the estimator. The speed formula below applies to the historical fallbacks. Do not add its distance to a regression projection.

Let Pm be the Main price, V the historical directional price speed in quote currency per unit of base asset per second, and T the seconds remaining until the next scheduled evaluation. Use the remaining interval even when it is shorter than the candle period.

- BUY projects Pb = Pm − |V| × T.
- SELL projects Pb = Pm + |V| × T.

For a BUY at 1.50 with a downward speed magnitude of 0.00002 and 1,800 seconds remaining, the projected distance is 0.036 and Pb is 1.464. This estimates a possible price excursion. It does not predict a fill.

### 6.1A3.2 — Directional history (C)

Estimate BUY speed from historical downward movement and SELL speed from historical upward movement. Keep the two estimates separate. A current rise does not rule out a BUY Backup, and a current decline does not rule out a SELL Backup.

### 6.1A3.3 — Order book adjustment

Look for significant liquidity concentrations near the projection on the same side of the book. Place a BUY one tick above a nearby bid concentration or a SELL one tick below a nearby ask concentration. If no significant concentration exists, retain the projected price subject to the remaining constraints.

| Bid price | Quantity |
| --- | ---: |
| 1.470 | 500 |
| 1.465 | 800 |
| 1.460 | 150,000 |
| 1.455 | 600 |

With a projected BUY of 1.464 and a tick of 0.001, the concentration at 1.460 suggests 1.461. For a SELL concentration at 1.540 with the same tick, the corresponding candidate is 1.539.

### 6.1A3.4 — Final validation

Use fresh market data. After book adjustment and exchange rounding, require a positive price within exchange limits, strictly better than the Main, within the volatility boundary and eligible under profitability and Comptability rules. Skip an invalid Backup and preserve the Main. A rounded tie with the Main fails validation.

### 6.1A3.5 — Extreme projections (C)

Cap the projected distance using historical volatility for the market over a horizon corresponding to T. This limits extrapolation on long intervals such as 4h or 1d. Book adjustment and rounding must respect the same cap.

### 6.1A3.6 — Shorter candles and directional confidence

1. **Selection (C).** At pricing time, let T be the seconds until the next scheduled evaluation. Target T/4 for the intermediate timeframe and T/16 for the short timeframe. Choose the closest supported shorter timeframes, avoiding duplicates. Use only completed candles. With 80 minutes remaining, the targets are 20 and 5 minutes. An exchange offering 15 and 5 minutes as the closest matches would supply those periods.
2. **Pricing (C).** Use directional confidence to adjust only the projected Backup distance. Movement toward the Backup side can widen the distance, and movement away can narrow it. Preserve the volatility cap and final validation rules.
3. **Data (B).** The Client retrieves public OHLCV through CCXT, caches it locally and refreshes incrementally within exchange rate limits. Use one usable timeframe if only one is available. If neither provides fresh, sufficient history, retain the unadjusted projection and apply the usual book and validation rules.
4. **Independence.** This adjustment cannot change the Main, reverse intelligence, override abstention, bypass profitability or Comptability, or raise the volatility cap. It requires no additional commercial market subscription.

## 6.1A4 — Order quantities and capital allocation

### 6.1A4.1 — Main quantity (approved)

Keep the existing Main sizing algorithm unchanged. Given identical inputs, the initial Main quantity must be identical with Backup enabled or disabled. Apply the dedusting adjustments in 6.1A4.4 before final reservation and submission. Never reduce the Main to fund a Backup.

### 6.1A4.2 — Backup BUY (approved, option D)

In an isolated copy of the accounting state, simulate full execution of the Main BUY at its limit price including estimated fees. Account for the Main commitment exactly once. Run the existing BUY sizing algorithm again at the Backup price using the resulting inventory and remaining eligible funds. The simulation must leave the actual ledger untouched.

### 6.1A4.3 — Backup SELL (approved)

Size the Main SELL with the existing Profit package. Check for residual dust under 6.1A4.4.2 before sizing a Backup. If a Backup remains applicable, simulate full execution in isolation, including estimated fees. Exclude lots consumed by the Main. At the higher Backup price, recalculate profitability and apply the existing SELL sizing algorithm under strict LIFO. Reserve eligible Backup lots separately, without overlap with the Main. The higher price may make more inventory eligible.

### 6.1A4.4 — Asymmetric dedusting (approved)

Evaluate the projected remainder after sizing the Main, before submitting either order. The examples assume fees have already been accounted for.

#### 6.1A4.4.1 — BUY through the Backup

Prefer to use the residual quote balance at the lower Backup price. If the remainder falls below the exchange minimum, cover the shortfall from eligible free funds in the same exchange account. Respect allocation limits and existing reservations. Keep the Main BUY unchanged when this succeeds.

Example — A $55 allocation leaves $5 after a $50 Main BUY. With a $10 minimum, use $5 of additional free funds to place a $10 Backup BUY.

#### 6.1A4.4.2 — SELL through the Main

If the calculated Main SELL would leave dust, increase the Main to absorb the eligible remainder and suppress the Backup. Do not borrow inventory from another allocation. All added units must satisfy strict LIFO, Comptability and profitability at the Main price.

Example — With 105 eligible XRP and a 10 XRP minimum, a 100 XRP Main SELL leaves 5 XRP. Submit one Main SELL for 105 XRP and no Backup.

#### 6.1A4.4.3 — Priorities and validation

Prefer Backup dedusting for BUY and Main dedusting for SELL. After successful Main SELL dedusting, always omit the Backup. After Main BUY dedusting, omit the Backup when no eligible resources remain. Validate adjusted quantities against fees, precision, exchange limits, risk limits, available balances, reservations and profitability. Never reduce the Main to fund the Backup.

#### 6.1A4.4.4 — BUY fallback (option A)

If eligible free funds cannot cover the shortfall, increase the Main BUY to absorb the residual allocation and suppress the Backup. Apply the same validation checks. In the $55 example, submit a single $55 Main BUY when the $5 shortfall cannot be covered.

## 6.1A5 — Comptability, balances and allocations

The exchange balance clarification supersedes the earlier requirement for separate SQLite allocation, borrowing and exchange balance reservation records. Here, “reserve” means exclude resources from reuse in planning and respect actual open orders during execution.

### 6.1A5.1 — Independent commitments

Give the Main priority. Include applicable fees in BUY sizing. Keep SELL lot quantities disjoint under strict LIFO. For live trading, exchange-reported free funds determine availability. Never deduct an exchange hold twice. Account for planned commitments that the exchange has yet to reflect.

### 6.1A5.2 — Persistence and reconciliation (revised)

Keep order identities, roles, fills and Comptability evidence needed for recovery. Reconcile exchange balances, open orders and fills after restart or uncertain execution before reusing resources. Do not maintain a parallel SQLite ledger of available funds, allocations or borrowing. For paper trading, derive availability from simulated balances and orders.

### 6.1A5.3 — Shared Profit package (approved)

Use `trademinator/profit` for applicable accounting and profitability calculations for both roles. When sizing the Backup, simulate full Main execution in isolation. The hypothetical fill must leave the authoritative ledger unchanged.

### 6.1A5.4 — Allocation caps (option C, revised)

Apply the calculated percentage as a cap across Main and Backup combined. Only eligible dedusting may exceed that cap, within available funds and all other safety limits. Recalculate allocations after confirmed fulfillment using the existing algorithm. No donor allocation, debt, repayment or transfer record is required. After cancellation, reconcile the exchange state before reusing released funds.

### 6.1A5.5 — Preserve the allocation calculation (approved, option D)

Keep the existing BUY sizing formula. For each candidate, let F be free quote currency, N the number of same-quote markets and R the risk factor. The risk budget in quote currency is **(F / N) × R**. The effective fraction is R / N. Total wallet value and the value of acquired inventory are not inputs to this budget.

#### Current Client behaviour with open orders

Source review of [Trademinator/client at 912b834](https://github.com/Trademinator/client/tree/912b834a7c1bebfdbc5e806bb517a6e04a9627c0). This describes the existing code before the M6.1A lifecycle changes.

- **Live market selection.** [StrategyLedger](../m5/StrategyLedger.php) counts ACTIVE and STOPPING markets on the same exchange account sharing the quote currency. A market can count even without an open order. [Strategy](../m5/Strategy.php) passes the same count and Server risk factor to both BUY candidates.
- **Live evaluation.** [Execution](../m5/Execution.php) attempts to cancel all open orders for the evaluated symbol, including manual orders, before obtaining a new signal. It verifies terminal states, reconciles accounting and checks for a stable wallet with no remaining orders on that symbol. Unresolved orders block replanning. Orders on other symbols stay open. Their exchange holds already reduce free funds in the affected currency.
- **Live submission.** Main goes first. After acceptance, the Client deducts the Main reservation from its in-memory funds. Before submitting Backup it takes the lower of the local remainder and fresh exchange free funds. It does not subtract the Main a second time from the fresh balance. [Planner](../m5/Planner.php) applies the formula again to the reduced funds. It divides the budget by the fee-aware reserve per unit and applies funding, liquidity, exchange limits, rounding and minimum checks. SELL sizing instead uses free base inventory and profitable capacity, accounting for base already committed to Main.
- **Paper evaluation.** [Engine](../m4/Engine.php) schedules cancellation for the evaluated symbol and waits until its orders close and data are fresh. It counts configured markets sharing the quote. Simulated free funds equal the currency balance less remaining quantity times reserve per unit for every pending, open or cancelling order using that currency, floored at zero. Main therefore reduces the funds used to size Backup. A partial fill changes the simulated balance and leaves only the outstanding quantity reserved.

#### Combined cap under 6.1A5.4

The current formula limits each BUY separately. It does not enforce a shared Main plus Backup ceiling. Preserve the formula as the sizing input and enforce the approved combined cap separately. Count a commitment once against the pair cap and avoid deducting it again from exchange free funds. Only the approved dedusting exception may exceed the cap.

Example with one market, 1,000 free USD and R = 0.30, ignoring fees, rounding and other limits. Main uses 300 USD. The current Backup calculation allows another 700 × 0.30 = 210 USD. Together they could commit 510 USD. With a 300 USD combined cap, Main has exhausted the ordinary allowance. If Main uses only 200 USD, ordinary Backup spending is limited to 100 USD even though the formula allows 240 USD.

The current cancellation sequence removes prior same-symbol orders before sizing. When 6.1A6.1 retains an order, use the following calculation.

### 6.1A5.6 — Allocation with retained BUY orders (approved)

For the account and market under evaluation, let **F** be free quote funds and **O** the outstanding quote funds already withheld from F for the Client’s retained Main and Backup BUY orders on that pair. Count each hold once. Exclude other markets’ holds, SELL orders and filled amounts. Use the same market count **N** and risk factor **R** as in 6.1A5.5.

| Calculation | Formula | Example with N = 1 and R = 30% |
| --- | --- | ---: |
| Reference balance | F + O | $800 + $200 = $1,000 |
| Combined market cap | (Reference balance / N) × R | $300 |
| Remaining ordinary BUY capacity | max(0, Combined market cap − O) | $300 − $200 = $100 |

In this example the $200 Main BUY remains on the book. The Backup can commit at most $100 under the ordinary cap. If existing commitments meet or exceed the cap, ordinary capacity is zero.

Add O back only to calculate the reference balance. Actual spending, including applicable fees, remains limited by fresh exchange free funds and the usual sizing checks. Only the dedusting exception in 6.1A4.4 may exceed the market cap. Paper trading uses the corresponding simulated balances and holds. Derive these values at evaluation time without cancelling retained orders or storing a separate SQLite allocation ledger.

## 6.1A6 — Order lifecycle and cancellation

### 6.1A6.1 — Scheduled evaluation (option C)

Keep independent schedules. At either scheduled evaluation, review both orders against current market conditions, direction, price, remaining quantity, profitability and available resources. Retain valid orders. Keep a Backup only while its original placement remains relevant. Cancel it if conditions invalidate it, even before its own scheduled evaluation. An evaluation alone does not require cancellation.

### 6.1A6.2 — Cancellation sequence

1. Request cancellation through CCXT and confirm the final exchange state.
2. Retrieve any fills, including fills during cancellation, and update Comptability.
3. Reconcile released resources and recalculate available funds and inventory.
4. Evaluate replacement only after reconciliation.

### 6.1A6.3 — Main cancellation (option C)

Keep the Backup only if it remains relevant and compatible with the replacement Main. Require the same side, a strictly better rounded Backup price, non-overlapping commitments and continued profitability. If no compatible Main can be established, cancel the Backup. Full Main fulfillment follows 6.1A1 instead. It does not itself trigger Backup cancellation, promotion or replenishment.

### 6.1A6.4 — Failed or uncertain cancellation

Treat the affected resources as committed. Block conflicting replacements, continue monitoring and reconciliation, and display a warning. Unrelated markets may continue operating.

## 6.1A7 — Partial fulfillments

### 6.1A7.1 — Immediate accounting (approved)

As soon as a fill is confirmed, apply it once to Comptability. Record the executed quantity, actual price, acquisition cost and fees as applicable. Update the order’s remaining quantity, recalculate eligible inventory and recognize realized profit on the portion sold. Do not wait for the entire order to fill. Apply the same rule to fills discovered during cancellation or reconciliation. For 6.1A5.6, only the outstanding quote hold counts toward O.

### 6.1A7.2 — Partially filled Main (approved)

When Main is partially filled and Backup remains untouched, keep both orders open while valid and relevant. Check the partially filled order every minute while it remains open. A partial fill alone triggers neither replacement nor replenishment. Reassess both orders at the next scheduled evaluation under 6.1A6.1.

### 6.1A7.3 — Partially filled Backup (approved)

After Main fills completely, keep the partially filled Backup in its original role. Check it every minute while it remains open and account for each confirmed fill immediately. Do not promote Backup or automatically create another Main. The monitoring checks do not change the independent evaluation schedules.

### 6.1A7.4 — Remainder below the exchange minimum (approved, option A)

If a partial fill leaves less than the minimum for a new order, preserve the existing order while the exchange keeps it open and it remains valid and relevant. The small remainder alone is no reason to cancel or replace it. If another condition requires cancellation, follow 6.1A6 and reconcile any final fills before applying the sizing and dedusting rules to a new order.

## 6.1A8 — Intelligence signal changes

### 6.1A8.1 — Opposite signal (approved)

On a change from BUY to SELL or SELL to BUY, cancel all outstanding Main and Backup orders for the pair. Confirm their final states, retrieve any final fills, update Comptability and refresh balances before evaluating the new direction. Submit only eligible orders. Never allow opposite directions to overlap. If cancellation is uncertain, follow 6.1A6.4.

### 6.1A8.2 — HOLD (approved, option B)

Retain existing orders while financially valid and relevant under 6.1A6. Cancel any order that fails those checks. Do not submit new orders, replacements or replenishments during HOLD.

### 6.1A8.3 — Abstention (approved, option A)

An explicit abstention triggers cancellation of both outstanding orders, including partial remainders. Reconcile under 6.1A6 and 6.1A7. Wait for actionable intelligence before submitting any new order.

### 6.1A8.4 — Server communication failure (approved)

Keep the market ACTIVE and display a communication warning. Continue monitoring orders and fills and updating Comptability. A missed response alone does not constitute abstention. Cancel each outstanding order when its supporting intelligence expires. Never submit a new order using expired intelligence. Resume normal evaluation automatically when communication recovers, respecting any unresolved cancellations.

## 6.1A9 — Independent scheduling

### 6.1A9.1 — Main schedule (approved)

Keep the existing UTC-aligned schedule using the Server-provided candle period and configurable checks per candle. The default is three checks per candle. When a manual evaluation falls within five seconds before or after a scheduled evaluation, give the manual evaluation precedence and skip the duplicate scheduled run. A manual refresh does not count as an evaluation.

### 6.1A9.2 — Dynamic Backup schedule (approved, option D)

Schedule Backup evaluations independently using market conditions and estimated time to fulfillment. Inputs may include the distance from the market price to the Backup limit, directional price speed, order book liquidity, estimated fulfillment time, intelligence expiration and historical volatility. A scheduled evaluation for either role reviews both orders under 6.1A6.1. Intelligence expiration remains enforceable even if the next evaluation is later.

### 6.1A9.3 — Evaluation and monitoring (approved)

| Trigger | Client action | May submit or cancel orders? |
| --- | --- | --- |
| Scheduled evaluation | Reassess trading decisions | Yes |
| Estimated fulfillment check | Verify execution status | No |
| Partial fulfillment check | Reconcile confirmed fills and update Comptability every minute while partially filled | No |
| Manual refresh | Retrieve current information | No |
| Manual evaluation | Reassess trading decisions | Yes |
| Intelligence expiration | Cancel affected orders under 6.1A8.4 | Cancellation only |

Monitoring may discover a fill. Apply 6.1A7 immediately without triggering a replacement, replenishment or new trading decision.

### 6.1A9.4 — Simultaneous evaluations (approved)

When both evaluations are due together for the same account and market, synchronize with the exchange once, retrieve intelligence once and run Comptability once. Evaluate Main first and then Backup using one consistent market snapshot. Keep the subsequent schedules independent. Sharing the evaluation snapshot does not waive confirmation or reconciliation after an order changes.

## 6.1A10 — Exchange limitations and fallback

### 6.1A10.1 — Single-order markets (approved)

If the exchange prohibits simultaneous Main and Backup orders on a market, disable Backup for that market and display a compatibility warning. Continue normal Main trading and Comptability. Leave other markets unaffected.

### 6.1A10.2 — Exchange rate limits (approved)

Use CCXT exclusively. When exchange API capacity is constrained, prioritize requests in this order.

1. Cancellation and financial safety operations
2. Order reconciliation and fulfillment verification
3. Main evaluation and submission
4. Backup evaluation and submission
5. Additional shorter-candle retrieval
6. Nonessential monitoring and reporting

### 6.1A10.3 — Missing shorter candles (approved)

Use one supported shorter timeframe when only one provides usable completed candles. If neither is usable, fall back to the historical directional speed projection without the shorter-candle adjustment. Preserve the volatility boundary and final validation checks in 6.1A3. Record which fallback was used and why.

### 6.1A10.4 — Repeated Backup rejections (approved, option C)

Temporarily suspend Backup on the affected market after repeated equivalent technical rejections. Keep Main operating. After the cooldown, automatically reassess eligibility and retry only if the current decision still permits a Backup.

Handle confirmed incompatibility under 6.1A10.1. Exclude financial eligibility failures, including insufficient funds or profitability, from the technical rejection count. An uncertain submission outcome requires reconciliation before retrying.

### 6.1A10.5 — Capability discovery (approved)

Use CCXT exchange metadata, market rules, existing qualification results and observed responses from normal exchange operations. Never submit a real-money order solely to discover capabilities.

## 6.1A11 — Restart and reconciliation

### 6.1A11.1 — Startup and recovery (approved)

1. Load the local financial ledger and persisted order identities.
2. Connect through CCXT. Retrieve current exchange balances, outstanding orders and fills since the last successful synchronization.
3. Match orders, apply confirmed fills once and update Comptability. Resolve missing orders under 6.1A11.4.
4. Identify Main and Backup, recalculate allocations and evaluate retained and unrecognized orders against current conditions and intelligence.
5. Resume scheduling for each reconciled market. Block new submissions until reconciliation succeeds.

### 6.1A11.2 — Fast restart (approved)

Persist the exchange order ID, client-generated order ID where supported, Main or Backup role, parent Main exchange order ID for a Backup, exchange UUID, account and market in SQLite. Use these records to match orders and reconcile changes incrementally on a normal restart. Verify against the exchange even on the fast path. The exchange remains authoritative for live financial state.

### 6.1A11.3 — Unrecognized exchange orders (approved, option E)

Evaluate each unrecognized order, including a manually placed order, against the current strategy and the same eligibility rules used for managed orders. Check direction, price, quantity, profitability, Comptability, available capacity and compatibility with the two-order limit. Count the existing commitment once.

If compatible, leave the order open until the next scheduled evaluation and reassess it then. Retain its external origin. If incompatible, cancel it through CCXT and reconcile under 6.1A6. Preserve order history and any fills. An unresolved exchange state requires reconciliation before deciding. The signal and expiry rules in 6.1A8 still apply.

### 6.1A11.4 — Missing open order and financial recovery (approved)

If an order recorded locally as outstanding is missing from the exchange’s open orders, stop trading on that market immediately. Continue monitoring and financial reconciliation. Query the individual exchange order, trades and fees. Absence from the open list alone cannot distinguish a fill, cancellation, expiration or rejection.

Reconcile the financial ledger against exchange evidence. Use the latest applicable H1-verified checkpoint when available and replay subsequent activity, including fills during the interruption. Otherwise reconcile from the existing Hard H0 or configured history boundary. Verify order outcomes, balances, fees, inventory and acquisition lots. Resume trading only after successful reconciliation. Keep the market suspended if evidence is incomplete or inconsistent.

**Checkpoint terminology.** The [M3 guide](M3-INSTALL.md) calls the full verification of Candidate H “H1”. The requested Hard H1 recovery point means an applicable checkpoint that passed H1 verification. Recovery does not promote a candidate, advance Hard H0 or prune history. Promotion still requires explicit approval.

### 6.1A11.5 — Rebuild schedules (approved)

Recalculate Main and Backup evaluation times and estimated fulfillment checks at restart. Resume one-minute monitoring for partially filled orders. Do not replay missed scheduled evaluations individually.

### 6.1A11.6 — Weekly reconciliation (approved, live accounts only)

#### 6.1A11.6.1 — Financial verification and checkpoint discovery

Run a full financial reconciliation weekly in the background. From the latest applicable verified checkpoint or existing history boundary, compare exchange trades, fees, deposits and withdrawals with the ledger. Reconstruct Comptability and check acquisition lots, remaining inventory and realized profits. Record the elapsed time, outcome and discrepancies.

Look for new eligible Candidate H checkpoints during the weekly review. Follow the existing M3 capture and full H1 verification rules. Never cancel orders or pause trading to make a checkpoint eligible. Complete the financial review even when no candidate qualifies. Promotion to Hard H0 still requires explicit approval.

#### 6.1A11.6.2 — Concurrent trading (approved, option C)

Use a consistent historical cutoff for the exchange history and local ledger. Continue trading and recording new activity during verification. Exclude events after the cutoff from both sides of that comparison. If a discrepancy is confirmed, suspend only affected markets and follow 6.1A11.4 until reconciliation succeeds. Unaffected markets continue operating.

#### 6.1A11.6.3 — Adaptive weekly schedule (approved, option D)

Start each account on Saturday at 23:00 local time and observe market activity across the week. Keep that default until at least one Saturday night has passed, a full Saturday-night run has completed and enough activity history exists to compare windows. Use the measured elapsed time as the initial estimate of how long the review needs.

Compare activity over contiguous weekly windows long enough for the estimated runtime plus the 20% margin in 6.1A11.6.5. Choose the least active suitable window for subsequent weekly runs, even if it falls on another day. Continue measuring activity and runtime so the schedule can adapt. A quiet instant alone cannot establish that the entire run will fit.

#### 6.1A11.6.4 — Market activity and Client workload (approved, option D)

Compare candidate windows using price volatility, relative trading volume, order submissions and cancellations, partial and complete fills, intelligence evaluations and exchange API utilization. Normalize market-level measures per market before combining them with account-level workload. This prevents a high-volume pair from dominating the comparison solely because of its scale.

#### 6.1A11.6.5 — Duration and safety margin (approved)

Use the first completed run’s measured duration as the initial estimate. As completed runs accumulate, use a rolling estimate of actual reconciliation durations. Apply the margin once to the estimate.

**Required continuous window = estimated reconciliation duration × 1.20**

For example, a 45-minute first run requires a continuous 54-minute window. Compare activity across the full 54 minutes.

#### 6.1A11.6.6 — Independent exchange accounts (approved, option B)

Choose a weekly window independently for each exchange account. Use that account’s market activity, Client workload and reconciliation duration history. Markets sharing an account participate in the same reconciliation. Accounts on the same exchange can have different schedules.

#### 6.1A11.6.7 — Initial local schedule (approved)

Default to Saturday at 23:00 in the Client’s configured local time zone. Follow time zone and daylight-saving changes automatically so the default stays at 23:00 local time. Once the conditions in 6.1A11.6.3 are met, each account may move to its own quieter window.

#### M6.1D implementation and diagnostics

The weekly task runs only for accounts in enabled live execution scopes. An overdue task waits for a successful ordinary M3 reconciliation. That reconciliation supplies the inclusive cutoff, verified balances and a frozen ledger copy. A separate reader collects historical events while ordinary synchronization continues. Some venues need earlier evidence to classify linked movements. The comparison still starts immediately after the applicable verified H1, or at the Hard H0 or configured boundary. The audit rebuilds inventory and profit receipts in memory. It never promotes a checkpoint or updates the trading wallet.

Inspect `accounts[ACCOUNT_ID].weekly_review` in `exchange-status`. The fields `due_ms`, `retry_ms`, `last_success_ms` and `cutoff_ms` are Unix milliseconds. The active cutoff moves to `last_run.cutoff_ms` after completion. The last run includes elapsed time and either discrepancy counts or an incomplete review reason. A failed attempt leaves the deadline overdue and retries after 1, 2, 4, 8 and then 15 minutes, subject to a fresh successful M3 reconciliation.

A confirmed discrepancy persists across restarts. The WebUI lists affected markets under Warnings. Order observation and recovery continue. A successful weekly comparison clears the suspension. Keep the weekly state files with their Client instance. Run `composer test:m61d` for offline coverage without live credentials.

## 6.1A12 — Paper trading simulation (approved)

### 6.1A12.1 — Shared execution logic

Use the same pricing, sizing, allocation, dedusting, Comptability, Profit package, intelligence, scheduling, cancellation and exchange constraints in both modes. Share restart and reconciliation logic where state is available, subject to the paper recovery rules below. The paper adapter simulates execution and never submits real orders.

### 6.1A12.2 — Simulated fulfillment

Extend M4 simulation using public market data, order book depth, estimated queue positions, partial fills, submission and cancellation latency, maker and taker fees, shared liquidity and exchange-specific limits.

### 6.1A12.3 — Price priority (option A)

When one observation crosses both limits, apply price priority and estimated queue positions. Fill Main first. Only after Main fills completely may Backup use remaining liquidity executable at its limit. Never consume the same volume twice.

### 6.1A12.4 — Volatile paper state

Maintain accurate accounting and financial integrity during simulation. Paper history is disposable. Disable weekly financial reconciliation and Hard H1 discovery for paper accounts. Live recovery requirements remain mandatory.

#### 6.1A12.4.1 — Storage (option B)

Use disposable SQLite storage with optional checkpoints. Attempt to resume a consistent simulation across restarts and upgrades.

#### 6.1A12.4.2 — Corruption or loss

If paper state is corrupt or unavailable, log a warning, preserve diagnostics where possible and automatically start a fresh simulation with a new UUID and configured initial balances. Resume paper trading and keep statistics separate by simulation UUID.

#### 6.1A12.4.3 — Isolation

Paper deletion, corruption or reset must leave live records and checkpoints, credentials, Client configuration, commercial credits, subscriptions and authentication untouched.

#### 6.1A12.4.4 — Lightweight checkpoints

Allow automatic paper checkpoints without user approval or Hard H1 verification. Older simulation history may be discarded. A failed checkpoint does not interrupt an internally consistent simulation.

### 6.1A12.5 — Deterministic replay

Given identical starting balances, configuration, intelligence, market events and simulated timing, reproduce decisions, order prices and quantities, fills, fees, inventory and realized profits. Replay requires the relevant inputs to remain available. Discarded history need not be recoverable.

## 6.1A13 — Logging and WebUI visibility

### 6.1A13.1 — Decision traceability

Record the exchange, account, market, mode, intelligence signal and algorithm for each evaluation. Include Main and Backup prices and quantities, directional speed and confidence, shorter candle periods, volatility boundaries, book adjustments, allocation cap and remaining capacity, dedusting, profitability, Comptability and the final decision with its reason. Keep diagnostics separate from the market overview.

### 6.1A13.2 — Order identity

Use the exchange UUID and exchange-issued order ID together. No evaluation UUID is required. A Backup references its Main by the Main order ID on the same exchange. Keep account and market context for reconciliation. An optional client order ID used for exchange recovery does not replace the exchange-issued ID. Use simulated order IDs in the isolated paper run.

### 6.1A13.3 — Storage

The financial ledger means the existing local SQLite accounting records. Orders and fill observations, BUY-to-SELL allocations, fees and funding movements support reconstruction and profit reporting. Keep order identities, relationships and live integrity failures available for audit. Exchange balances remain authoritative. No additional ledger or allocation database is required.

Use compressed JSON logs for detailed calculations, memory for current operational state and disposable SQLite for paper history. Suppress repeated unchanged monitoring results.

### 6.1A13.4 — Market detail view

- Show current price, Main and Backup limit prices, and distance to each in quote units and percent of current price. Label direction above or below market.
- Show estimated fulfillment times when available. Link directly to the exchange’s market page for live candlesticks. Omit the global order book and duplicate exchange charts. Use existing data without additional requests on view.
- Visualize Comptability by connecting each BUY lot to the SELL fills that consumed it. Show matched quantity, remaining inventory, realized profit amount and percentage for each match and in total. Preserve partial and many-to-many matches. Use matched acquisition cost as the percentage denominator and sum costs and profits before computing totals. Exclude unmatched units from realized results.
- Show the entire sale’s realized profit percentage inside each SELL bubble. Use the same return convention as the matched lots. Divide total realized profit after applicable fees by total matched acquisition cost for that SELL and multiply by 100. Do not average the individual lot percentages. For partial sales, include only confirmed fills to date. For example, before fees, SELL #103 earns $19 on lots costing $65 and $36. Its bubble shows “SELL #103 · 80 XRP at $1.50 · +$19.00 (+18.81%)”.
- Count down to the next scheduled evaluation. Reset from the daemon schedule whenever any evaluation is triggered, including manual evaluations and either order role. Use the earliest upcoming evaluation across the independent schedules. Monitoring and refresh alone do not reset the countdown.

### 6.1A13.5 — Feedback

Allow good or bad decision tags, optional comments and export. Feedback does not automatically change trading logic. How the Server collects or uses feedback is deferred to a separate Server discussion.

## 6.1A14 — Testing and acceptance criteria (approved)

These are release criteria. Approval of the plan does not establish that any test has passed.

### 6.1A14.1 — Automated coverage

Cover the decisions in 6.1A1 through 6.1A13. Include Main and Backup pricing and sizing, allocation caps, dedusting exceptions, partial fills, cancellations, signal changes, exchange limitations, communication failures, restart recovery, discrepancies, paper database corruption and recovery, independent schedules and WebUI traceability. Verify the SELL bubble with multiple matched lots of unequal cost.

### 6.1A14.2 — Financial regression

Require passing Profit package and accounting regression suites. Verify strict LIFO, no duplicate consumption of acquisition quantities, no unauthorized negative balances, no double-counted profits or fees and deterministic replay with identical inputs.

### 6.1A14.3 — Extended paper trading (option C)

Run seven days of paper trading to exercise daily candles and repeated scheduling cycles. Separately test weekly live-account reconciliation with simulated exchange fixtures. Keep weekly reconciliation disabled for paper accounts.

### 6.1A14.4 — Real-money testing

Defer real-money testing until M6.1B provides sufficient operational visibility and the owner explicitly authorizes it. Passing paper tests does not grant live authorization.

## 6.1A15 — Mathematical specifications and calibration

### 6.1A15.1 — Directional movement (approved, option E)

This hierarchy governs cold start and fallback. Once a usable winner exists, 6.1A15.7 governs Backup method selection.

Use the smallest available supported candle for local Rubix ML regression. Use only completed candles from the Client’s CCXT cache. Fit HIGH, LOW and CLOSE independently against elapsed seconds. HIGH informs Backup SELL, LOW informs Backup BUY and CLOSE informs directional confidence. The T/4 and T/16 selections in 6.1A3.6 remain inputs for directional analysis. They do not restrict the smallest regression timeframe.

For 6.1A15.1–6.1A15.4, T denotes the forecast horizon. Under 6.1A15.5 use half the remaining evaluation interval for the Backup projection and matching validation windows. This refines the original full-interval projection in 6.1A3.1. Refresh fits when their inputs change. If smaller candles are unavailable or the regression lacks reliable evidence, follow this order.

1. **Equivalent historical windows (D).** Where resolution permits, use completed windows of duration T. Measure BUY speed as (start price − window low) / T and SELL speed as (window high − start price) / T.
2. **Open-to-extreme movement (B).** Otherwise use (open − low) / candle seconds for BUY and (high − open) / candle seconds for SELL.
3. **Main only.** Skip Backup if no valid estimate remains. Record the fallback reason.

Compare the methods through historical replay. The projected price is an estimate, with no guarantee of fulfillment.

### 6.1A15.2 — Residual adjustment and ATR boundaries (approved, option D)

Define each residual as observed candle value minus its fitted value. For BUY, add a lower percentile of LOW residuals to the projected LOW. For SELL, add an upper percentile of HIGH residuals to the projected HIGH. Select the percentiles independently under 6.1A15.14.

The Client calculates short-term ATR on the smallest available completed candles using `trademinator/indicators`. The Server supplies ATR and ATRP in the intelligence response, with the candle timeframe, lookback period, smoothing method and closed-candle timestamp. This is a planned Server contract change.

Use local ATR for short-term volatility and Server ATR for broader context. Relate the boundary to T under 6.1A3.5. Avoid adding ATR as a second displacement or treating different candle durations as interchangeable. Preserve the boundary through confidence adjustment, book refinement and rounding. Apply all existing eligibility and profitability checks.

### 6.1A15.3 — Adaptive regression lookback (approved, option D)

Generate candidate training lengths in candles using N = ceil(K × T / Tc), where Tc is the regression candle duration in seconds and K is a candidate multiplier. Compare candidates by walk-forward validation on unseen historical windows matching T. Each fit may use only data available at its historical forecast time. Compare projected LOW against the subsequent window low and HIGH against the subsequent window high. Lookbacks can differ by market and regression. Cache the selection for reuse under equivalent conditions.

For example, T = 80 minutes and Tc = 1 minute with illustrative multipliers 0.5, 1, 2, 3 and 5 yield 40, 80, 160, 240 and 400 training candles. These values are illustrative only.

### 6.1A15.4 — Historical lookback selection (approved, E with D fallback)

Compare lookbacks independently by market and side on the same historical opportunities, with identical starting resources and information available at each decision time.

1. **E — Execution simulation.** Replay candidate prices against historical market events. Account for executable liquidity, queue position, partial fills, price improvement, missed opportunities and fees. A candle touching a limit alone cannot establish fulfillment.
2. **D — Asymmetric prediction error.** When execution evidence is insufficient, distinguish a BUY below the observed low or a SELL above the observed high from a reachable but less favourable prediction. Equal absolute errors can have different execution consequences.

This selects historical evidence for the regression. The live confidence test below evaluates one hypothetical action at a time. Neither the unapproved net-benefit ranking nor RSI filtering is required.

### 6.1A15.5 — Sequential Backup pricing with a hypothetical partial candle (approved, B)

Use the Main action, price M and original intelligence confidence as the baseline. Project the initial Backup price at the midpoint between evaluation time and the next scheduled evaluation. For 300 seconds remaining, project 150 seconds ahead. Apply pricing constraints and exchange precision before requesting inference.

**One candidate per request.** The Client sends one price and waits for its response. The Server evaluates only that candidate. Never batch, prefetch or run speculative evaluations in parallel. Request inference for the next candidate only after the previous answer fails the acceptance test. This avoids unnecessary Server calculations. There is no timeout for a Backup order. Elapsed time alone never disqualifies a candidate or cancels a Backup. Continue sequentially regardless of latency, subject to the independent intelligence validity and order lifecycle rules.

For each candidate, use the same market, subscription, model version, historical context and projected instant. Construct a hypothetical partial candle with the candidate as CLOSE, preserve the candle OPEN and observed extremes, extend HIGH or LOW as necessary and estimate volume through the projected instant. Recalculate affected features in isolation. Do not alter production intelligence, market history or training data. Require model support for comparable partial-candle inference.

1. Accept the first candidate whose action matches Main and whose confidence is strictly greater than Main’s. Equal confidence does not qualify. Action confidence does not measure the probability of reaching the price.
2. Otherwise try the next eligible liquidity candidate under 6.1A15.19. Once those candidates are exhausted, shrink the gap to Main by 25% on either side. Compute **next = M + 0.75 × (candidate − M)** and round toward Main to an exchange-valid price.
3. Stop without another request if the gap falls below one tick or rounding prevents progress. A one-tick gap is eligible. Stop if intelligence expires or valid comparable inference is unavailable.
4. Recheck the accepted price, order state, authorization, funds, profitability and other submission constraints before posting. Never submit an untested adjusted price. If no candidate qualifies, leave the valid Main alone.

Example — Main SELL at $10.00 with 72% confidence and a $0.01 tick. For successive SELL scores of 65%, 69%, 71% and 76%, the Client requests $10.40, $10.30, $10.22 and $10.16 in order. It accepts $10.16 and sends no further request.

### 6.1A15.6 — Projected partial-candle volume (approved)

The Client sums completed 1-minute candles from the start of the current intelligence candle. This observed volume V₀ is the floor. Let T₀ be the elapsed seconds covered by those observations and Tₚ the target elapsed seconds at the projected instant. For T₀ > 0, estimate only the uncovered interval, including fractional minutes.

**Projected volume = V₀ + V₀ × max(0, Tₚ − T₀) / T₀**

For example, 1,000 XRP observed in ten minutes gives 1,000 XRP at minute ten, 1,100 at minute eleven and 1,250 at minute 12.5. If minute eleven has already closed, include its actual volume in the floor before extrapolating. Cache observations locally and reuse the same projected volume across all sequential candidate requests for that decision. Keep simulated volume separate from exchange data.

#### 6.1A15.6.1 — Source fallback (approved, A then B)

Prefer completed 1-minute candles. If unavailable, use the smallest supported shorter candles with usable coverage and apply the same formula. If no completed interval is available or T₀ is zero, request the Server’s accumulated volume for the current candle and use its corresponding elapsed time. Never divide by zero or count overlapping observations twice.

### 6.1A15.7 — Background method competition (approved, option E)

For Backup pricing only, compare regression lookbacks, equivalent historical windows and open-to-extreme estimates locally using 6.1A15.4. Cache winners by market and direction. A historical fallback method may win even when regression is available. Use cached market data without additional Server intelligence requests for historical comparisons. The sequential live candidate checks in 6.1A15.5 still apply.

Process one market at a time. Yield to trading and reconciliation. Keep the previous usable winner active during recalculation. Normal evaluations use the selected method without rerunning the competition. Main pricing and sizing remain unchanged.

### 6.1A15.8 — Competition schedule (approved, option E)

Schedule a weekly competition per market during a dynamically identified low-activity window. Never run it concurrently with financial reconciliation. Compare each forecast with the observed LOW for BUY or HIGH for SELL over the same completed horizon. Queue an early competition if error deteriorates sufficiently relative to historical performance and volatility. Apply a cooldown to prevent repeated runs during turbulence.

### 6.1A15.9 — Cold start (approved, option C)

When no usable winner is cached, start the first competition in the background. Continue Main trading. For Backup, try regression with a provisional lookback of three times the projection horizon when data permit. Otherwise try equivalent historical windows, then open-to-extreme movement, then Main only. Apply the first winner at the next evaluation after competition completes.

### 6.1A15.10 — Volatility-normalized deterioration (approved, option D)

For each market and side, compare the cached estimator’s prediction with the actual LOW for BUY or HIGH for SELL over the completed forecast horizon. Calculate E = |predicted price − observed extreme| / ATR using a positive ATR on a comparable horizon. Use the same normalization in historical validation and live monitoring. Evaluate the estimator’s forecast before any Server confidence adjustments.

### 6.1A15.11 — Adaptive historical threshold (approved, option D)

During each competition, calculate the historical distribution of rolling averages of E. Adapt the window size to the market’s actual Backup forecast frequency. Cache the reference statistics for the winning method by market and side. Compare a complete recent window average with the selected historical percentile of comparable window averages. An exceedance signals deterioration and makes the market a candidate for early competition.

### 6.1A15.12 — Early competition cooldown (approved, option D)

Require both a complete window of new, resolved predictions since the previous competition and a cooldown proportional to measured competition CPU cost. Enforce the budget across all markets in the Client instance. A deterioration signal cannot bypass either condition. Keep the cached winner available while waiting.

### 6.1A15.13 — Background competition CPU budget (approved, option D)

Adapt background work to available system resources within the administrator’s selected ceiling. Measure actual CPU time separately from elapsed time. Express the average ceiling relative to one CPU core.

| Profile | Ceiling | Equivalent CPU seconds per hour |
| --- | ---: | ---: |
| Eco | 1% | 36 |
| Balanced (default) | 5% | 180 |
| Performance | 15% | 540 |
| Custom | Administrator-defined | Proportional to ceiling |

Expose the setting in the WebUI. Run one competition worker per instance at low OS priority where supported. Yield to trading and reconciliation, defer work when resources are insufficient and preserve cached winners. This budget applies only to background competitions.

### 6.1A15.14 — Adaptive residual percentiles (approved, option C)

Include the following candidates in the local background competition under 6.1A15.4 and 6.1A15.7.

| Direction | Residual series | Candidate percentiles |
| --- | --- | --- |
| BUY | LOW | 5th, 10th, 15th, 20th, 25th |
| SELL | HIGH | 95th, 90th, 85th, 80th, 75th |

Reuse each fitted regression and its residuals across percentile trials. Score each candidate on equivalent historical opportunities. Cache the winning percentile independently for each market and direction. BUY and SELL winners need not be complementary. Historical trials use no additional Server inference requests. Apply the sequential confidence check in 6.1A15.5 to live candidates.

### 6.1A15.15 — ATR volatility boundary (approved, D with C fallback)

Use historical observations from the existing background competition to calibrate realistic directional excursions in ATR multiples separately for each market and side. Use Server ATR for broader volatility context. No additional regression is required.

At cold start or when calibration is unavailable, set the maximum distance from Main to the smaller of the Server ATR and the time-adjusted Client ATR.

**Dmax = min(Server ATR, Client ATR × √(T / Tc))**

T is the midpoint projection horizon from 6.1A15.5 and Tc is the Client ATR candle duration in the same units. Treat square-root scaling as an approximation. Enforce the boundary after book adjustment and exchange rounding.

### 6.1A15.16 — Clustered liquidity detection (approved, option D)

Analyze bids for BUY and asks for SELL independently. Sum quantities in adjacent tick windows. At each width, let Q be the window quantities and m their median. Compute MAD = median(|Q − m|). Flag concentrations above m + K × MAD. This captures both single orders visible as a large price level and liquidity distributed across adjacent levels.

### 6.1A15.17 — Multiscale cluster width (approved, option D)

Use cumulative quantities to evaluate rolling windows at multiple tick widths, including one tick. Limit the maximum width using Client ATR. Compute significance separately at each scale, then consolidate overlapping concentrations. Example widths of 1, 3, 5, 10 and 20 ticks are illustrative.

### 6.1A15.18 — Dynamic search radius (approved, option D)

For Main price M, projected Backup price P and horizon-adjusted ATRₕ, search around P within **R = min(ATRₕ × K₁, |M − P| × K₂)**. This radius limits the search around the projection. The separate volatility boundary limits the final distance from Main.

### 6.1A15.19 — Confidence-driven selection (approved, option D)

Place BUY candidates one tick above the highest bid of each eligible cluster and SELL candidates one tick below the lowest ask. Apply 6.1A15.20 locally. Evaluate the remaining prices from lowest to highest for BUY and highest to lowest for SELL.

Send one hypothetical price to the Server and wait for its response. Accept the first candidate matching the Main action with strictly higher confidence. Stop requesting prices on acceptance. If none qualifies or none survives filtering, use the 25% gap-reduction procedure in 6.1A15.5. Skip previously evaluated rounded prices throughout the same evaluation, including during fallback. Preserve all validity and submission checks. There is no Backup timeout.

### 6.1A15.20 — Local filtering before inference (approved, option C)

Before requesting inference, consolidate overlapping clusters and remove duplicate exchange-rounded prices. Exclude prices that fail the required relationship to Main, volatility bounds, exchange rules, funding, allocation, profitability or Comptability checks. Apply these checks to fallback prices as well.

There is no arbitrary candidate-count limit. Keep eligible concentrations even when another has both a more favourable price and stronger liquidity. Only the Server can determine whether the candidate meets the confidence requirement. Never batch or parallelize candidate inference.

### 6.1A15.21 — Order retention (approved, option D)

Evaluate Main and Backup independently. Retain an order when the absolute difference between its limit and the newly calculated price is at most max(one tick, Client ATR × K), its direction and intelligence remain valid, and any supporting liquidity concentration remains relevant. Check remaining quantity, profitability and Comptability. Preserve the partial-fill exception in 6.1A7.4. Otherwise cancel and reassess under 6.1A6.

### 6.1A15.22 — Dynamic Backup evaluation (approved, option D)

Estimate seconds to reach the limit as the absolute price gap divided by the absolute directional speed in price units per second. Use this only for reliable, nonzero movement toward the limit. Adjust the provisional evaluation time for volatility. Fall back to the next Main evaluation when the estimate is unreliable.

Material price changes, loss of supporting liquidity, intelligence changes, volatility shifts or Main fulfillment or cancellation may bring evaluation forward. Monitoring alone cannot trigger trading. Preserve one-minute partial-fill checks, independent intelligence expiry and the prohibition on automatic replenishment after Main fulfillment. The reach estimate never sets a Backup timeout.

### 6.1A15.23 — Error-aware Backup recovery (approved, option D)

| Condition | Response |
| --- | --- |
| Insufficient funds | Recalculate financial eligibility |
| Minimum or precision violation | Refresh the relevant exchange rules and recalculate |
| Rate limit | Honor exchange retry instructions |
| Temporary technical failure | Apply exponential backoff |
| Unsupported simultaneous orders | Disable Backup on the affected market |
| Uncertain submission | Reconcile before any retry |
| Expired intelligence | Wait for fresh intelligence |
| Repeated equivalent unknown rejection | Apply exponential backoff and issue a warning |

Keep failure counters and cooldowns in memory. Exclude financial eligibility failures from technical counts. Reset the corresponding counter after successful submission. Restart reconciliation still applies to unresolved orders.

### 6.1A15.24 — Weekly reconciliation scoring (approved, option D)

For each live account, compare continuous windows under 6.1A11.6 using normalized activity measures. Lower scores indicate quieter windows.

| Metric | Initial weight |
| --- | ---: |
| Price volatility | 10% |
| Relative trading volume | 10% |
| Order submissions and cancellations | 20% |
| Partial and complete fills | 25% |
| Intelligence evaluations | 15% |
| Exchange API utilization | 20% |

Refine the weights using observed reconciliation duration, API contention, delayed trading operations, CPU utilization and interruptions. Use inexpensive statistics. Preserve background execution, the 20% duration margin and exclusion of simultaneous estimation competitions.

### 6.1A15.25 — Schedule stability (approved, option D)

After the first completed Saturday-night run and sufficient activity observations, select the quietest suitable window. Subsequently require meaningful, sustained improvement before switching. Significant contention in the current window may justify an earlier change. Rescheduling cannot defer the deadline in 6.1A15.26.

### 6.1A15.26 — Seven-day limit and catch-up (approved, option D)

While continuously operational, schedule the next run within seven days of the last successful reconciliation. Use the next occurrence of the optimized window, allowing an earlier run during transitions. If necessary, bring the run forward to meet the deadline. After downtime, start overdue reconciliation in the background on recovery. Never interrupt an active run for a schedule change. Failed attempts do not reset the last-success timer.

### 6.1A15.27 — Hybrid coefficient calibration (approved, option D)

Start with documented provisional defaults. Use existing background historical validation to replace eligible financial and mathematical coefficients when evidence supports the change. Use operational defaults with administrator controls where appropriate. Enforce safety boundaries independently of optimization. No additional learning model is required.

### M6.1E — Local calibration and evidence quality

The Client keys a Backup estimator by source exchange, symbol, completed candle interval, side and horizon in bars. Fractional horizons use the next whole bar for historical validation and monitoring. The actual price request keeps its midpoint timestamp. The worker can combine overlapping local history pages, never crossing a gap. Insufficient observations leave the existing estimator available. The Main sizing rules, exchange limits, fee checks, Server ATR boundary and sequential confidence gate remain independent of calibration.

Provisional settings for this release are listed below. They are engineering defaults pending longer trials.

| Setting | Initial policy |
| --- | --- |
| Evidence | 8 or more common opportunities, up to 96 recent non-overlapping windows |
| Selection | Rank on the older 75%, require over 2% lower mean loss on the remaining windows to replace the incumbent |
| Lookbacks | 0.5, 1, 2, 3 and 5 horizons, minimum six observations |
| Regression reliability | R² thresholds of 0.10, 0.25 and 0.50, with historical fallback on unreliable fits |
| Projection | ATR multiples 0.5, 1, 1.5 and 2, direction weights 0, 0.1 and 0.2 |
| Liquidity presets | MAD multiplier, median floor, width in ATR, K₁ and K₂ respectively. Default (3, 0.5, 1, 0.5, 0.5), alternatives (2, 0.25, 0.5, 0.35, 0.35) and (4, 0.75, 1, 0.75, 0.65) |
| Backup retention | 0.125, 0.25 and 0.375 times local ATR with one tick as the floor |
| Reach adjustment | Scale ATR in the review-time denominator by 0.5, 1 or 1.5 |
| Deterioration | Absolute error divided by horizon ATR, 4–32 observations depending on frequency and reference depth, 95th percentile, minimum one hour between competitions |

Execution replay reads recent same-venue book and public trade observations from the paper database in read-only mode. It uses a common reference quantity, visible depth, queue estimates, fees and a penalty for unfilled quantity. Only displayed crossing volume receives immediate price improvement. This simulation cannot establish actual exchange fills. Sparse or interrupted observations, insufficient depth or fewer than eight common execution windows select the asymmetric fallback. It doubles the training penalty for an unreachable price. Monitoring always uses unweighted error. Liquidity, retention and reach tuning require their own sufficient evidence.

The instance worker runs at reduced priority when supported. It yields between trials, honors the existing WebUI CPU ceiling and defers during trading and weekly financial review. A new winner takes effect on a subsequent evaluation. No calibration request contacts the Server. Run `composer test:m61e` for offline checks.

## Open calibration and verification work

Calibrate the rolling window length, historical trigger percentile and CPU accounting interval. Benchmark CPU usage on representative Client hardware.

Calibrate regression reliability, candidate multipliers, historical simulation scoring and asymmetric error weights, directional ATR multiples, fallback aggregation, MAD multiplier and zero-MAD handling, ATR width cap, search coefficients K₁ and K₂, freshness limits and directional confidence coefficients.

Calibrate the ATR retention coefficient.

Calibrate the reach-time and volatility adjustments for Backup scheduling.

Set the equivalent technical rejection threshold and Backup cooldown duration for 6.1A10.4.

Specify the weight update method, rolling duration estimator and thresholds for sustained improvement and significant contention.
