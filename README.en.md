# Bitrix Redis Cleanup

[Русский](README.md)

A standalone utility for cleaning stale Redis cache indexes in self-hosted Bitrix24 and 1C-Bitrix. It does not modify the kernel or delete cached payloads or user sessions. Persistent `IL:` sets may retain references to expired cache keys; the utility atomically checks and removes stale references.

## Requirements and compatibility

Linux, system logrotate, PHP CLI 8.0+, phpredis supporting the configured serializer and compression, and Redis with SCAN, SSCAN, EVAL, SREM and UNLINK. A standalone unauthenticated Redis instance over a Unix socket or TCP; Redis cache with `full_clean` disabled and a separate session prefix. Additional settings files, custom engines, clusters and authentication are not supported.

Connection settings, database, cache SID, session prefix, serializer and compression are resolved from `.settings.php` and standard Bitrix Redis connection defaults. The source format is detected; known `v1.1` and legacy `v1` indexes are supported. Exact Redis/phpredis versions are not required. The main module version is logged (verified on 26.1100.0); the version alone does not establish compatibility.

To permit deletion, the installer creates a local `compatibility.json` only from a known core profile. Source token fingerprints ignore ordinary comments and whitespace. Code changes or unknown profiles block deletion, but allow diagnostics of known formats when the connection profile is supported. A new profile requires developer review; do not remove the profile to bypass protection. Disable cleanup during kernel upgrades.

## Install and update

