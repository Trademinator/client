# M6 Foundation · 6.0.1–6.0.7

This release adds a local activity viewer and a shared command interface to the Client daemon. The browser has no order, configuration, execution authorization, ledger repair or exchange credential commands. Existing M5 qualification and authorization checks remain in place.

## Start or upgrade

Keep the existing JSON file and data directory. Install dependencies from the lockfile with `composer install`. The stylesheet, icon and JavaScript ship with the Client. The daemon needs one restart after upgrading. From the Client directory, use the following commands in a terminal.

```sh
php bin/client.php doctor
php bin/client.php web-setup --config=config.local.json
php -d memory_limit=512M bin/client.php run --config=config.local.json
```

Already running M6? Use a second terminal for setup. The daemon notices enrollment immediately. Refresh the browser after setup. Run `php bin/client.php instances` to see the URL, normally [http://127.0.0.1:8765/](http://127.0.0.1:8765/). Use the same `--data-dir` override on setup and run if applicable. Never paste an exchange key into the password prompt.

- **Access** uses one administrator password per data directory, without a username. Use 12–1024 UTF-8 bytes. Passwords are stored as Argon2id hashes. Add `--totp` to enroll a six-digit authenticator using PHP sodium. Only the local terminal displays the secret. A code is valid once per time step.
- **Recovery** uses `web-setup --replace` from an authorized local account. This invalidates all browser sessions. Include `--totp` again to enroll a new second factor. Without that flag a reset removes the previous factor. Noninteractive provisioning accepts one line from a private pipe with `--password-stdin`.
- **Sessions** remain open for monitoring when administrative access expires after 30 minutes. Ordinary tokens are scoped to the browser tab and expire after 24 hours without contact. Remembered tokens have a 30-day lifetime. Session tokens survive a daemon restart. The daemon stores only token digests. Use **Instance** to revoke another session after confirming your password. Sign out on a shared device.
- **Activity** shows the newest 100 matches. Click an event name to inspect redacted JSON. Exchange, market and severity filters match exact values without regard to case. Event and search use substrings. Pause affects this view only. Resuming loads a fresh snapshot. The daemon and other browsers continue independently. Recent history is bounded to 1,024 scanned entries, 512 KiB of input and 192 KiB per Web response. Compressed archives are offline records.

- **Refresh** on Activity or Instance requests a read-only [market check](M4-INSTALL.md#market-checks) across the instance. The daemon combines clicks within two seconds. Open a `paper_market_event` or `live_market_event` to see the reasons. Acknowledgement means the request was queued. Results arrive asynchronously. Automatic status updates and browser reloads do not request checks.

## Instances and languages

On Windows the Web UI requires PHP's sockets extension to reserve its TCP address exclusively. Enable `extension=sockets` in the CLI `php.ini` and check `web_ui.listener` with `php bin/client.php doctor`. If sockets are unavailable, the daemon keeps local control available and reports the Web UI as unavailable.

Each data directory has a persistent UUIDv7, private setup and last successful automatic port. Existing configurations default to loopback and automatic selection from 8765–8864. A fixed port conflict emits a warning and leaves native control available. Changes to the listener require a restart. Example optional top-level fields follow.

```json
{
  "web_ui": {
    "name": "Desk",
    "enabled": true,
    "bind": "127.0.0.1",
    "port": "auto",
    "advertise": false,
    "locale": "en",
    "socket_budget": 64
  },
  "command_aliases": {
    "warnings": {
      "command": "activity.history",
      "args": {"severity": "warning", "market": "$pair"}
    }
  }
}
```

Use separate data directories for distinct instances. Keep `web_ui.enabled` false to disable the browser listener entirely. A non-loopback bind requires TLS. Set `web_ui.bind` to the private IP address and `web_ui.tls` to an object with `local_cert` and optionally `local_pk` paths. Use a trusted certificate covering the IP. For LAN discovery, explicitly set `advertise` true with TLS and a private IPv4 bind. Discovery uses PHP sockets and link-local multicast at 239.255.87.65 UDP port 8765 with TTL 1. It announces public instance metadata only. Check the address before signing in.

```sh
php bin/client.php instances --lan
php bin/client.php instances --manual=http://127.0.0.1:8765
php bin/client.php instances --save=http://127.0.0.1:8765 --label=Desk
php bin/client.php instances --forget=http://127.0.0.1:8765
php bin/client.php languages --config=config.local.json
php bin/client.php languages --template=es > es.json
php bin/client.php languages --config=config.local.json --install=es.json
php bin/client.php languages --config=config.local.json --remove=es
```

Use [versioned language packages](../m6/lang/README.md) from a trusted source. Verify the maintainer’s SHA-256 digest with `--sha256=HEX` when installing. Reload the page to see new options. Missing strings fall back from regional to base language to bundled neutral English.

## Shared protocol

HTTP serves a fixed list of bundled assets. The browser uses same-origin WebSocket `/ws` for requests, replies and event pushes. Host and Origin must match the listener address and port. Use the numeric address or localhost on loopback. The connection budget includes pending handshakes. Screens share no trading state with each other.

```json
{"v":1,"id":"1","command":"hello","args":{"locale":"en"}}
{"v":1,"id":"2","command":"activity.subscribe","args":{"market":"XRP/USD","limit":50}}
```

Authenticate before subscribing. Replies carry the same ID, `ok` and either `data` or a bounded error code. Pushes contain `v`, `event` and `data`. Only hello, login and session resume are public. Confirmation levels are read access, explicit confirmation, fresh password, and fresh password plus confirmation and the configured second factor. Fresh proofs are single-use and bound to the connection. Local native control has a separate trust boundary. List registry metadata or use the sample alias through that socket.

```sh
php bin/client.php ui --config=config.local.json
php bin/client.php ui --config=config.local.json --command=status
php bin/client.php ui --config=config.local.json --command=warnings --args='{"pair":"XRP/USD"}'
```

Aliases expand once to a shared read command. They cannot execute shell commands. No browser request is forwarded to the existing privileged IPC dispatcher.

## Logging

Use `log_level` for disk and `--verbose` for debug console output. Additional thresholds are independent. This example enables native logging and sends short event summaries to two local UDP collectors. UDP is best effort and unencrypted. Use a trusted path or a local relay. Native and remote forwarding default to off.

```json
{
  "logging": {
    "console_level": "info",
    "web_level": "info",
    "native_log": "warning",
    "remote_syslog": [
      {"url": "udp://127.0.0.1:514", "level": "error"},
      {"url": "udp://127.0.0.1:1514", "level": "critical"}
    ]
  }
}
```

The active file is `logs/client.jsonl`. Rotation happens on the first write of a new UTC day or at 100 MiB, configurable via `log_max_bytes`. A background worker separates closed files by severity under `logs/archive` and uses XZ/LZMA2 when available, with plain JSONL fallback. Interrupted work resumes from pending files. Defaults for `logging.retention_days` are 2 for debug, 14 for info, 30 for notice and success, 90 for warning, 180 for error and 365 for critical. The worker applies `logging.max_bytes` (2 GiB) by deleting the oldest files in the lowest severity first. Active and pending files are protected. Explicit `log_keep` preserves the legacy numbered rotation policy. Existing numbered files stay intact during upgrade.

## Acceptance and rollback

Run `composer test:m6`, `composer test` and `composer lint`. Confirm two browsers can sign in, filter events, inspect JSON and disconnect while ticks continue. Verify the displayed mode and local control status before and after restart. Credentials, authorizations and the financial ledger need no migration. For rollback stop the daemon, restore the previous Client code and dependencies, remove any new M6-only JSON fields and restart with the same data directory. Keep the private M6 directory for future upgrades.
