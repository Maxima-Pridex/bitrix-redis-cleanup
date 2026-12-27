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

Starting with 1.3.0, updates retain existing cron configuration unchanged, including commands, limits and customized schedules. A previously disabled job stays disabled. The installer prints a recommended weekly entry for existing installations; replace the intended entry manually after choosing a window outside backups and reboots. The installer takes no arguments.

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
| `--reset` | With `--resume`: start traversal from zero |
| `--limit=N` | Index limit (default 1000) |
| `--seconds=N` | Time limit (default 60 s) |
| `--root=PATH` | Alternate site root for a one-off check |
| `--help` | All options |

SCAN/SSCAN, small atomic batches, pauses and a single-run lock limit impact. Limits are checked at SCAN page boundaries. A completed traversal is marked by `stop=completed` and `next_cursor=0`. A profile change or Redis restart may reset the cursor. Large sets are skipped. Unknown member formats stop deletion; automatic mode waits for background RDB/AOF persistence for a bounded time, while manual modes defer work.

### Additional modes

- `--mode=children` - v1.1 child indexes (default).
- `--mode=parents` - references to missing child indexes.
- `--mode=legacy` - known old v1 index sets (UNLINK).
- `--mode=auto` - complete legacy traversal, then children, then read-only parent diagnostics, within shared limits.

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

## Weekly systemd maintenance (1.4.0)

The regular installer preserves the scheduler. Switching to the optional timer is a separate step. The example ships with `enabled=false`, which controls offline parent deletion only. The timer always applies legacy and children cleanup. Before enabling the timer, run diagnostics and confirm that no v1 clients share this Redis database and SID.

The timer runs on Sundays at 07:00 server time with no catch-up on boot. Keep the timer and the same-day Sunday window in `maintenance.json` aligned. The controller runs the regular `--mode=auto --apply` first. It uses only the result from that process. All phases must finish with zero cursors and no invalid members. Offline maintenance requires `parents.absent > threshold`. Equality skips downtime. Exit 3 is accepted only for complete scans with large sets skipped. Large sets remain untouched during offline maintenance.

The controller requires Linux, systemd, Python 3.9+ at `/usr/bin/python3`, PHP CLI at `/usr/bin/php`, redis-cli, redis-check-rdb and a dedicated local systemd-managed Redis Unix socket. It verifies the socket against the Redis service MainPID. Site PHP runs as the configured runtime account. List **all** cache writers in `services`. Check agents, CLI jobs, containers and external writers. Prevent independent restarts. Process and connection checks help detect interference but cannot guarantee isolation. Even monitoring connections to Redis can abort offline cleanup. Keep parent deletion disabled if exclusive access cannot be arranged.

Before stopping services the controller requires the entire offline budget (5400 seconds by default) plus five minutes for recovery. Otherwise it defers until the next weekly scan. The budget includes shutdown, backup and parent cleanup. Recovery can run beyond the window. Scheduled parent cleanup waits up to 300 seconds for Redis persistence within the budget. A timeout can leave a partial cleanup.

For a new timer setup, run as root from the installed directory, only if the configuration and these units do not already exist:

```bash
install -m 0600 maintenance.example.json maintenance.json
# Review socket, redis_unit, services, window and threshold. Set "enabled": true to opt in.
vi maintenance.json
/usr/bin/python3 -I -B weekly.py check
```

The check validates configuration, units, Redis, disk space and compatibility without cleanup or downtime. It does not test actual isolation or RDB recovery. After success, back up the existing cron entry outside /etc/cron.d and disable it. Check user crontabs too. Use one scheduler only. Then run in the same directory:

```bash
sed "s|@INSTALL_DIR@|$(pwd -P)|g" bitrix-redis-cleanup.service.in > /etc/systemd/system/bitrix-redis-cleanup.service
install -m 0644 bitrix-redis-cleanup.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now bitrix-redis-cleanup.timer
systemctl list-timers bitrix-redis-cleanup.timer
journalctl -u bitrix-redis-cleanup.service -n 80
```

Updates refresh the installed templates separately from live units under /etc/systemd/system. Compare them before replacement. The local maintenance.json is preserved. To turn off downtime, set `enabled=false`. To switch back to cron, run `systemctl disable --now bitrix-redis-cleanup.timer`, wait for any active maintenance to finish and restore the original cron file.

Before each stop, the controller records the active units for recovery. It checks user processes and Redis connections after shutdown. Before parent deletion, a full RDB including all databases and sessions must pass redis-check-rdb with checksum verification. The private directory `/var/lib/bitrix-redis-cleanup` retains two verified parents-*.rdb files. Protect these sensitive snapshots. Redis data is never restored automatically. Disconnecting SSH does not interrupt the systemd job.

Services restart in reverse order. A failed restart leaves pending.json for recovery. ExecStopPost retries restoration. After power loss or a repeated failure, review pending.json and run `/usr/bin/python3 -I -B weekly.py restore` as root from the installation directory. A pending recovery blocks further runs. Verify portal availability and login after maintenance. Run the offline suite from the source repository with `python3 -B -m unittest discover -s tests -v`.

