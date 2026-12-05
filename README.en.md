# bitrix-redis-cleanup

[Русский](README.md)

Standalone CLI maintenance utility for Redis cache indexes in self-hosted 1C-Bitrix / Bitrix24. Not an official Bitrix module. It does not modify Bitrix core, Redis configuration, or user sessions.

## Problem and scope

Bitrix uses non-expiring Redis sets for cache indexes (`IL:`). References may remain after the referenced cache keys expire. On the reviewed portal, 1041 of 1046 sampled references pointed to missing keys. Flushing Redis is unsafe because it also stores sessions.

Version 1.0.0 supports:

- Read-only diagnostics by default; `--apply` is required for Redis mutations.
- `children`: exact `SID|v1.1|40hex|IL:|4hex` sets. Decode binary members with phpredis (igbinary + LZ4); atomically check the original member and target existence with Lua; use SREM only for missing targets. Redis removes an empty set automatically. Cache data itself is not deleted.
- `parents`: exact `SID|v1.1|40hex|IL:` sets; remove references to missing child sets. Apply only during a maintenance window with **all** cache writers stopped: Bitrix caches partition registration within each PHP request.
- `legacy`: exact v1 IL index sets with a 40-character hex prefix, with or without a 4-character hex partition. UNLINK removes only those non-expiring sets. Apply only during maintenance after confirming no old clients use v1. Other v1 keys are counted as skipped. Version keys, BL indexes, cleanup queues and unrelated data are not processed.
- SCAN/SSCAN, Lua batches of at most 32 references, pacing, time/index limits, a process lock, separate resumable checkpoints for each mode and dry-run/apply. SCAN may repeat keys; totals are not guaranteed unique counts. Large sets (over 1000 members or too many pages) are skipped. Unknown member formats stop apply before changing the current index; earlier mutations are not rolled back.
- Checks for active RDB/AOF persistence, changed source/configuration and Redis restart at startup and every 10 SCAN pages. This reduces risk but does not guarantee no concurrent background work or latency.

## Compatibility

This is a release for **one reviewed profile**, not a universal Bitrix maintenance tool. PHP CLI 8.x with phpredis **6.3.0**, igbinary and LZ4, Redis **7.2.17**, Unix socket, db0, Redis cache serializer=2, default LZ4, full_clean disabled. The cache SID, socket and session prefix are read from `.settings.php`; cache and session namespaces must not overlap. Extra settings files, explicit compression, authentication and unreviewed versions are rejected. The trusted PHP settings file is read as bitrix, without bootstrapping the Bitrix core.

Three reviewed Bitrix source hashes are pinned (`Data/Cache/KeyValueEngine.php`, `Data/CacheEngineRedis.php`, `Session/Handlers/RedisSessionHandler.php`). A changed hash stops all processing, including cron. Do not blindly replace hashes: review the updated source and key formats first. Matching hashes do not guarantee compatibility of all components. Disable automatic cleanup during upgrades.

## Install and update

Extract the release ZIP into a separate trusted directory, then run as root:

```bash
cd /root/bitrix-redis-cleanup-release/bitrix-redis-cleanup
bash install.sh
```

Choose the installation directory (default `/usr/scripts/bitrix_redis_cleanup`) and Bitrix root (default `/home/bitrix/www`), review SHA-256 file changes and confirm. The program and its directory must be root-owned and not group/world writable; no symlinked or writable parent directories. The utility must not reside in the webroot. If `/usr/scripts` is world writable, review and correct those permissions yourself or select `/opt/bitrix-redis-cleanup`. The installer does not change ancestor permissions. Runtime logs and checkpoints are writable by bitrix and preserved on update. The pilot `cleanup.php` is left untouched; the new cron does not use it.

The installer runs self-tests and a compatibility check as bitrix. If these fail, cron is not configured. At first installation answer **N** to automatic cleanup until the new release has been verified manually.

To update locally, extract the new archive separately and run its installer, pointing at the existing installation. After the repository `avmaksimov/bitrix-redis-cleanup` is published, an explicit `bash install.sh --github` from the installed directory downloads the main branch; review the code before approving the update. No automatic remote update is configured. Existing cron remains unless explicitly changed.

## Validate and operate

