# Bitrix Redis Cleanup

[Русский](README.md)

CLI utility for cleaning stale Redis cache indexes in self-hosted Bitrix24 and 1C-Bitrix. No Bitrix core changes; cache values and user sessions are not deleted.

Non-expiring `IL:` sets may retain references to expired cache data. The utility checks references and atomically removes stale set members using Redis.

## Requirements

- Linux, PHP CLI 8.x, phpredis 6.3.0 with igbinary and LZ4, Redis 7.2.17.
- Redis cache via Unix socket, db0, serializer=2, default LZ4, `full_clean` disabled.
- Supported index formats: `v1.1` (current), `v1` (legacy).

The cache SID, socket and session prefix are read from `.settings.php`. Core compatibility is checked against SHA-256 hashes of three cache/session implementation files. Processing stops on changed source, unsupported configuration or versions. Do not bypass these checks without reviewing the new format. Disable automatic cleanup during core updates.

## Installation

Download the [main branch archive](https://github.com/avmaksimov/bitrix-redis-cleanup/archive/refs/heads/main.zip), extract it to a trusted directory and run as root:

```bash
bash install.sh
```

Choose an installation directory or press Enter to use the directory containing `install.sh`. Default document root: `/home/bitrix/www`. The installation directory and its ancestors must be root-owned, not group/world writable, and not symlinks. The bitrix user must be able to access the directory; do not install inside the webroot or an inaccessible `/root` directory.

The installer compares file hashes, asks for confirmation, creates logs and state, and checks compatibility. Enable automatic cleanup only after manual verification.

## Usage

Run from the installation directory:

```bash
# Read-only diagnostics
runuser -u bitrix -- php bitrix_redis_cleanup.php

# Bounded test cleanup
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --limit=1000 --seconds=60

# Resumable cleanup
runuser -u bitrix -- php bitrix_redis_cleanup.php --apply --resume --limit=500000 --seconds=1800
```

Ensure a current backup and low load before cleanup. Check site availability and sessions after a test run. Diagnostics should report `invalid=0` and `removed=0`.

| Option | Purpose |
|---|---|
| `--apply` | Enable stale reference removal |
| `--resume` | Continue from the saved cursor |
| `--limit=N` | Index limit (default 1000) |
| `--seconds=N` | Time limit (default 60 seconds) |
| `--root=PATH` | Alternate document root |
| `--check` | Compatibility check |
| `--help` | All options |

SCAN/SSCAN, bounded Lua batches, pacing and a process lock limit interference. Bounds are checked after a SCAN page; `--resume` saves the cursor. `next_cursor=0` means traversal is complete. Changes to the profile, utility version or Redis run ID reset the cursor. Large sets are skipped, unknown formats stop deletion, and active RDB/AOF persistence defers work.

### Additional modes

| Mode | Purpose |
|---|---|
| `--mode=children` | Stale references in v1.1 child indexes (default) |
| `--mode=parents` | References to missing v1.1 child sets |
| `--mode=legacy` | Known IL: index sets of the old v1 format |

Diagnostics for `parents` and `legacy` can run online. Deletion requires a maintenance window with all cache writers stopped (web, agents, cron, CLI and other clients), a current backup and no parallel cleanup. For legacy cleanup, also confirm no old clients remain. `--maintenance` asserts these conditions; it does not stop services.

```bash
# Only after satisfying the maintenance conditions:
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=legacy --apply --maintenance --resume
runuser -u bitrix -- php bitrix_redis_cleanup.php --mode=parents --apply --maintenance --resume
```

Clean parent indexes after child indexes. Other formats, version keys, BL indexes, cleanup queues and sessions are not processed.

## Update and cron

Run `bash install.sh` from the installed directory. It downloads the current main branch, displays changes and asks for approval. A GitHub Release is not required. For an offline update, extract the archive separately and select the existing installation directory. Logs and checkpoints are preserved.

When configuring cron, choose a daily time (default 02:15, server time), avoiding backups. `/etc/cron.d/bitrix-redis-cleanup` runs as bitrix and processes only child indexes for up to 30 minutes or 500,000 indexes per run. Disable with `bash install.sh --disable-cron`. Existing schedules are preserved unless you approve a change.

## Log

`bitrix_redis_cleanup.log` is stored beside the utility; at 5 MiB the previous log is retained as `.log.1`. Entries include timestamps, mode, counters (human-readable and JSON), cursor, duration and Redis memory. `stop=time limit` and `stop=index limit` indicate normal completion, `stop=persistence busy` indicates deferred work, and `ERROR` indicates failure. Swap/RSS may not decrease immediately.

## License

MIT. Independent utility, not an official Bitrix module.
