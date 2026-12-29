"""Run the phpBB unit and functional groups on a temporary forum."""
from contextlib import contextmanager
from pathlib import Path
import shutil
import tempfile
import unittest
import xml.etree.ElementTree as ET

from lab import HOST, extension, php, server


@contextmanager
def phpunit_board(root):
    # Keep both the forum's bootstrap and the extension's test files unmodified.
    repo = root / 'unit'
    shutil.copytree(HOST, repo, ignore=shutil.ignore_patterns('vendor', '.git'))
    board = repo / 'phpBB'
    (board / 'vendor').symlink_to(HOST / 'phpBB/vendor')
    target = extension(board, tests=True)
    (target / '.github').mkdir()
    config = '.github/phpunit-sqlite3-github.xml'
    xml = ET.parse(repo / config)
    with server(board) as (base, _):
        values = {'PHPBB_TEST_DBHOST': str(repo / 'tests.sqlite'),
                  'PHPBB_TEST_DBMS': r'phpbb\db\driver\sqlite3', 'PHPBB_FUNCTIONAL_URL': base}
        for key, value in values.items():
            field = xml.find(f"./php/server[@name='{key}']")
            if field is None:
                field = ET.SubElement(xml.find('php'), 'server', name=key)
            field.set('value', value)
        xml.write(target / config)
        args = ['phpBB/vendor/bin/phpunit', '--configuration', target / config,
                '--bootstrap', './tests/bootstrap.php', '--colors=never']
        yield repo, args


class PhpBBTests(unittest.TestCase):
    def test_gallery_suites(self):
        with tempfile.TemporaryDirectory() as work, phpunit_board(Path(work)) as (repo, args):
            for suite, flag in [('unit', '--exclude-group'), ('functional', '--group')]:
                with self.subTest(suite=suite):
                    report = repo / (suite + '.xml')
                    result = php(repo, *args, flag, 'functional,functional1', '--fail-on-risky',
                                 '--fail-on-skipped', '--log-junit', report, check=False, timeout=900)
                    self.assertEqual(result.returncode, 0, result.stdout)
                    cases = ET.parse(report).findall('.//testcase')
                    self.assertTrue(cases, result.stdout)
                    print(f'{suite}: {len(cases)} tests passed', flush=True)