```bash
cd /usr/scripts/bitrix_redis_cleanup
runuser -u bitrix -- php bitrix_redis_cleanup.php --self-test
runuser -u bitrix -- php bitrix_redis_cleanup.php --check
runuser -u bitrix -- php bitrix_redis_cleanup.php --limit=1000 --seconds=60
```

Use `--root=/path/to/site` for a different webroot. Self-test covers filters, argument guards and checkpoint logic without Redis; `--check` verifies the profile, connection and decoder round trip. Diagnostics should show `invalid=0` and `removed=0`. Investigate skipped formats. Confirm a current backup and low load; avoid active backups, then test bounded apply:

```bash
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --limit=1000 --seconds=60
```

Check the portal, sessions, load and logs. A longer initial run:

```bash
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --resume --limit=100000 --seconds=600
```

Repeat to resume the same traversal. Checkpoints reset when Redis run_id, settings or utility version changes. `next_cursor=0` means completed; the next invocation starts a new traversal. `--resume --reset` restarts from zero. `--cursor=N` is manual, incompatible with resume; never transfer a dry-run cursor to apply. Limits are checked at SCAN page boundaries and may be exceeded. A failure may cause the last page to be reprocessed.

### Offline-only modes

Diagnostic examples:

```bash
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=parents --limit=1000 --seconds=60
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=legacy --limit=1000 --seconds=60
```

Verify the partition encoding and that no legacy clients remain. Before applying, stop all cache writers (web requests, agents, cron/CLI PHP jobs, other applications), prevent concurrent cleanup and ensure a current backup. `--maintenance` is the operator's assertion of those conditions, not a check or an automatic service stop.

```bash
# Only after fulfilling the above conditions:
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=legacy --apply --maintenance --resume --limit=1000 --seconds=60
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=parents --apply --maintenance --resume --limit=1000 --seconds=60
```

Increase bounds gradually after verification. Parent cleanup should follow child cleanup. Neither offline mode is scheduled automatically.

## Cron and logs

After successful manual verification, rerun `bash install.sh` in the installed directory and explicitly accept cron setup. Select minute/hour/day of week (`*` for daily). Suggested default: 02:15 server time, adjust to avoid backups. The installer writes one managed `/etc/cron.d/bitrix-redis-cleanup` entry running as bitrix with `--mode=children --apply --resume --limit=500000 --seconds=1800`. If crond is inactive, configure it separately. Disable the job with `bash install.sh --disable-cron` and confirm. Logs and state remain.

The log `bitrix_redis_cleanup.log` and previous log `.log.1` are stored beside the script. At 5 MiB, the active log is copied to `.1` and truncated. Each run records ISO 8601 timestamps with timezone, mode, counters, cursor, errors and Redis used_memory before/after. The SUMMARY line uses spaces as thousands separators; the next line preserves the raw integer counters as JSON. END additionally displays duration as HH:MM:SS.ss and memory in binary units (KiB, MiB, GiB), retaining the raw byte and second fields. Changes in memory reflect concurrent activity too; RSS/swap may not fall immediately.

Counters: `indexes`/`members` scanned; `absent`/`live` checked targets; `removed` removed references; `invalid`, `large_skipped`, `other_skipped` unsupported or skipped work; `legacy_candidates`/`legacy_unlinked` legacy sets identified/removed. `stop=time limit` / `stop=index limit` mean normal completion at an internal bound, saving the cursor when `--resume` is enabled. There is no external timeout; limits are checked after finishing a SCAN page. `stop=persistence busy` is a deferred run, not an error. `ERROR` means the process stops with nonzero exit status.

## Testing and license

The pilot successfully checked 1041 indexes and removed 144 stale references on the reviewed portal. All three diagnostic modes of version 1.0.0 were tested on the reviewed production portal. A ten-minute child cleanup processed 181,010 indexes, removed 180,740 references, retained 1,561 live references, and encountered zero invalid formats. Redis used_memory fell by 60,474,496 bytes (57.67 MiB); normal time-limit exit and checkpoint persistence were verified. Human-readable log formatting was added before first publication and passed local self-tests; verify it on the target server after updating. Local PHP/Bash syntax, unit checks, configuration fixtures, Lua with mocked Redis commands, installation/update and cron creation/removal in an isolated sandbox with a mocked connection check passed. A real Redis/phpredis integration environment was unavailable. Parent/legacy apply and scheduled production runs have not been tested on the portal. MIT license.
