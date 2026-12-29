# Trademinator Client — M6 Foundation

The [local Web UI](docs/M6-foundation.md) follows activity from the running
Client, including filtered updates and redacted JSON details. Set the instance
password with `php bin/client.php web-setup --config=config.local.json` and find
its local URL with `php bin/client.php instances`. Web access does not authorize
orders. Existing paper and exchange settings remain in effect.

See the [Client milestone plan](docs/M-PLAN.md) for M6.3. The [shared capability catalogue and parity tests](docs/M6.3A.md) are implemented; [operator management and scoped reports (M6.3B/C)](docs/M6.3BC.md) are implemented. Work pauses before M6.3D for the separate Telegram Proxy project.

## Permanent interface requirements

**Telegram ⊂ WebUI ⊂ Text UI.** The daemon owns Client policy and execution.
Every Telegram operation and report must be available in the WebUI before or
with its Telegram release. The planned Text UI must cover all WebUI actions
and reports within text presentation limits, plus additional authorized actions.

Read the [interface contract](docs/INTERFACES.md), [Telegram decisions TG1–TG40](docs/TELEGRAM.md)
and [WebUI capability backlog](docs/WEBUI-PARITY.md) before adding interface features.

## Commercial access

Use the [commercial operating guide](docs/M6-F2.md) for instance identity, credit warnings, dispute recovery and isolated acceptance. The Server controls access to intelligence. The Client enforces local trading safeguards and executes authorized exchange operations.

P5 connects active M3/M5 accounting to the locked `trademinator/profit` package.
Exact acquisition ratios survive linked transfers and compacted checkpoints;
new calculations identify their algorithm and package commit. See
[Client profit integration](docs/PROFIT-P5.md) for upgrade behavior and validation.

P6 also delegates fee aliases and SELL reservations to that package and uses its
quote-leg acquisition quantity. BUY budgeting, exchange limits and authorization
remain Client policy. With P4/P5/P6 applied, run the package's
`composer test:integrations -- /path/to/client /path/to/server` to compare actual
Client ledger/Planner results with Server replay. Frozen M4 results are retained.

<!-- trademinator:exchange-support:start -->
## Exchange support

