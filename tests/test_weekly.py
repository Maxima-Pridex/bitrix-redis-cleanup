"""Offline regression tests. No real service, Redis or Bitrix calls."""
import datetime
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch, Mock
import weekly as w


def result(count=107268, skipped=31, offline=False, invalid=0):
    phases = {}
    for name in (['parents'] if offline else ['legacy', 'children', 'parents']):
        parents = name == 'parents'
        phases[name] = dict(apply=offline or not parents, stop='completed', cursor='0',
                            stats=dict(invalid=invalid, large_skipped=skipped if parents else 0,
                                       absent=count if parents else 0, live=0,
                                       removed=count if offline else 0, members=count))
    return 'BRC_RESULT=' + json.dumps(phases), 3 if skipped and not offline else 0


class Weekly(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        for key, value in dict(DATA=self.root, PENDING=self.root/'pending.json',
                               CRON=self.root/'cron', trusted=Mock(), idle_user=Mock(),
                               remaining=Mock(return_value=10000), execute=Mock(side_effect=self.command),
                               service_state=Mock(side_effect=lambda u: self.states[u])).items():
            self.change(key, value)
        cfg = json.loads((w.BASE / 'maintenance.example.json').read_text())
        self.assertFalse(cfg['enabled'])
        cfg['enabled'] = True
        self.cfg = cfg
        self.states = {u: 'active' for u in cfg['services']}
        self.commands = []
        self.runner = w.Controller(cfg, Mock(pw_dir='/tmp', pw_uid=123))
        self.runner.read_policy = Mock(return_value=cfg.copy())
        self.runner.check = Mock()
        self.runner.redis = Mock(return_value={'total_connections_received': '22', 'used_memory': '10'})
        self.runner.php = Mock(side_effect=[result(1000001), result(999000, offline=True)])
        self.fail = None

    def change(self, key, value):
        p = patch.object(w, key, value)
        if key == 'remaining':
            self.real_remaining = w.remaining
        p.start()
        self.addCleanup(p.stop)

    def command(self, args, *unused, **kw):
        self.commands.append(args)
        if self.fail and self.fail in args:
            raise RuntimeError('simulated failure')
        if args[0] == 'systemctl':
            self.states[args[2]] = 'active' if args[1] == 'start' else 'inactive'
        elif args[0] == 'redis-cli' and '--rdb' in args:
            Path(args[-1]).write_bytes(b'test')
        elif args[0] == 'redis-check-rdb':
            return 'Checksum OK\nRDB looks OK!', 0
        else:
            raise AssertionError(args)
        return '', 0

    def test_december_and_boundary(self):
        for count in (107268, 1000000):
            self.runner.php = Mock(return_value=result(count))
            self.runner.weekly()
            self.assertEqual(self.commands, [])

    def test_disabled(self):
        self.cfg['enabled'] = False
        self.runner.weekly()
        self.assertEqual(self.commands, [])

    def test_partial_or_malformed(self):
        out, code = result(1500000)
        for data in (out.replace('completed', 'time limit'), out + '\n' + out, '',
                     out.replace('"cursor": "0"', '"cursor": "12"'),
                     out.replace('"apply": false', '"apply": true'),
                     result(1500000, invalid=1)[0]):
            with self.assertRaises(RuntimeError):
                w.report(data, code)
        self.assertEqual(w.report(*result(1000001, skipped=0)), 1000001)

    def test_window(self):
        self.assertEqual(self.real_remaining(self.cfg, datetime.datetime(2026, 12, 27, 7)), 10800)
        for day, hour in [(27, 6), (27, 10), (28, 7)]:
            self.assertEqual(self.real_remaining(self.cfg, datetime.datetime(2026,12,day,hour)), 0)
        w.remaining.return_value = 1200
        self.runner.weekly()
        self.assertEqual(self.commands, [])

    def test_cron_conflict(self):
        w.CRON.touch()
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.runner.php.assert_not_called()

    def test_success_and_retention(self):
        inactive = 'nginx.service'
        self.states[inactive] = 'inactive'
        before = self.states.copy()
        for i in range(2):
            (self.root / f'parents-{1000000000000000000+i}.rdb').touch()
        other = self.root/'custom.rdb'
        other.touch()
        self.runner.weekly()
        self.assertEqual(self.states, before)
        self.assertTrue(other.exists())
        self.assertEqual(len(list(self.root.glob('parents-*.rdb'))), 2)
        self.assertFalse(w.PENDING.exists())
        self.assertEqual([a[2] for a in self.commands if a[1]=='start'],
                         [u for u in reversed(self.states) if u != inactive])
        self.assertIn('--maintenance', self.runner.php.call_args.args[0])
        self.assertEqual(self.runner.env['BRC_CONNECTIONS'], '23')

    def test_opt_out_during_scan(self):
        self.runner.read_policy.return_value['enabled'] = False
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.assertEqual(self.commands, [])

    def test_low_disk_space(self):
        self.runner.redis.return_value['used_memory'] = str(10**19)
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.assertEqual(self.commands, [])

    def test_failed_backup(self):
        for fail in ['redis-cli', 'redis-check-rdb']:
            self.fail = fail
            self.runner.php = Mock(return_value=result(1500000))
            with self.assertRaises(RuntimeError):
                self.runner.weekly()
            self.assertEqual(self.runner.php.call_count, 1)
            self.assertFalse(w.PENDING.exists())
            self.assertEqual(set(self.states.values()), {'active'})
            self.assertEqual(list(self.root.glob('*.rdb')), [])

    def test_timeout_and_incomplete(self):
        for failure in (TimeoutError(), ('', 0)):
            self.runner.php = Mock(side_effect=[result(1500000), failure])
            with self.assertRaises((RuntimeError, TimeoutError)):
                self.runner.weekly()
            self.assertEqual(set(self.states.values()), {'active'})

    def test_new_writer(self):
        w.idle_user.side_effect = RuntimeError('still running')
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.assertEqual(self.runner.php.call_count, 1)
        self.assertEqual(set(self.states.values()), {'active'})

    def test_stop_failure(self):
        self.fail = 'stop'
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.assertEqual(self.runner.php.call_count, 1)
        self.assertFalse(w.PENDING.exists())
        self.assertEqual(len(self.commands), 2)

    def test_recovery(self):
        self.fail = 'start'
        with self.assertRaises(RuntimeError):
            self.runner.weekly()
        self.assertTrue(w.PENDING.exists())
        self.fail = None
        w.restore()
        self.assertFalse(w.PENDING.exists())
        self.assertEqual(set(self.states.values()), {'active'})

    def test_options(self):
        w.validate(self.cfg)
        for key, bad in [('threshold', 0), ('threshold', True), ('services', ['redis.service']),
                         ('services', []), ('enabled', 'yes'), ('offline_seconds', -1)]:
            with self.assertRaises(RuntimeError):
                w.validate(dict(self.cfg, **{key: bad}))