## Cron and logging

On first installation, the installer offers one weekly Sunday job (02:15 by default, server timezone). Choose a time outside backups, reboots and other heavy operations. Updates do not change existing schedules. To migrate, change or disable the job, edit `/etc/cron.d/bitrix-redis-cleanup` manually; do not add a second job alongside the old one.

Automatic mode (`--mode=auto`) with `--apply` requires confirmation that no v1 clients share the same Redis database and SID. Starting in 1.3.0, legacy has no separate cap: all phases use one shared time and index budget in order. Legacy and children perform deletion; parents is always read-only, even with `--apply --maintenance`. Without `--apply` all three phases are diagnostic. Each phase must finish its traversal before the next one starts. During RDB/AOF persistence or Redis loading, the job waits in intervals of up to five seconds, for at most 300 seconds in total and within the overall time limit; it revalidates compatibility, settings and Redis process identity before continuing. If the waiting budget is exhausted, later phases are not started.

Recommended weekly arguments: `--mode=auto --apply --resume --reset --limit=10000000 --seconds=10800`. Three hours and 10 million indexes are shared safety ceilings, not mandatory work quotas. Limits are checked at SCAN page boundaries and may be slightly exceeded. Each scheduled run starts every phase from zero (`--reset`), regardless of saved cursors. After an incomplete automatic run, repeat it with `--reset` in a suitable maintenance window. Manual-mode cursors remain independent by mode and dry-run/apply, survive updates and are valid only with a matching profile and Redis process identity. GNU timeout is an emergency guard at 3 hours 2 minutes, followed by up to 15 seconds before forced termination.

Example of a full one-off maintenance run (only after compatibility, current backup, diagnostics and the absence of v1 clients have been confirmed):

```bash
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=auto --apply --resume --reset --limit=10000000 --seconds=10800
```

Omit `--apply` for a full diagnostic traversal. Each phase records an `END` reason and cursor. `AUTO END` reports status, finished phases, cumulative persistence waiting time and duration:

- `status=complete` (exit 0) - all three traversals completed with no invalid members or skipped large sets;
- `status=incomplete` (exit 3 on normal termination) - at least one phase did not complete;
- `status=attention` (exit 3) - traversals completed but invalid members or skipped large sets require review;
- error (exit 1) - deletion stopped; exit 2 is reserved for the compatibility check.

`legacy_unlinked` and `removed` count actual deletions; `absent` in parents mode counts observed references to missing child indexes. Online parent diagnostics reflect the state at each individual check and do not authorize deletion. SCAN is not a point-in-time database snapshot: keys created or changed during traversal may require another check. Forced termination does not guarantee a final PHP log entry.

`bitrix_redis_cleanup.log` is stored beside the utility. Starting in 1.2.5, `/etc/logrotate.d/bitrix-redis-cleanup` rotates it monthly, retaining 12 archives with gzip (the newest rotated log is compressed on the following rotation). A historical `.log.1` is preserved; the internal 5 MiB rotation has been removed. The log records the mode, counters, progress every five minutes, duration, Redis memory and termination reason. `stop=time limit` and `stop=index limit` indicate a reached limit; `stop=persistence busy` means deferred work; `ERROR` indicates a failure. In automatic mode, incomplete or review-required runs are also reported to STDERR. Errors also go to STDERR. Check the log after Bitrix updates.

### Per-run statistics (since 1.2.5)

With `--mode=auto`, `AUTO STATS BEFORE` and `AUTO STATS AFTER` are logged immediately before and after cleanup (also after an error when a Redis connection is available). Fields are machine-readable `name=value` pairs. Memory values are in **bytes**. `pswpin` and `pswpout` are cumulative counts of swapped pages, not bytes; compare their differences to assess activity.

- `redis_keys`, `redis_expires`, `redis_memory`, `lazyfree_pending`: selected Redis database and memory;
- `ram_total`, `ram_available`: total and available RAM;
- `swap_total`, `swap_used`, `pswpin`, `pswpout`: SWAP capacity, usage, and cumulative activity;
- `zram_enabled`, `zram_data`, `zram_compressed`, `zram_memory`: active ZRAM status, original and compressed data, and physical RAM used by ZRAM.

Missing SWAP or ZRAM is normal: sizes and usage are `0`, `zram_enabled=0`. Unavailable values are `N/A` and never interrupt cleanup. ZRAM is measured through `/sys/block/zram*/mm_stat` and `disksize`, without requiring the `zramctl` command. Site activity can affect these values independently of cleanup.

For recent summaries:

```bash
grep -E 'AUTO (START|END|STATS)' /usr/scripts/bitrix_redis_cleanup/bitrix_redis_cleanup.log | tail -28
```

`install.sh` installs the logrotate rule for the actual installation directory and runtime account, without changing existing cursors or the configured schedule. It requires logrotate. Existing logs are preserved.

## License

MIT. Independent utility; not an official Bitrix module.

Maxima Pridex is a brand of MTG. Business Solutions.