Download the [main branch archive](https://github.com/Maxima-Pridex/bitrix-redis-cleanup/archive/refs/heads/main.zip), extract it to a trusted directory and run as root:

```bash
bash install.sh
```

Choose the installation directory (Enter = beside the installer), Bitrix document root and runtime user (usually `bitrix`). The installation directory and its ancestors must be root-owned, not writable by group/others, and not symbolic links. The runtime user needs access to the directory and Redis. Do not install inside the webroot or an inaccessible `/root`.

To update from GitHub, run `bash install.sh` from the installed directory. Files are compared by SHA-256 and changes require confirmation. No GitHub Release is required. If the installer has changed, the downloaded installer takes over before planning the update. Newly introduced files are recovered from that same downloaded archive even if the old installer did not know their filenames. No second invocation or extra arguments are needed. The downloaded installer runs as root before plan confirmation, so update only from a trusted repository. Temporary files are cleaned up on exit. `config.json`, compatibility profile, logs and traversal state are preserved. For a local update, extract the archive separately and specify the previous installation directory.

Updates retain the existing schedule without additional questions. The standard `children` job is migrated once to `auto` after compatibility validation and approval of the overall installation plan; before approving, ensure no old-format cache clients share the Redis database and SID. Existing `auto` and customized jobs remain unchanged. A previously disabled job stays disabled. The installer takes no arguments.

When migrating from 1.0.0, use the **new** installer from a downloaded archive for the first update, specifying the existing installation directory. The old installer cannot create the compatibility profile. The 1.0.0 cursor is migrated only if the original profile, settings and Redis process identity match; otherwise traversal restarts.

## Usage

Run in the installation directory as the configured user (`bitrix` in examples):

```bash
# Dry run
runuser -u bitrix -- php bitrix_redis_cleanup.php

# Compatibility check (exit 2: deletion not approved)
runuser -u bitrix -- php bitrix_redis_cleanup.php --check

# Trial cleanup
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --limit=1000 --seconds=60

# Cleanup with saved cursor
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --resume --limit=500000 --seconds=1800
```

Before deletion, verify a current backup, diagnostic results (`invalid=0`, `removed=0`), portal availability and sessions. Run during low load.

| Option | Purpose |
|---|---|
| `--apply` | Enable deletion |
| `--resume` | Save and resume cursor |
| `--limit=N` | Index limit (default 1000) |
| `--seconds=N` | Time limit (default 60 s) |
| `--root=PATH` | Alternate site root for a one-off check |
| `--help` | All options |

SCAN/SSCAN, small atomic batches, pauses and a single-run lock limit impact. Limits are checked at SCAN page boundaries. `next_cursor=0` means traversal is complete. A profile change or Redis restart may reset the cursor. Large sets are skipped. Unknown member formats stop deletion; RDB/AOF background persistence defers work.

### Additional modes

- `--mode=children` - v1.1 child indexes (default).
- `--mode=parents` - references to missing child indexes.
- `--mode=legacy` - known old v1 index sets (UNLINK).
- `--mode=auto` - legacy followed by children within shared limits; never cleans parents.

Legacy cleanup can run online after confirming the core uses v1.1 and no other v1 cache clients remain. Only persistent IL: sets of the known format and exact SID are eligible. UNLINK frees memory asynchronously; the lazy-free queue may temporarily grow. Core compatibility checks are mandatory.

Parent deletion still requires offline maintenance with all cache writers stopped (web, agents, cron, CLI and other clients), a current backup and `--maintenance`. This option does not stop services itself. Resume with fresh PHP processes after cleanup.

```bash
# Legacy diagnostics
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=legacy --limit=1000 --seconds=60

# After confirming no v1 clients remain
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=legacy --apply --resume

# Only after fulfilling maintenance conditions:
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=parents --apply --maintenance --resume
```

Clean parents after children. Other formats, version keys, BL, internal queues and sessions are not processed.

## Cron and logging

On first installation, the installer offers daily cleanup and a start time (02:15 by default, server timezone). Choose a time outside backups. Updates retain the schedule. To change or disable the job, edit `/etc/cron.d/bitrix-redis-cleanup` manually.

`/etc/cron.d/bitrix-redis-cleanup` runs combined cleanup (`--mode=auto`) after general approval of automatic cleanup, provided no v1 clients share the same Redis database and SID. The standard children-only job is migrated as part of the approved update plan; customized jobs are retained. Shared internal limits are 30 minutes or 500,000 indexes. The combined job gives legacy up to five minutes and 50,000 indexes (at most one sixth of the time and one tenth of the index budget), then children receives the remaining budget. Limits are checked at SCAN page boundaries and may be slightly exceeded. Mode-specific cursors survive updates. Background persistence or errors prevent the next phase. After a full legacy traversal, the next pass starts at zero, even when no old keys were found. Normal termination of each phase logs the reason and cursor; `AUTO END` records the combined result. GNU timeout is an emergency guard at 32 minutes, followed by up to 15 seconds before forced termination. Its signal is reported to cron STDERR; a final PHP log entry is not guaranteed after forced termination.

`bitrix_redis_cleanup.log` is stored beside the utility. Starting in 1.2.5, `/etc/logrotate.d/bitrix-redis-cleanup` rotates it monthly, retaining 12 archives with gzip (the newest rotated log is compressed on the following rotation). A historical `.log.1` is preserved; the internal 5 MiB rotation has been removed. The log records the mode, counters, progress every five minutes, duration, Redis memory and termination reason. `stop=time limit` and `stop=index limit` are normal; `stop=persistence busy` means deferred work; `ERROR` indicates a failure. Errors also go to STDERR. Check the log after Bitrix updates.

### Daily statistics (1.2.5)

With `--mode=auto`, `AUTO STATS BEFORE` and `AUTO STATS AFTER` are logged immediately before and after cleanup (also after an error when a Redis connection is available). Fields are machine-readable `name=value` pairs. Memory values are in **bytes**. `pswpin` and `pswpout` are cumulative counts of swapped pages, not bytes; compare their differences to assess activity.

- `redis_keys`, `redis_expires`, `redis_memory`, `lazyfree_pending`: selected Redis database and memory;
- `ram_total`, `ram_available`: total and available RAM;
- `swap_total`, `swap_used`, `pswpin`, `pswpout`: SWAP capacity, usage, and cumulative activity;
- `zram_enabled`, `zram_data`, `zram_compressed`, `zram_memory`: active ZRAM status, original and compressed data, and physical RAM used by ZRAM.

Missing SWAP or ZRAM is normal: sizes and usage are `0`, `zram_enabled=0`. Unavailable values are `N/A` and never interrupt cleanup. ZRAM is measured through `/sys/block/zram*/mm_stat` and `disksize`, without requiring the `zramctl` command. Site activity can affect these values independently of cleanup.

For recent daily summaries:

```bash
grep -E 'AUTO (START|END|STATS)' /usr/scripts/bitrix_redis_cleanup/bitrix_redis_cleanup.log | tail -28
```

`install.sh` installs the logrotate rule for the actual installation directory and runtime account, without changing existing cursors or the configured schedule. It requires logrotate. Existing logs are preserved.

## License

MIT. Independent utility; not an official Bitrix module.

Maxima Pridex is a brand of MTG. Business Solutions.
