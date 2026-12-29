"""Cleanup failures after a rejected or committed ACP import."""
import json
import os
import time

import test_import
from lab import image
from web import choices, import_form, queue


class ImportCleanupTest(test_import.ImportBoard):
    # Reuse the disposable board with SQLite's deferred constraints.
    def deny_removal(self, suffix):
        path = self.f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        source = path.read_text()
        path.write_text(source + r"""
            function unlink($path) {
                return str_ends_with($path, '%s') ? false : \unlink($path);
            }
        """ % suffix)
        return path, source

    def test_partial_checkpoint_is_invalidated_when_removal_fails(self):
        path, _ = self.deny_removal('.json')
        path.write_text(path.read_text() + r"""
            function fwrite($fp, $data) { return \fwrite($fp, $data, 1); }
        """)
        self.failed_start()

    def test_rollback_with_read_only_directory_invalidates_checkpoint(self):
        f = self.f
        f.sql('CREATE TABLE permit (id INTEGER PRIMARY KEY)')
        f.sql('CREATE TABLE pending (ref INTEGER REFERENCES permit(id) DEFERRABLE INITIALLY DEFERRED)')
        f.sql('CREATE TRIGGER reject_commit AFTER INSERT ON g_gallery_albums '
              'BEGIN INSERT INTO pending (ref) VALUES (1); END')
        self.revoke_access_after('ROLLBACK')
        self.failed_start()
        self.assertFalse(os.access(f.inbox, os.W_OK))

    def failed_start(self):
        f = self.f
        photo = f.inbox / 'photo.jpg'
        image(photo)
        original = photo.read_bytes()
        doc = f.submit(import_form(f), **{'images[]': [photo.name], 'users_pega': '1', 'submit': 'Submit'})
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertIsNone(test_import.redirect(doc))
        self.assertEqual(photo.read_bytes(), original)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        pending, = f.inbox.glob('*.json')
        self.assertEqual(pending.read_bytes(), b'')
        self.assertIn(pending.name, doc.text_content())

    def revoke_access_after(self, operation):
        # Change only the disposable forum's driver. Let unlink fail on Linux.
        f = self.f
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        src = driver.read_text()
        marker = "return $this->dbo->exec('COMMIT');" if operation == 'COMMIT' else "return @$this->dbo->exec('ROLLBACK');"
        self.assertEqual(src.count(marker), 1)
        guard = "$this->dbo->querySingle('SELECT COUNT(*) FROM g_gallery_images')" if operation == 'COMMIT' else 'true'
        driver.write_text(src.replace(marker, '$ok = ' + marker[7:] + """
            $marker = dirname(__DIR__, 3) . '/make-readonly';
            if (is_file($marker) && """ + guard + """) {
                chmod(file_get_contents($marker), 0555);
                unlink($marker);
            }
            return $ok;
        """))
        self.addCleanup(f.inbox.chmod, f.inbox.stat().st_mode)
        (f.board / 'make-readonly').write_text(str(f.inbox))

    def test_committed_photo_waits_for_cleanup_without_duplicate_credit(self):
        f = self.f
        photo = f.inbox / 'photo.jpg'
        image(photo)
        original = photo.read_bytes()
        link, _ = queue(f, import_form(f), [photo.name])
        queued, _ = queue(f, import_form(f), [photo.name])
        stale = import_form(f)
        self.revoke_access_after('COMMIT')
        doc = f.visit(link)
        self.assertFalse(os.access(f.inbox, os.W_OK))
        self.assertEqual(photo.read_bytes(), original)
        self.assert_counts(1)
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertIn('already imported', doc.text_content())
        self.assertIn(photo.name, doc.text_content())
        token = link.split('import_schema=')[1]
        receipts = "SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"
        self.assertEqual(f.value(receipts), 1)
        f.inbox.chmod(0o755)
        form = import_form(f)
        self.assertNotIn(photo.name, choices(form, 'images'))
        self.assertTrue(form.getroottree().xpath('//a[contains(@href,$token)]', token=token))
        self.assertEqual(queue(f, stale, [photo.name]), (None, False))
        self.assertTrue(f.visit(queued).xpath('//*[contains(@class,"errorbox")]'))
        self.assert_counts(1)
        self.assertTrue(photo.exists())
        self.assertFalse(f.visit(link).xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse(photo.exists())
        self.assertEqual(f.value(receipts), 0)
        self.assert_counts(1)

    def test_cleanup_retry_preserves_replacement_and_checks_stored_copy(self):
        f = self.f
        photo = f.inbox / 'photo.jpg'
        image(photo)
        raw = photo.read_bytes()
        path, source = self.deny_removal('/photo.jpg')
        link, _ = queue(f, import_form(f), [photo.name])
        self.assertIn('already imported', f.visit(link).text_content())
        path.write_text(source)
        stored = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        saved = stored.read_bytes()
        stored.write_bytes(b'changed')
        self.assertTrue(f.visit(link).xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(photo.read_bytes(), raw)
        stored.write_bytes(saved)
        image(photo, 'blue')
        replacement = photo.read_bytes()
        f.visit(link)
        self.assertEqual(photo.read_bytes(), replacement)
        self.assertIn(photo.name, choices(import_form(f), 'images'))
        self.assert_counts(1)

    def test_rejected_copy_can_be_cleaned_without_repeating_the_batch(self):
        f = self.f
        photo = f.inbox / 'broken.png'
        image(photo, size=(1600, 900), fmt='PNG')
        original = photo.read_bytes()[:50]
        photo.write_bytes(original)
        before = set(f.source.iterdir())
        path, source = self.deny_removal('.png')
        link, _ = queue(f, import_form(f), [photo.name])
        doc = f.visit(link)
        orphan, = set(f.source.iterdir()) - before
        self.assertEqual(orphan.read_bytes(), original)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertIn(photo.name, doc.text_content())
        self.assertIn(orphan.name, doc.text_content())
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        # The administrator may need to change permissions before retrying.
        time.sleep(1.05)
        orphan.chmod(0o644)
        path.write_text(source)
        self.assertIn(photo.name, f.visit(link).text_content())
        self.assertEqual(set(f.source.iterdir()), before)
        self.assertEqual(photo.read_bytes(), original)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)

    def test_receipt_alone_keeps_pending_cleanup_after_a_setting_change(self):
        f = self.f
        photo = f.inbox / 'held.jpg'
        image(photo)
        path, source = self.deny_removal('/held.jpg')
        link, _ = queue(f, import_form(f), [photo.name])
        self.assertIn('already imported', f.visit(link).text_content())
        checkpoint, = f.inbox.glob('*.json')
        checkpoint.unlink()
        f.config('allow_jpg', 0)
        self.assertIn('already imported', f.visit(link).text_content())
        self.assertTrue(photo.exists())
        path.write_text(source)
        f.visit(link)
        self.assertFalse(photo.exists())
        self.assert_counts(1)

    def test_cancelled_batch_cannot_run_after_both_invalidations_fail(self):
        f = self.f
        photo = f.inbox / 'retained.jpg'
        image(photo)
        path, source = self.deny_removal('.json')
        path.write_text(path.read_text() + r"""
            function ftruncate($fp, $size) { return false; }
            function fflush($fp) { \fflush($fp); return false; }
        """)
        album = f.album('Existing')
        form = import_form(f)
        doc = f.submit(form, **{'images[]': [photo.name], 'album_id': album, 'submit': 'Submit'})
        pending, = f.inbox.glob('*.json')
        self.assertIn(pending.name, doc.text_content())
        self.assertIsNone(test_import.redirect(doc))
        path.write_text(source)
        doc = f.visit(form.action + '&import_schema=' + pending.stem)
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse(pending.exists())
        self.assertTrue(photo.exists())
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)

    def test_partial_cleanup_only_reserves_the_failed_file_and_resumes_next_group(self):
        f = self.f
        names = ['held.jpg'] + [f'{n}.jpg' for n in range(10)]
        for name in names:
            image(f.inbox / name)
        path, source = self.deny_removal('/held.jpg')
        link, _ = queue(f, import_form(f), names)
        doc = f.visit(link)
        self.assertIsNone(test_import.redirect(doc))
        self.assert_counts(10)
        value = f.value("SELECT config_value FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'")
        self.assertEqual(list(json.loads(value)['originals']), ['held.jpg'])
        image(f.inbox / '0.jpg')
        self.assertIn('0.jpg', choices(import_form(f), 'images'))
        path.write_text(source)
        following = test_import.redirect(f.visit(link))
        self.assertTrue(following)
        self.assert_counts(10)
        f.visit(following)
        self.assert_counts(11)
        self.assertEqual(choices(import_form(f), 'images'), ['0.jpg'])
        self.assertFalse(list(f.inbox.glob('*.json')))
