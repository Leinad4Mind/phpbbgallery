"""Interrupt real SQLite imports at the transaction and filesystem boundaries."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
from http.client import RemoteDisconnected
import json
from pathlib import Path
import socket
import tempfile
import unittest

from lab import Forum, fresh, image, install, server
from test_import import redirect
from web import import_form, queue


class RecoveryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))
        # Change only the disposable board's DB driver. The first commit with
        # an imported photo succeeds, then the request exits without returning.
        driver = cls.template / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = "return $this->dbo->exec('COMMIT');"
        if source.count(marker) != 1:
            raise RuntimeError('Unexpected phpBB SQLite commit implementation')
        driver.write_text(source.replace(marker, """
            $ok = $this->dbo->exec('COMMIT');
            $stop = dirname(__DIR__, 3) . '/stop-after-commit';
            if ($ok && is_file($stop) && $this->dbo->querySingle('SELECT COUNT(*) FROM g_gallery_images'))
            {
                $signal = file_get_contents($stop);
                unlink($stop);
                if ($signal === 'lost-reply')
                {
                    return false;
                }
                if ($signal === 'exception')
                {
                    throw new \\RuntimeException('Lost the COMMIT reply');
                }
                exit;
            }
            return $ok;
        """))

    def setUp(self):
        self.f = self.enterContext(fresh(self.template, debug=True))
        self.f.role(system=-2)
        self.f.login(acp=True)

    def counts(self, total):
        f = self.f
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), total)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), total)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), total)
        self.assertEqual(int(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'")), total)

    def interrupt(self, names, signal='exit', numbered=False):
        f = self.f
        for name in names:
            image(f.inbox / name)
        if numbered:
            doc = f.submit(import_form(f), **{'images[]': names, 'users_pega': '1',
                           'image_name': 'Photo {NUM}', 'image_num': '7', 'submit': 'Submit'})
            link = redirect(doc)
        else:
            link, _ = queue(f, import_form(f), names)
        progress, = f.inbox.glob('*.json')
        initial = progress.read_bytes()
        stop = f.board / 'stop-after-commit'
        stop.write_text(signal)
        response = f.request(link).read()
        if signal in ('lost-reply', 'exception'):
            self.assertEqual(f.status, 200)
            self.assertIn(b'Reload this page', response)
            self.assertNotIn(b'Could not save the import', response)
        self.assertFalse(stop.exists())
        self.assertEqual(progress.read_bytes(), initial)
        self.assertTrue(all((f.inbox / name).is_file() for name in names))
        self.counts(min(10, len(names)))
        return link

    def test_completed_batch_is_not_inserted_twice(self):
        f = self.f
        link = self.interrupt(['single.jpg'])
        saved = set(f.source.iterdir())
        doc = f.visit(link)
        self.counts(1)
        self.assertEqual(set(f.source.iterdir()), saved)
        self.assertEqual(f.status, 200)
        self.assertIsNone(redirect(doc))
        self.assertFalse(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse((f.inbox / 'single.jpg').exists())
        self.assertEqual(list(f.inbox.glob('*.json')), [])
        self.assertIn('could not be found', f.visit(link).text_content())
        self.counts(1)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_readable_checkpoint_with_committed_photo_can_be_replayed_safely(self):
        f = self.f
        path = f.inbox / 'photo.jpg'
        image(path)
        link, _ = queue(f, import_form(f), [path.name])
        checkpoint, = f.inbox.glob('*.json')
        initial = checkpoint.read_bytes()
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        source = module.read_text()
        # Simulate both failed invalidations on this disposable board only.
        module.write_text(source + """
            function ftruncate($handle, $size) { return false; }
            function unlink($path) {
                return str_ends_with($path, '.json') ? false : \\unlink($path);
            }
        """)
        with server(f.board, debug=True) as (base, logs):
            other = Forum(f.board, base, logs)
            self.addCleanup(other.db.close)
            for cookie in f.cookies.cookiejar:
                other.cookies.cookiejar.set_cookie(cookie)
            other.visit(link)
        self.counts(1)
        self.assertFalse(path.exists())
        self.assertEqual(checkpoint.read_bytes(), initial)
        receipts = "SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"
        self.assertEqual(f.value(receipts), 1)
        saved = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        photo = saved.read_bytes()
        image(path, 'blue')
        replacement = path.read_bytes()
        module.write_text(source)
        f.visit(link)
        self.counts(1)
        self.assertFalse(checkpoint.exists())
        self.assertEqual(f.value(receipts), 0)
        self.assertEqual(path.read_bytes(), replacement)
        self.assertEqual(saved.read_bytes(), photo)
        self.assertIn('could not be found', f.visit(link).text_content())

    def test_resume_uses_existing_next_batch_and_preserves_a_replacement(self):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(11)]
        link = self.interrupt(names, numbered=True)
        pending = set(f.inbox.glob('*.json'))
        self.assertEqual(len(pending), 2)
        replaced = f.inbox / names[0]
        image(replaced, 'blue')
        replacement = replaced.read_bytes()
        second = redirect(f.visit(link))
        self.counts(10)
        self.assertIsNotNone(second)
        remaining, = f.inbox.glob('*.json')
        self.assertIn(remaining, pending)
        self.assertIn(remaining.stem, second)
        self.assertEqual(replaced.read_bytes(), replacement)
        self.assertFalse(any((f.inbox / name).exists() for name in names[1:10]))
        f.visit(second)
        self.counts(11)
        titles = [r[0] for r in f.sql('SELECT image_name FROM g_gallery_images ORDER BY image_id')]
        self.assertEqual(titles, [f'Photo {n}' for n in range(7, 18)])
        self.assertEqual(replaced.read_bytes(), replacement)
        self.assertEqual(list(f.inbox.glob('*.json')), [])
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_lost_commit_reply_preserves_the_saved_photos_and_next_batch(self):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(11)]
        link = self.interrupt(names, signal='lost-reply', numbered=True)
        saved = [f.source / row[0] for row in f.sql('SELECT image_filename FROM g_gallery_images')]
        self.assertTrue(all(path.is_file() for path in saved))
        self.assertEqual(len(list(f.inbox.glob('*.json'))), 2)
        second = redirect(f.visit(link))
        self.counts(10)
        self.assertTrue(second)
        f.visit(second)
        self.counts(11)
        titles = [r[0] for r in f.sql('SELECT image_name FROM g_gallery_images ORDER BY image_id')]
        self.assertEqual(titles, [f'Photo {n}' for n in range(7, 18)])
        self.assertTrue(all(path.is_file() for path in saved))
        self.assertEqual(list(f.inbox.glob('*.json')), [])
        self.assertFalse(any((f.inbox / name).exists() for name in names))

    def test_lost_commit_reply_for_the_last_group(self):
        self.unconfirmed_final_group('lost-reply')

    def test_exception_after_commit_for_the_last_group(self):
        self.unconfirmed_final_group('exception')

    def unconfirmed_final_group(self, signal):
        f = self.f
        link = self.interrupt(['single.jpg'], signal=signal)
        saved = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        self.assertTrue(saved.exists())
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertIsNone(redirect(doc))
        self.assertFalse(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse((f.inbox / 'single.jpg').exists())
        self.assertTrue(saved.exists())
        self.counts(1)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_interruption_after_removing_checkpoint_resumes_next_group(self):
        self.interrupt_cleanup(final=False)

    def test_interruption_after_truncation_reports_total_and_earlier_errors(self):
        self.interrupt_cleanup(final=True)

    def interrupt_cleanup(self, final):
        f = self.f
        names = ['wrong.jpg'] + [f'photo{i}.jpg' for i in range(11)]
        for name in names:
            image(f.inbox / name, fmt='PNG' if name == 'wrong.jpg' else 'JPEG')
        link, _ = queue(f, import_form(f), names)
        if final:
            link = redirect(f.visit(link))
            self.counts(9)
            # Simulate a filesystem where the truncated file cannot be unlinked.
            module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
            module.write_text(module.read_text() + """
                function unlink($path) {
                    return str_ends_with($path, '.json') ? false : \\unlink($path);
                }
            """)
        checkpoint, = f.inbox.glob('*.json')
        key = 'phpbbgallery_import_' + checkpoint.stem
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        marker = '$this->last_query_text = $query;'
        driver.write_text(driver.read_text().replace(marker, marker + """
            $stop = dirname(__DIR__, 3) . '/stop-receipt';
            if (is_file($stop) && str_starts_with($query, 'DELETE FROM g_config_text') &&
                str_contains($query, 'phpbbgallery_import_') && !str_contains($query, 'pending:')) {
                $timeout = file_get_contents($stop) === 'timeout';
                unlink($stop);
                if ($timeout) {
                    register_shutdown_function(static function () use ($stop) {
                        $error = error_get_last();
                        if ($error && str_contains($error['message'], 'Maximum execution time')) {
                            file_put_contents($stop . '.result', 'timed out');
                        }
                    });
                    set_time_limit(1);
                    $deadline = hrtime(true) + 10e9;
                    while (hrtime(true) < $deadline) {}
                }
                exit('Stopped before receipt deletion');
            }
        """))
        (f.board / 'stop-receipt').touch()
        with server(f.board, debug=True) as (base, logs):
            other = Forum(f.board, base, logs)
            self.addCleanup(other.db.close)
            for cookie in f.cookies.cookiejar:
                other.cookies.cookiejar.set_cookie(cookie)
            self.assertIn(b'Stopped before receipt deletion', other.request(link).read()[:100])
        if final:
            self.assertEqual(checkpoint.read_bytes(), b'')
        else:
            self.assertFalse(checkpoint.exists())
        receipt = json.loads(f.value('SELECT config_value FROM g_config_text WHERE config_name=?', key))
        self.counts(11 if final else 9)
        saved = set(f.source.iterdir())
        # A new arrival at a consumed path must not be deleted on recovery.
        replacement = f.inbox / names[1]
        image(replacement, 'blue')
        if not final:
            # Interrupt cleanup a second time, during recovery, this time
            # with a real PHP execution timeout in a disposable process.
            (f.board / 'stop-receipt').write_text('timeout')
            with server(f.board, debug=True) as (base, logs):
                other = Forum(f.board, base, logs)
                self.addCleanup(other.db.close)
                for cookie in f.cookies.cookiejar:
                    other.cookies.cookiejar.set_cookie(cookie)
                other.request(link).read()
            self.assertEqual((f.board / 'stop-receipt.result').read_text(), 'timed out')
            self.assertEqual(json.loads(f.value('SELECT config_value FROM g_config_text WHERE config_name=?', key)), receipt)
            self.assertEqual(set(f.source.iterdir()), saved)
            self.assertTrue(replacement.exists())
            self.counts(9)
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertEqual(set(f.source.iterdir()), saved)
        self.assertTrue(replacement.exists())
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_config_text WHERE config_name=?', key), 0)
        self.assertIn('could not be found', f.visit(link).text_content())
        if not final:
            self.assertIn(receipt['next'], redirect(doc))
            self.assertIn('9 images imported', doc.text_content())
            doc = f.visit(redirect(doc))
        self.assertIsNone(redirect(doc))
        self.assertIn('11 images', doc.text_content())
        self.assertIn('wrong.jpg', doc.text_content())
        self.counts(11)

    def test_unavailable_receipt_rolls_back_before_consuming_files(self):
        f = self.f
        original = f.inbox / 'photo.jpg'
        image(original)
        before = set(f.source.iterdir())
        link, _ = queue(f, import_form(f), [original.name])
        f.sql("""CREATE TRIGGER reject_receipt BEFORE INSERT ON g_config_text
                 WHEN NEW.config_name LIKE 'phpbbgallery_import_%' AND NEW.config_value NOT LIKE 'pending:%'
                 BEGIN SELECT RAISE(FAIL, 'refuse'); END""")
        doc = f.visit(link)
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.counts(0)
        self.assertTrue(original.exists())
        self.assertEqual(set(f.source.iterdir()), before)
        f.sql('DROP TRIGGER reject_receipt')
        f.visit(link)
        self.counts(1)

    def legacy_batch(self, names):
        f = self.f
        for name in names:
            image(f.inbox / name)
        link, _ = queue(f, import_form(f), names)
        progress, = f.inbox.glob('*.json')
        album = f.value('SELECT album_id FROM g_gallery_albums')
        token = hashlib.md5(b'1700000000').hexdigest()
        link = link.replace(progress.stem, token)
        progress.unlink()
        progress = f.inbox / (token + '.php')
        errors = f.inbox / (token + '_errors.php')
        entries = ''.join("\t'" + name.replace("'", '{' + token + '}') + "',\n" for name in names)
        legacy = """<?php

