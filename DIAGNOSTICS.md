# Memory defaults and diagnostic evidence

All entry points using `m1/bootstrap.php`, including the daemon and its paper
workers, now raise PHP limits below 512 MiB to `512M`. Higher limits and `-1`
are preserved. This is a limit per process, not a reservation or a total client
budget. For an intentional lower limit use `TRADEMINATOR_MEMORY_LIMIT=256M`;
the override accepts PHP sizes of at least 16M, or `-1`.

Restart the daemon after applying this patch; existing processes keep their
current settings. No Composer, npm or database migration is needed.

```bash
php bin/client.php run --config=config.local.json
```

The daemon, paper discovery and paper workers keep private evidence under the
configured data directory's `diagnostics/` subdirectory. Each process retains
60 memory samples (normally one every 30 seconds), 48 recent event summaries
and 16 warning/error summaries. Samples are cooperative: a blocked operation
can delay them. Each summary includes PHP allocated memory; samples also
include used and peak bytes. Exchange/stage labels and selected operational
counters are included when available.

PHP fatal errors, including memory exhaustion, are captured using a 512 KiB
emergency reserve. The record includes relative source location and, for an
OOM, the actual limit and attempted allocation. Caught worker/daemon failures
include exception class and source-only trace frames. Failure records survive
worker-directory cleanup and restarts. Retention is bounded to 16 failure and
16 process records, with each report input capped at 128 KiB. Normal worker
churn does not evict the separate failure history.

After an error, collect the evidence with one command and share the JSON:

```bash
php bin/client.php diagnostics --config=config.local.json > trademinator-diagnostics.json
```

Use the same config/data directory as the daemon. The collector works while
the daemon is running or stopped and requires neither exchange credentials nor
network access. It includes PHP/extensions, relevant Composer lock versions,
and source fingerprints. It never collects configuration contents, environment
variables, raw logs, exception messages, HTTP payloads, wallet balances,
account/run IDs, or trace arguments. Diagnostic files are private (0700 directory,
0600 records on Unix). The export's permissions follow your shell's umask.

These records help diagnose the next failure; they cannot reconstruct this
patch's preceding crash. Native crashes, SIGKILL, host OOM kills and power loss
cannot invoke PHP shutdown handlers. The last running snapshot can therefore
be stale. Storage errors are best effort and cannot stop trading. This change
does not automatically restart a failed daemon or change existing worker retry
rules, order handling, reconciliation, or recovery behavior.

Raising the limit does not establish or fix a memory leak. Compare memory
samples and failure locations before changing CCXT or reconciliation logic.

Offline regression checks (including a real OOM in an isolated child):

```bash
php tests/memory-diagnostics.php
```
