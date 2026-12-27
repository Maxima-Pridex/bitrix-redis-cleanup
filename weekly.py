#!/usr/bin/python3
"""Opt-in systemd controller. Bitrix and the cleaner only run as the site user."""
import datetime as dt
import fcntl
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import socket
import stat
import struct
import subprocess
import sys
import tempfile
import time

BASE = Path(__file__).resolve().parent
DATA = Path('/var/lib/bitrix-redis-cleanup')
PENDING = DATA / 'pending.json'
CRON = Path('/etc/cron.d/bitrix-redis-cleanup')
LOCK = Path('/run/bitrix-redis-cleanup.lock')
CONFIG = BASE / 'maintenance.json'
PATH = '/usr/sbin:/usr/bin:/sbin:/bin'
ENV = {'PATH': PATH, 'LANG': 'C', 'LC_ALL': 'C'}
UNIT = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_.@-]*\.service')
TIME = re.compile(r'(?:[01][0-9]|2[0-3]):[0-5][0-9]')
RESERVE = 300  # leave time for starting services


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def trusted(path, directory=False):
    for item in (path, *path.parents):
        st = item.lstat()
        kind = stat.S_ISDIR if item != path or directory else stat.S_ISREG
        require(kind(st.st_mode) and st.st_uid == 0 and not st.st_mode & 0o022,
                'Unsafe path: ' + str(item))


def load_settings():
    trusted(CONFIG)
    trusted(BASE / 'config.json')
    trusted(BASE / 'bitrix_redis_cleanup.php')
    site = json.loads((BASE / 'config.json').read_text())
    cfg = json.loads(CONFIG.read_text())
    validate(cfg)
    account = pwd.getpwnam(site['user'])
    require(account.pw_uid != 0, 'Root runtime user')
    return cfg, account


def validate(cfg):
    fields = {'enabled', 'threshold', 'socket', 'redis_unit', 'services',
              'window_start', 'window_end', 'offline_seconds'}
    require(isinstance(cfg, dict) and set(cfg) == fields, 'Unexpected maintenance configuration')
    require(type(cfg['enabled']) is bool, 'Invalid enabled flag')
    require(type(cfg['threshold']) is int and cfg['threshold'] > 0, 'Invalid threshold')
    require(type(cfg['offline_seconds']) is int and 60 <= cfg['offline_seconds'] <= 7200,
            'Invalid offline_seconds')
    require(TIME.fullmatch(cfg['window_start']) and TIME.fullmatch(cfg['window_end'])
            and cfg['window_start'] < cfg['window_end'], 'Invalid Sunday window')
    require(re.fullmatch(r'/[a-zA-Z0-9_./-]+', cfg['socket']) and '..' not in Path(cfg['socket']).parts,
            'Invalid socket')
    require(UNIT.fullmatch(cfg['redis_unit']), 'Invalid redis_unit')
    units = cfg['services']
    require(isinstance(units, list) and 1 <= len(units) <= 8 and len(set(units)) == len(units),
            'Expected one to eight distinct services')
    for unit in units:
        require(UNIT.fullmatch(unit) and unit not in
                (cfg['redis_unit'], 'bitrix-redis-cleanup.service', 'sshd.service', 'ssh.service'),
                'Invalid writer unit')


def remaining(cfg, now):
    if now.weekday() != 6 or not cfg['window_start'] <= now.strftime('%H:%M') < cfg['window_end']:
        return 0
    end = dt.datetime.combine(now.date(), dt.time.fromisoformat(cfg['window_end']))
    return max(0, int((end - now).total_seconds()))


def execute(args, timeout=30, codes=(0,), env=ENV, **kw):
    result = subprocess.run(args, env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                            stderr=subprocess.STDOUT, timeout=timeout, **kw)
    output = result.stdout.decode('utf-8', 'replace')
    if result.returncode not in codes:
        raise RuntimeError(f'{args[0]} exited {result.returncode}: {output[-1500:]}')
    return output, result.returncode


def property_of(unit, key):
    return execute(['systemctl', 'show', '-p', key, '--value', unit], 10)[0].strip()


def service_state(unit):
    require(property_of(unit, 'LoadState') == 'loaded', f'Unit not loaded: {unit}')
    state = property_of(unit, 'ActiveState')
    require(state in ('active', 'inactive'), f'{unit} is {state}')
    return state