if (!defined('IN_PHPBB'))
{
	exit;
}

$album_id = %d;
$start_time = 1700000000;
$num_offset = 7;
$done_images = 10;
$todo_images = 11;
$image_name = 'Photo {NUM} ';
$filename = false;
$user_data = array(
	'user_id'		=> 2,
	'username'		=> 'admin ',
	'user_colour'	=> '',
);
$images = array(
%s);

?>""" % (album, entries)
        return link, progress, errors, legacy

    def interrupt_legacy_log_cleanup(self):
        f = self.f
        names = [f'old{i}.jpg' for i in range(11)]
        link, progress, errors, legacy = self.legacy_batch(names)
        progress.write_text(legacy)
        errors.write_text('Earlier warning')
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        source = module.read_text()
        # Stop just after the old progress file disappears, before deleting its log.
        module.write_text(source + r"""
            function unlink($path) {
                $ok = \unlink($path);
                if ($ok && basename($path) === '%s') {
                    exit('Checkpoint removed');
                }
                return $ok;
            }
        """ % progress.name)
        with server(f.board, debug=True) as (base, logs):
            other = Forum(f.board, base, logs)
            self.addCleanup(other.db.close)
            for cookie in f.cookies.cookiejar:
                other.cookies.cookiejar.set_cookie(cookie)
            self.assertIn(b'Checkpoint removed', other.request(link).read()[:100])
        module.write_text(source)
        self.assertFalse(progress.exists())
        self.assertTrue(errors.exists())
        self.counts(10)
        return link, errors

    def test_receipt_removes_only_the_interrupted_legacy_log(self):
        f = self.f
        link, errors = self.interrupt_legacy_log_cleanup()
        resumed = redirect(f.visit(link))
        self.assertFalse(errors.exists())
        self.counts(10)
        self.assertIn('Earlier warning', f.visit(resumed).text_content())
        self.counts(11)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_receipt_preserves_a_replaced_legacy_log(self):
        f = self.f
        link, errors = self.interrupt_legacy_log_cleanup()
        errors.write_text('New log')
        resumed = redirect(f.visit(link))
        self.assertEqual(errors.read_text(), 'New log')
        self.assertIn('Earlier warning', f.visit(resumed).text_content())
        self.counts(11)

    def test_receipt_leaves_a_link_to_the_legacy_log_untouched(self):
        f = self.f
        link, errors = self.interrupt_legacy_log_cleanup()
        original = f.board / 'kept-log'
        errors.rename(original)
        errors.symlink_to(original)
        resumed = redirect(f.visit(link))
        self.assertTrue(errors.is_symlink())
        self.assertEqual(original.read_text(), 'Earlier warning')
        self.assertIn('Earlier warning', f.visit(resumed).text_content())
        self.counts(11)

    def test_legacy_copy_error_after_mime_mismatch_reports_only_confirmed_imports(self):
        # The 3.4.3 writer could log both messages for one file, or the copy
        # could have failed on another file. Its random target provides no ID.
        f = self.f
        names = [f'old{i}.jpg' for i in range(11)]
        link, progress, errors, legacy = self.legacy_batch(names)
        progress.write_text(legacy)
        errors.write_text('The file-type of “<strong>bad.jpg</strong>“ does not match the mime-type (image/png).\r\n'
                          'Could not upload attachment to ./../files/phpbbgallery/core/source/' + 'a' * 32 + '.png.')
        notice = 'only images imported since this batch resumed'
        doc = f.visit(link)
        self.assertIn(notice, doc.text_content())
        self.assertIn('10 images imported', doc.text_content())
        self.counts(10)
        doc = f.visit(redirect(doc))
        self.assertIn(notice, doc.text_content())
        self.assertIn('11 images imported.', doc.text_content())
        self.assertIn('bad.jpg', doc.text_content())
        self.assertIn('Could not upload attachment', doc.text_content())
        self.counts(11)
        self.assertEqual(list(f.sql('SELECT image_name,image_time FROM g_gallery_images ORDER BY image_id')),
                         [(f'Photo {n + 7}', 1700000000 + n) for n in range(10, 21)])

    def test_resume_legacy_batch_rejects_trimmed_and_bom_collisions(self):
        # phpBB stripped the BOM and surrounding spaces from the 3.4.3 form values.
        f = self.f
        names = [f'old{i}.jpg' for i in range(11)]
        link, progress, _, legacy = self.legacy_batch(names)
        progress.write_text(legacy)
        plain = f.inbox / names[0]
        original = plain.read_bytes()
        for name in ['old0.jpg ', 'o\ufeffld0.jpg']:
            with self.subTest(variant=name):
                variant = f.inbox / name
                image(variant, 'green')
                replacement = variant.read_bytes()
                doc = f.visit(link)
                self.assertEqual(f.status, 200)
                self.assertIn('Several files in the import folder', doc.text_content())
                self.assertIsNone(redirect(doc))
                self.assertEqual(progress.read_text(), legacy)
                self.assertEqual(plain.read_bytes(), original)
                self.assertEqual(variant.read_bytes(), replacement)
                self.counts(0)
                variant.unlink()

        # Once each legacy label is unique, consume the exact paths, including a final space.
        renamed = plain.rename(f.inbox / 'o\ufeffld0.jpg')
        spaced = (f.inbox / names[1]).rename(f.inbox / (names[1] + ' '))
        second = redirect(f.visit(link))
        self.assertIsNotNone(second)
        self.assertFalse(renamed.exists())
        self.assertFalse(spaced.exists())
        self.counts(10)
        f.visit(second)
        self.counts(11)

    def test_resume_legacy_batch_as_data(self):
        f = self.f
        names = ["Tom's & friends.jpg", 'café.jpg'] + [f'old{i}.jpg' for i in range(9)]
        link, progress, errors, legacy = self.legacy_batch(names)
        errors.write_text('Previous error <sample>\r\nThe file-type of “<strong>bad\nname.jpg</strong>“ does not match the mime-type (image/png).\r\n')
        legacy_name = f.inbox / 'caf\udce9.jpg'
        image(legacy_name)
        # Reject anything outside the 3.4.3 writer's literal format.
        progress.write_text(legacy.replace('$album_id', 'exit; $album_id'))
        self.assertTrue(f.visit(link).xpath('//*[contains(@class,"errorbox")]'))
        self.counts(0)
        self.assertTrue(errors.exists())
        progress.write_text(legacy)
        # Ambiguous labels must not lead to either variant being removed.
        error = f.visit(link).xpath('//*[contains(@class,"errorbox")]')[0].text_content()
        self.assertIn('café.jpg', error)
        self.assertIn('Move', error)
        self.assertIn('reload', error)
        self.counts(0)
        self.assertTrue(legacy_name.exists())
        self.assertTrue((f.inbox / 'café.jpg').exists())
        (f.inbox / 'café.jpg').unlink()
        # Never follow a legacy log symlink, including a dangling one.
        actual = f.board / 'saved-log'
        errors.rename(actual)
        errors.symlink_to(actual)
        self.assertTrue(f.visit(link).xpath('//*[contains(@class,"errorbox")]'))
        self.assertTrue(errors.is_symlink() and actual.exists())
        self.counts(0)
        actual.rename(f.board / 'stored-log')
        self.assertTrue(f.visit(link).xpath('//*[contains(@class,"errorbox")]'))
        self.assertTrue(errors.is_symlink())
        self.counts(0)
        errors.unlink()
        (f.board / 'stored-log').rename(errors)
        second = redirect(f.visit(link))
        self.assertTrue(second)
        self.counts(10)
        self.assertFalse(progress.exists() or errors.exists())
        doc = f.visit(second)
        self.assertIn('Previous error <sample>', doc.text_content())
        self.assertIn('name.jpg</strong>', doc.text_content())
        self.assertIn('19 images', doc.text_content())
        self.assertFalse(legacy_name.exists())
        self.counts(11)
        self.assertEqual([r[0] for r in f.sql('SELECT image_name FROM g_gallery_images ORDER BY image_id')],
                         [f'Photo {n}' for n in range(17, 28)])
        self.assertFalse(list(f.inbox.glob('*.json')))
        self.assertFalse(any((f.inbox / name).exists() for name in names))

    def test_exit_during_transaction_reclaims_staged_files_on_retry(self):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(11)]
        for name in names:
            image(f.inbox / name)
        link, _ = queue(f, import_form(f), names)
        first, = f.inbox.glob('*.json')
        existing = set(f.source.iterdir())
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = '$this->last_query_text = $query;'
        driver.write_text(source.replace(marker, marker + """
            if (str_contains($query, 'gallery_images') && str_starts_with($query, 'INSERT')) {
                posix_kill(getmypid(), 9);
            }
        """))
        # SIGKILL the extra disposable PHP process. Even a shutdown handler
        # cannot run, so SQLite rolls back the transaction on connection loss.
        def interrupted_request():
            with server(f.board, debug=True) as (base, logs):
                other = Forum(f.board, base, logs)
                self.addCleanup(other.db.close)
                for cookie in f.cookies.cookiejar:
                    other.cookies.cookiejar.set_cookie(cookie)
                with self.assertRaises(RemoteDisconnected):
                    other.request(link)

        interrupted_request()
        driver.write_text(source)
        self.counts(0)
        self.assertEqual(len(set(f.source.iterdir()) - existing), 10)
        self.assertEqual(len(list(f.inbox.glob('*.json'))), 2)
        self.assertTrue(first.exists())
        self.assertTrue(all((f.inbox / name).is_file() for name in names))
        # Kill a second worker during recovery itself. The pending marker
        # must still identify the first worker's photos and next checkpoint.
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        code = module.read_text()
        module.write_text(code + """
            function unlink($path) {
                if (str_ends_with($path, '.json')) {
                    posix_kill(getmypid(), 9);
                }
                return \\unlink($path);
            }
        """)
        interrupted_request()
        module.write_text(code)
        self.counts(0)
        self.assertTrue(first.exists())
        second = redirect(f.visit(link))
        self.assertTrue(second)
        f.visit(second)
        self.counts(11)
        self.assertFalse(list(f.inbox.glob('*.json')))
        saved = {f.source / r[0] for r in f.sql('SELECT image_filename FROM g_gallery_images')}
        self.assertEqual(set(f.source.iterdir()) - existing, saved)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_open_handle_after_another_request_consumes_the_file(self):
        self.overlapping_requests('before-lock')

    def test_database_fences_two_writers_when_file_lock_is_ineffective(self):
        self.overlapping_requests('before-transaction')

    def overlapping_requests(self, pause_at):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(11)]
        for name in names:
            image(f.inbox / name)
        link, _ = queue(f, import_form(f), names)
        existing = set(f.source.iterdir())
        # Instrument only this disposable board. Pause the first request with
        # an open handle, or after all ten files are staged without a lock.
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        with socket.socket() as gate:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            wait = f"""
                $gate = stream_socket_client('tcp://127.0.0.1:{gate.getsockname()[1]}');
                stream_set_timeout($gate, 20);
                fread($gate, 1);
                fclose($gate);
            """
            marker = f.board / 'pause-once'
            marker.write_text(pause_at)
            module.write_text(module.read_text() + f"""
                function flock($fp, $op, &$busy) {{
                    $marker = '{marker}';
                    if (is_file($marker)) {{
                        $pause = file_get_contents($marker);
                        unlink($marker);
                        if ($pause === 'before-transaction') {{
                            $GLOBALS['pause_import'] = true;
                            return true;
                        }}
                        {wait}
                    }}
                    return \\flock($fp, $op, $busy);
                }}
            """)
            begin = "return $this->dbo->exec('BEGIN IMMEDIATE');"
            driver.write_text(driver.read_text().replace(begin, f"""
                if (!empty($GLOBALS['pause_import'])) {{
                    unset($GLOBALS['pause_import']);
                    {wait}
                }}
            """ + begin))
            with server(f.board, debug=True) as (base, logs), ThreadPoolExecutor(max_workers=1) as pool:
                other = Forum(f.board, base, logs)
                self.addCleanup(other.db.close)
                for cookie in f.cookies.cookiejar:
                    other.cookies.cookiejar.set_cookie(cookie)
                first = pool.submit(other.visit, link)
                channel, _ = gate.accept()
                with channel:
                    self.counts(0)
                    staged = 10 if pause_at == 'before-transaction' else 0
                    self.assertEqual(len(set(f.source.iterdir()) - existing), staged)
                    second = redirect(f.visit(link))
                    self.assertTrue(second)
                    self.assertFalse(first.done())
                stale = first.result()
                self.assertEqual(other.status, 200)
                self.assertTrue(stale.xpath('//*[contains(@class,"errorbox")]'))
                if pause_at == 'before-lock':
                    self.assertIn('could not be found', stale.text_content())
        self.counts(10)
        self.assertEqual(len(list(f.inbox.glob('*.json'))), 1)
        f.visit(second)
        self.counts(11)
        saved = {f.source / row[0] for row in f.sql('SELECT image_filename FROM g_gallery_images')}
        self.assertEqual(set(f.source.iterdir()) - existing, saved)
        self.assertFalse(list(f.inbox.glob('*.json')))
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)