The [spot order adapter](m5/CcxtExchange.php) accepts **five exchanges**. A listing does not enable live orders. Each account and market still needs [qualification and authorization](docs/M5.2.md). For public candle data, see [Server exchange support](https://github.com/Trademinator/server#exchange-support).

_CCXT 4.5.99 fork · Adapter compatibility checked offline on 2026-12-26 · Paper and live status as of 2026-12-17_

| Exchange | CCXT ID | Developer paper trading | Live execution status |
| --- | --- | --- | --- |
| Binance | `binance` | Unconfirmed | ⚪ Untested |
| Bitso | `bitso` | 📝 In testing | ⚪ Untested |
| Crypto.com | `cryptocom` | 📝 In testing | ⚪ Untested |
| Kraken | `kraken` | Unconfirmed | ⚪ Untested |
| NDAX | `ndax` | 📝 In testing | ⚪ Untested |

**Testing status**

| Tag | Evidence |
| --- | --- |
| 🟢 Fully tested | Trademinator developers trade live on this exchange using Trademinator. |
| 🔵 Community tested | A community member reports live trading with Trademinator on this exchange. |
| 🟡 Technically tested | All Client execution checks passed for this exchange. No live trading report is on record. |
| ⚪ Untested | The evidence is incomplete. Paper runs, mock orders and read-only account checks alone are insufficient. |
<!-- trademinator:exchange-support:end -->

## Earlier milestones

M3 adds read-only CCXT exchange connectivity, account reconciliation, manual
activity accounting, deposit cost estimates, LIFO withdrawals and linked transfers.
It preserves M2 authenticated Server intelligence and scheduling. Live execution
remains disabled; M4 adds paper trading and replay.

M5.2 extends the **disabled-by-default live-order execution foundation** with
stock CCXT spot LIMIT adapters, market-level cancellation/recovery, exchange
order IDs, Main/Backup sequencing, and M3 Comptability gates. No exchange is
qualified for live writes and the daemon is not connected to this layer.
M5.2.13 shares M3 historical valuation and managed-transfer preparation with
the dormant M5 coordinator, with exclusive financial ownership and generation
checks through the final CCXT write boundary. The new
`tools/m5-prepare-read-only.php` verifies the shared path in a disposable ledger
and archive copy; it creates no exchange orders or execution permissions.
M5.2.14 connects the existing strategy through a versioned, read-only input
provider and compares its order plans with a separate paper decision adapter.
Risk, market selection, actual-fill campaigns, candles and book freshness are
verified before submission. The frozen `m4-paper-v1` simulator is unchanged.
See [M5.2 design, limitations and offline acceptance](docs/M5.2.md).
[M5.1](docs/M5.1.md) is retained as historical design evidence.

## Credentials-only setup

Copy `config.example.json` to `config.local.json`. Supply the Server API key and
exchange API key/secret through the environment variables named in that file.
The template includes Bitso credential labels; additional exchanges use their
CCXT exchange name and their own key/secret references. These labels identify the
credential provider; API key strings themselves cannot identify an exchange.
No account, subscription or model UUID, market list, period, fee, precision, risk
factor, paper balance or run ID needs to be entered.

```bash
php -d memory_limit=512M bin/client.php run --config=config.local.json
php bin/client.php status --config=config.local.json
php -d memory_limit=512M bin/client.php paper-report --config=config.local.json
php bin/client.php stop --config=config.local.json
```

The daemon registers/reuses the local exchange account, discovers your active
Server subscriptions and current production models, and creates/resumes one
paper account per exchange. Server settings supply candle periods, risk and paper
starting funds; CCXT market metadata supplies fees, limits and precision. Real
exchange orders remain disabled. `exchange.accounts: []` supports public-data
paper trading with only the Server key. `paper_trading.enabled: false` disables
paper trading while keeping M3 reconciliation.

Existing configurations and data directories remain supported. Preserve any
explicit `data_dir` and custom `server_url` when switching templates so the daemon
continues using your existing storage/server. See [M4 setup and operation](docs/M4-INSTALL.md)
for automatic discovery, saved-run behavior and optional research overrides.

Read [M3 installation, configuration and acceptance](docs/M3-INSTALL.md) before
upgrading. The implementation and validation limits are listed there.

Read [M2 installation and validation](docs/M2-INSTALL.md) before upgrading.
Read [console events and installation](docs/M2-CONSOLE.md) for the coloured
two-line event stream, `--verbose`, colour controls and JSON-lines TUI input.
Run `composer install` before starting this version. M3 requires **64-bit PHP
8.3+**, **PDO SQLite**, **BCMath**, **curl**, **OpenSSL**, **GMP** and **mbstring**.
Use the existing Server GET endpoint at commit `164a329` or a compatible later revision.
Its `market.signal` supplies freshness, expiry and model provenance. The optional
Server M2 patch adds regression tests only; no Server API change is required.
Use `config.example.json` and `php tests/m2.php`. The API key is read from
`TRADEMINATOR_API_KEY` or a private key file; never put it in JSON configuration.

Only explicitly activated markets poll intelligence. Market state is durable:
`ACTIVE → STOPPING → STOPPED`; a stopping market waits for authoritative terminal
order status. Network failures keep markets active with a warning and disable
cached opportunities. Subscription catalogs, timers, signals and warnings remain
in memory and are reconstructed on restart.

Checks per candle default to three and can be set per market. With period `P`
and count `N`, checks `1..N-1` occur at `iP/N`; the last targets `P-P/60`.
For one minute, the default targets are 20, 40 and 59 seconds after candle open.
Scheduling is UTC-aligned and obeys a shared request budget.

## Preserved M1 core

M1 supplies the per-user local daemon, SQLite accounting storage, native local
control, backups, reconstruction points and deterministic simulation. M3 adds private exchange reads; live orders remain disabled. The original M1 installation and accounting guidance
below remains applicable to the local core.

## Start and test

The storage/control core needs **64-bit PHP 8.3+**, **PDO SQLite** and **BCMath**.
The current `run` command also requires the Composer dependencies described
above. On Windows, local named-pipe control also needs PowerShell.

```bash
composer install
php bin/client.php doctor
php tests/m1.php
php tools/m1-simulate.php --data-dir=/tmp/trademinator-m1-fixture --orders=10000 --scenario=all
php bin/client.php run --config=config.m1.example.json --seconds=60
```

The simulation directory must be new. It uses synthetic accounts, exact decimal
amounts and a virtual clock. It never submits exchange orders. The ordinary
`run` command uses the current operating-system user's persistent data directory.
Use `--data-dir=PATH` for an isolated acceptance run. In another terminal, using
the same configuration/data directory:

```bash
php bin/client.php status --config=config.m1.example.json
php bin/client.php reload --config=config.m1.example.json
php bin/client.php stop --config=config.m1.example.json
```

Read [installation and replacement](docs/M1-INSTALL.md) and the complete
[acceptance procedure](docs/M1-TESTING.md). Actual results produced while building
this archive are in [M1 validation](docs/M1-VALIDATION.md).

## Local state and recovery

Executable files are separate from persistent state:

| Platform | Default state directory |
| --- | --- |
| Linux | `~/.local/share/trademinator/client/` |
| Windows | `%LOCALAPPDATA%\Trademinator\Client\` |
| macOS | `~/Library/Application Support/Trademinator/` |

Each user has an independent database, daemon lock and IPC endpoint. Local
control uses a Unix domain socket on Linux/macOS and a named pipe on Windows;
there is no local TCP port to allocate. Linux user services, a macOS LaunchAgent
and Windows installation tooling are included under `services/` and `tools/`.

SQLite uses WAL, foreign keys and transactional writes. Financial tables include
`exchange_accounts`, `markets`, `schema_migrations`, `orders`, `buys_vs_sells`,
`operations`, `checkpoints`, `checkpoint_archive`, and `signal_decisions`. Quantities and prices are
stored as decimal strings. Accepted cumulative partial/final order observations
are preserved for audit. `operations` contains deposits and withdrawals;
`buys_vs_sells` records quantities allocated between acquisitions and sales.

Backups run daily and after each 1,000 completed trades, with independent rolling
retention. Hard T points are permanent and are not part of rolling retention.
All qualifying market checkpoints are retained until an explicitly approved
Hard T1 archive. Repeated synchronization without financial activity does not
create another checkpoint.
Older checkpoints are losslessly compacted inside `client.sqlite`; each market's
latest checkpoint stays active for fresh readiness checks. See
[checkpoint archival](docs/CHECKPOINT-ARCHIVAL.md) for migration, recovery and
bounded offline maintenance.

Live execution cycle events also support [lossless archival](docs/CYCLE-ARCHIVAL.md).
Managed order identities and Backup cluster markers support [reconciliation-backed archival](docs/MANAGED-ORDER-ARCHIVAL.md).
Live and paper queue estimates also support [lossless archival and order-scoped reads](docs/QUEUE-ARCHIVAL.md).
Current cycles and unresolved recovery evidence remain active, while order-history
pages load client timelines through an order-scoped index.

Hard T0 captures an account's chosen starting state with no open orders. A Hard
T1 candidate requires current checkpoints for every account market and no open
orders. Promotion requires its specific approval token and rechecks eligibility.
Previous full states, accounting histories and manifests remain archived under
`hard-points/<account-uuid>/<unix-ms>/`. The active baseline changes only as part
of the recoverable promotion procedure.

Use `php bin/client.php help` for offline backup and hard-point commands. Stop
the daemon before those mutations. Synthetic evidence is not a claim that an
exchange has been reconciled; future private-exchange integration must provide
the authoritative state.

## What is preserved from M0

All tracked M0 code, tests, diagnostics, lockfile and TypePHP build experiments
are included. Its entry point is now `bin/m0.php`; its original documentation is
[here](docs/M0-README.md). To use those probes:

```bash
composer install
php bin/m0.php doctor
composer test:m0
php tools/soak.php 60
```

M0's `native/main.php` and its build experiments still target M0. The separate
`project-m1.yml` now embeds the M1 core, M2 and M3 sources and requires curl/OpenSSL.
It must be rebuilt and validated on each target toolchain; existing M0/M1
executables do not acquire M3 merely by applying the source patch.

The archive contains source, not your private configuration, local state,
credentials, existing local test evidence or old locally compiled executables.
The locked Composer vendor directory and upstream licences are included. Preserve those separately before replacing the checkout.
Do not copy an M0 SQLite database over the M1 database: M0 quote-history tables
are not an M1 accounting ledger.

### NDAX dust and transfer review

NDAX reconciliation uses the Trademinator CCXT fork's signed account ledger in addition to trade, deposit and withdrawal history. The Client requests 10,000 account postings. A response that fills this window stops reconciliation because earlier records could be missing. A shorter response cannot prove that the exchange has retained all historical data.

M3 recognizes ManualEntry codes 109, 110 and 111 from observed NDAX dust conversions. Within one account it requires distinct outgoing assets, then one gross credit, then one fee in the received asset, all within one second. This window is a Client safeguard. NDAX gives each leg its own reference. Unexpected sequences, duplicate identities and partial groups at the history boundary block import. The Client uses posted fees at their original precision.

Outgoing inventory is consumed in LIFO order. The combined acquisition cost carries into the net proceeds when all matched costs are known and in the destination quote currency. Otherwise basis remains unknown. The operation records retain conversion evidence and cannot be matched as cross-wallet transfers.

An NDAX Transfer / Other credit appears in exchange-status under transfer_review. The posted amount contributes to reconciliation. Its origin remains unverified. If you recognize the receipt but cannot establish the source, use the exact account and pending review reference after inspecting the amount and date.

```sh
php bin/client.php ndax-transfer-ack --config=config.local.json --account=ACCOUNT_UUID --approve=REVIEW_REF
```

This records receipt with unknown origin. It does not create an adjustment, assign a counterparty, authorize an order or change acquisition costs. The financial lease must be available.