def sync_dir():
    fd = os.open(DATA, os.O_DIRECTORY | os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def remember(units):
    with tempfile.NamedTemporaryFile(dir=DATA, mode='w', delete=False) as out:
        json.dump(units, out)
        out.flush()
        os.fsync(out.fileno())
    os.replace(out.name, PENDING)
    sync_dir()


def restore():
    if not PENDING.exists():
        return
    trusted(PENDING)
    units = json.loads(PENDING.read_text())
    require(isinstance(units, list) and all(UNIT.fullmatch(u) for u in units), 'Bad recovery list')
    failed = []
    for unit in reversed(units):
        try:
            print('RESTORE', unit, flush=True)
            execute(['systemctl', 'start', unit], 55)
            require(service_state(unit) == 'active', 'Service not active')
        except Exception as exc:
            print('RESTORE ERROR', unit, exc, file=sys.stderr)
            failed.append(unit)
    require(not failed, 'Recovery still pending: ' + ', '.join(failed))
    PENDING.unlink()
    sync_dir()


def single_value(output, prefix):
    matches = [line[len(prefix):] for line in output.splitlines() if line.startswith(prefix)]
    require(len(matches) == 1, 'Missing or duplicate ' + prefix)
    return matches[0]


def report(output, code, offline=False):
    phases = json.loads(single_value(output, 'BRC_RESULT='))
    expected = {'parents': True} if offline else {'legacy': True, 'children': True, 'parents': False}
    require(list(phases) == list(expected), 'Missing phase or wrong phase order')
    skipped = 0
    for name, apply in expected.items():
        phase = phases[name]
        stats = phase['stats']
        require(phase['apply'] is apply and phase['stop'] == 'completed' and phase['cursor'] == '0',
                'Incomplete or unexpected phase: ' + name)
        for key in ('invalid', 'large_skipped', 'absent', 'live', 'removed', 'members'):
            require(type(stats[key]) is int and stats[key] >= 0, 'Bad counter: ' + key)
        require(stats['invalid'] == 0, 'Invalid members in ' + name)
        skipped += stats['large_skipped']
    require(code == (3 if skipped and not offline else 0), 'Unexpected exit status')
    stats = phases['parents']['stats']
    require(stats['removed'] == (stats['absent'] if offline else 0)
            and stats['absent'] + stats['live'] <= stats['members'], 'Invalid parent counters')
    if skipped:
        print(f'ATTENTION large_skipped={skipped}', flush=True)
    return stats['absent']


def idle_user(uid):
    for entry in Path('/proc').iterdir():
        if not entry.name.isdigit():
            continue
        try:
            require(entry.stat().st_uid != uid, f'Site user still running PID {entry.name}')
        except ProcessLookupError:
            continue
        except FileNotFoundError:
            continue


class Controller:
    def __init__(self, cfg, account):
        self.cfg, self.user = cfg, account
        self.cli = ['redis-cli', '--raw', '-s', cfg['socket']]
        self.env = dict(ENV, BRC_SOCKET=cfg['socket'], HOME=account.pw_dir,
                        USER=account.pw_name, LOGNAME=account.pw_name)
        self.deadline = None

    def budget(self, maximum):
        if self.deadline is None:
            return maximum
        seconds = min(maximum, int(self.deadline - time.monotonic()),
                      remaining(self.cfg, dt.datetime.now()) - RESERVE)
        require(seconds > 0, 'Maintenance budget expired')
        return seconds

    def redis(self, idle=False):
        # Match the configured local socket to the daemon managed by systemd.
        pid = int(property_of(self.cfg['redis_unit'], 'MainPID'))
        with socket.socket(socket.AF_UNIX) as sock:
            sock.settimeout(3)
            sock.connect(self.cfg['socket'])
            peer = struct.unpack('3i', sock.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            require(pid > 1 and peer[0] == pid, 'Redis socket does not belong to configured service')
        out, _ = execute(self.cli + ['INFO', 'all'], self.budget(10))
        info = dict(line.split(':', 1) for line in out.splitlines() if ':' in line)
        run = info['run_id']
        require(re.fullmatch('[a-f0-9]{40}', run) and int(info['process_id']) == pid
                and self.env.setdefault('BRC_RUN_ID', run) == run, 'Redis changed')
        if idle:
            require(info['connected_clients'] == '1' and info['connected_slaves'] == '0',
                    'Unexpected Redis clients or replicas')
        return info

    def php(self, args, timeout, codes=(0,)):
        # Python starts PHP directly after dropping UID, GID and supplementary groups.
        user = self.user
        out, code = execute(['/usr/bin/php', str(BASE / 'bitrix_redis_cleanup.php'), *args],
                            self.budget(timeout), codes, self.env, user=user.pw_uid,
                            group=user.pw_gid, extra_groups=os.getgrouplist(user.pw_name, user.pw_gid),
                            cwd=BASE)
        print(out, end='', flush=True)
        return out, code

    def check(self):
        for tool in ('redis-cli', 'redis-check-rdb', 'systemctl', '/usr/bin/php'):
            require(shutil.which(tool, path=PATH), 'Missing ' + tool)
        for unit in self.cfg['services']:
            service_state(unit)
        self.redis()
        out, _ = self.php(['--check'], 60)
        profile = single_value(out, 'BRC_PROFILE=')
        require(re.fullmatch('[a-f0-9]{64}', profile), 'Invalid profile')
        self.env['BRC_PROFILE'] = profile

    def check_space(self, info):
        require(shutil.disk_usage(DATA).free >= int(info['used_memory']) * 2 + 134217728,
                'Insufficient free space for backup')

    def backup(self):
        self.check_space(self.redis(idle=True))
        with tempfile.TemporaryDirectory(dir=DATA) as tmp:
            path = Path(tmp) / 'snapshot.rdb'
            execute(self.cli + ['--rdb', str(path)], self.budget(300))
            result, _ = execute(['redis-check-rdb', str(path)], self.budget(180))
            require(path.stat().st_size > 0 and 'Checksum OK' in result and 'RDB looks OK' in result,
                    'RDB verification failed or checksums disabled')
            with path.open('rb') as f:
                os.fsync(f.fileno())
            dest = DATA / f'parents-{time.time_ns()}.rdb'
            os.replace(path, dest)
            sync_dir()
            print('VERIFIED', dest, flush=True)
        copies = sorted(p for p in DATA.iterdir() if re.fullmatch(r'parents-[0-9]{19}\.rdb', p.name))
        for old in [p for p in copies if p != dest][:-1]:
            old.unlink()

    def writers_stopped(self):
        for unit in self.cfg['services']:
            require(service_state(unit) == 'inactive', 'Writer active: ' + unit)
        idle_user(self.user.pw_uid)

    def offline(self):
        units = [u for u in self.cfg['services'] if service_state(u) == 'active']
        limit = self.cfg['offline_seconds']
        require(remaining(self.cfg, dt.datetime.now()) >= limit + RESERVE, 'Insufficient time')
        self.deadline = time.monotonic() + limit
        stopped = []
        try:
            for unit in units:
                stopped.append(unit)
                remember(stopped)
                print('STOP', unit, flush=True)
                execute(['systemctl', 'stop', unit], self.budget(90))
            self.writers_stopped()
            self.backup()
            self.writers_stopped()
            info = self.redis(idle=True)
            self.env['BRC_CONNECTIONS'] = str(int(info['total_connections_received']) + 1)
            seconds = self.budget(limit) - 10
            require(seconds >= 1, 'No time for offline pass')
            out, code = self.php(['--mode=parents', '--maintenance', '--apply', '--resume',
                                  '--reset', '--limit=10000000', f'--seconds={seconds}'], limit)
            print('PARENTS removed=', report(out, code, offline=True), flush=True)
        finally:
            restore()

    def read_policy(self):
        trusted(CONFIG)
        return json.loads(CONFIG.read_text())

    def weekly(self):
        require(not CRON.exists(), 'Managed cron still exists')
        require(remaining(self.cfg, dt.datetime.now()) > 0, 'Outside the Sunday window')
        self.check()
        out, code = self.php(['--mode=auto', '--apply', '--resume', '--reset',
                              '--limit=10000000', '--seconds=10800'], 10920, (0, 3))
        count = report(out, code)
        print(f"DECISION absent={count} threshold={self.cfg['threshold']}", flush=True)
        if not self.cfg['enabled'] or count <= self.cfg['threshold']:
            print('No offline maintenance required')
            return
        if remaining(self.cfg, dt.datetime.now()) < self.cfg['offline_seconds'] + RESERVE:
            print('DEFERRED insufficient time in Sunday window')
            return
        # Re-read the opt-in before taking the site offline, even on a long run.
        require(self.cfg == self.read_policy(), 'Policy changed during the online scan')
        self.check()
        self.check_space(self.redis())
        self.offline()


def main(action):
    require(os.geteuid() == 0, 'Root required')
    os.umask(0o077)
    if action == 'restore' and not PENDING.exists():
        return
    if action == 'run':
        require(os.getenv('INVOCATION_ID') and os.getppid() == 1, 'Use the systemd service')
    with LOCK.open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        DATA.mkdir(mode=0o700, exist_ok=True)
        trusted(DATA, directory=True)
        require(DATA.stat().st_mode & 0o077 == 0, 'Private state directory required')
        if action == 'restore':
            restore()
            return
        require(not PENDING.exists(), 'Restore services before continuing')
        controller = Controller(*load_settings())
        if action == 'check':
            controller.check()
            controller.check_space(controller.redis())
            print('Scheduled preflight OK. No cleanup or service stops.')
        elif action == 'run':
            controller.weekly()
        else:
            raise RuntimeError('Expected check, run or restore')


if __name__ == '__main__':
    try:
        main(sys.argv[1])
    except Exception as error:
        print('ERROR:', error, file=sys.stderr)
        sys.exit(1)
