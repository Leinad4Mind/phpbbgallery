"""ACP import regressions. Run python3 -m unittest test_import inside the test container."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import json
import re
import socket
import tempfile
import unittest
from unittest.mock import patch
from urllib.parse import urlsplit

from PIL import Image

import lab
from lab import denied_access, Forum, fresh, image, install, server
from web import choices, colour, import_form, queue


def redirect(doc):
    refresh = doc.xpath('//meta[translate(@http-equiv,"REFSH","refsh")="refresh"]/@content')
    if refresh:
        loc = urlsplit(re.split('url=', refresh[0], flags=re.I)[1].strip())
        return "adm/index.php?" + loc.query


class ImportBoard(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))

        # SQLite foreign keys are per connection. Enable them on these disposable import boards.
        driver = cls.template / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = '$this->dbo->busyTimeout(60000);'
        if source.count(marker) != 1:
            raise RuntimeError('Unexpected phpBB SQLite connection setup')
        driver.write_text(source.replace(marker, marker + "$this->dbo->exec('PRAGMA foreign_keys=ON');"))

    def setUp(self):
        if self._testMethodName == 'test_rejected_png_with_jpeg_extension_leaves_no_files_or_rows':
            self.php_tmp = Path(self.enterContext(tempfile.TemporaryDirectory()))
            self.enterContext(patch.object(lab, 'PHP', [*lab.PHP, '-d', f'sys_temp_dir={self.php_tmp}']))
        board = fresh(self.template, debug=True)
        self.f = board.__enter__()
        self.addCleanup(board.__exit__, None, None, None)
        self.f.role(system=-2)
        self.f.login(acp=True)

    def assert_counts(self, expected):
        f = self.f
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), expected)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), expected)
        self.assertEqual(int(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'")), expected)


class ImportTest(ImportBoard):
    def test_select_independent_files_and_default_author(self):
        f = self.f
        names = ['foo.jpg', 'Foo.jpg', 'férias.jpg', 'Tom & "Jerry".jpg']
        for name, color in zip(names, ['red', 'blue', 'green', 'red']):
            image(f.inbox / name, color, (1500, 800))
        form = import_form(f)
        self.assertCountEqual(choices(form, 'images'), names)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)
        link, _ = queue(f, form, names, username='')
        album, = f.sql('SELECT album_id FROM g_gallery_albums WHERE album_user_id=2 AND parent_id=0').fetchone()
        self.assertEqual(f.value('SELECT personal_album_id FROM g_gallery_users WHERE user_id=2'), album)
        self.assertEqual(int(f.value('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2')), album)
        f.visit(link)
        self.assert_counts(4)
        self.assertEqual(f.sql('SELECT DISTINCT image_album_id FROM g_gallery_images').fetchall(), [(album,)])
        rows = f.sql('SELECT image_filename,filesize_upload,image_user_id FROM g_gallery_images ORDER BY image_id')
        for row, expected in zip(rows, ['red', 'blue', 'green', 'red']):
            path = f.source / row[0]
            self.assertEqual(colour(path), expected)
            self.assertEqual(row[1:], (path.stat().st_size, 2))
            with Image.open(path) as im:
                self.assertEqual(im.size, (1280, 683))
        self.assertFalse(any((f.inbox / name).exists() for name in names))

    def test_unknown_author_does_not_create_personal_album_or_batch(self):
        f = self.f
        image(f.inbox / 'sample.jpg')
        before = set(f.inbox.iterdir())
        link, created = queue(f, import_form(f), ['sample.jpg'], username='No such member')
        self.assertEqual(f.status, 200)
        self.assertIsNone(link)
        self.assertFalse(created)
        self.assertEqual(set(f.inbox.iterdir()), before)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)

    def test_missing_and_rejected_files_across_redirects(self):
        f = self.f
        names = ['wrong.jpg', 'removed.jpg'] + [f'{n}.jpg' for n in range(10)]
        for name in names:
            image(f.inbox / name, fmt='PNG' if name == 'wrong.jpg' else 'JPEG')
        original = (f.inbox / 'wrong.jpg').read_bytes()
        before = set(f.source.iterdir())
        doc = f.submit(import_form(f), **{'images[]': names, 'users_pega': '1',
                       'image_name': 'Photo {NUM}', 'image_num': '7', 'submit': 'Submit'})
        (f.inbox / 'removed.jpg').unlink()
        progress = f.visit(redirect(doc))
        self.assert_counts(8)
        self.assertIn('8 images imported', progress.text_content())
        finish = f.visit(redirect(progress))
        self.assertIsNone(redirect(finish))
        self.assertIn('10 images', finish.text_content())
        self.assertIn('wrong.jpg', finish.text_content())
        self.assertIn('removed.jpg', finish.text_content())
        self.assert_counts(10)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 10)
        titles = [r[0] for r in f.sql('SELECT image_name FROM g_gallery_images ORDER BY image_id')]
        self.assertEqual(titles, [f'Photo {n}' for n in range(7, 17)])
        self.assertEqual((f.inbox / 'wrong.jpg').read_bytes(), original)
        self.assertEqual(len(set(f.source.iterdir()) - before), 10)

    def test_rejected_png_with_jpeg_extension_leaves_no_files_or_rows(self):
        f = self.f
        original = f.inbox / 'sample.jpg'
        image(original, fmt='PNG')
        data = original.read_bytes()
        before = set(f.source.iterdir())
        inbox = set(f.inbox.iterdir())

        def copies():
            # Check temporary files and cached copies on the whole disposable board.
            return {p for p in f.board.rglob('*') if p.is_file() and
                    (p.suffix.lower() in ('.jpg', '.jpeg', '.png', '.tmp', '.part') or
                     (p.stat().st_size == len(data) and p.read_bytes() == data))}

        existing = copies()
        temporary = set(self.php_tmp.rglob('*'))
        link, _ = queue(f, import_form(f), [original.name])
        self.assertTrue(link)
        doc = f.visit(link)
        self.assertIn(original.name, doc.text_content())
        self.assertIn('does not match the mime-type (image/png)', doc.text_content())
        self.assertEqual(original.read_bytes(), data)
        self.assertFalse(copies() - existing)
        self.assertEqual(set(self.php_tmp.rglob('*')), temporary)
        self.assertEqual(set(f.inbox.iterdir()), inbox)
        self.assertEqual(set(f.source.iterdir()), before)
        self.assert_counts(0)

    def test_mismatch_between_two_valid_photos_imports_exactly_two(self):
        f = self.f
        names = ['one.jpg', 'wrong.jpg', 'three.jpg']
        for name in names:
            image(f.inbox / name, fmt='PNG' if name == 'wrong.jpg' else 'JPEG')
        original = (f.inbox / 'wrong.jpg').read_bytes()
        before = set(f.source.iterdir())
        link, _ = queue(f, import_form(f), names)
        self.assertTrue(link)
        doc = f.visit(link)
        self.assertIn('2 images imported.', doc.text_content())
        self.assertIn('wrong.jpg', doc.text_content())
        self.assert_counts(2)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 2)
        saved = list(f.sql('SELECT image_name, image_filename FROM g_gallery_images ORDER BY image_id'))
        self.assertEqual([name for name, _ in saved], ['one', 'three'])
        self.assertEqual(set(f.source.iterdir()) - before, {f.source / file for _, file in saved})
        self.assertEqual((f.inbox / 'wrong.jpg').read_bytes(), original)
        self.assertEqual(list(f.inbox.glob('*.jpg')), [f.inbox / 'wrong.jpg'])

    def test_missing_filename_is_readable_and_escaped(self):
        f = self.f
        name = ' <b>Tom & "Jerry".jpg'
        path = f.inbox / name
        image(path)
        key = name.encode().hex()
        link, _ = queue(f, import_form(f), [key])
        path.unlink()
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        error = doc.xpath('//*[contains(@class,"errorbox")]')[0].text_content()
        self.assertIn('The requested file could not be found', error)
        self.assertIn(name.strip(), error)
        self.assertNotIn(key, error)
        self.assert_counts(0)

    def test_concurrent_requests_for_one_batch(self):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(10)]
        for name in names:
            image(f.inbox / name)
        link, _ = queue(f, import_form(f), names)

        # Pause the first PHP process at the author lookup under the checkpoint
        # lock. Closing the test socket releases the disposable SQLite driver.
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = '$this->last_query_text = $query;'
        self.assertEqual(source.count(marker), 1)
        with socket.socket() as gate:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(10)
            driver.write_text(source.replace(marker, marker + f"""
                if (str_contains($query, 'g_gallery_albums a') && str_contains($query, 'u.user_colour')) {{
                    $gate = stream_socket_client('tcp://127.0.0.1:{gate.getsockname()[1]}');
                    stream_set_timeout($gate, 15);
                    fread($gate, 1);
                    fclose($gate);
                }}"""))
            with server(f.board, debug=True) as (base, logs), ThreadPoolExecutor(max_workers=1) as pool:
                other = Forum(f.board, base, logs)
                self.addCleanup(other.db.close)
                for cookie in f.cookies.cookiejar:
                    other.cookies.cookiejar.set_cookie(cookie)
                first = pool.submit(other.visit, link)
                channel, _ = gate.accept()
                with channel:
                    busy = f.visit(link)
                    self.assertFalse(first.done())
                    self.assert_counts(0)
                completed = first.result()
                self.assertEqual(other.status, 200)
                self.assertFalse(completed.xpath('//*[contains(@class,"errorbox")]'))

        self.assertEqual(f.status, 200)
        self.assertIn('This import batch is already being processed.', busy.text_content())
        self.assertNotIn('could not be found', busy.text_content())
        self.assert_counts(10)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 10)
        self.assertFalse(any((f.inbox / name).exists() for name in names))
        replay = f.visit(link)
        self.assertIn('could not be found', replay.text_content())
        self.assertNotIn('already being processed', replay.text_content())
        self.assert_counts(10)

    def test_same_second_batches_are_independent(self):
        f = self.f
        image(f.inbox / 'one.jpg', 'red')
        image(f.inbox / 'two.jpg', 'blue')
        # Freeze the importer's clock only. The phpBB form token still uses real time.
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        module.write_text(module.read_text() + "\nfunction time() { return 1700000000; }\n")
        first, second = import_form(f), import_form(f)
        one, _ = queue(f, first, ['one.jpg'])
        two, _ = queue(f, second, ['two.jpg'], wait=False)
        self.assertTrue(one and two)
        self.assertNotEqual(one, two)
        starts = [json.loads(path.read_text())['start_time'] for path in f.inbox.glob('*.json')]
        self.assertEqual(starts, [1700000000, 1700000000])
        f.visit(one)
        self.assertEqual(colour(f.source / f.value('SELECT image_filename FROM g_gallery_images')), 'red')
        self.assertTrue((f.inbox / 'two.jpg').exists())
        f.visit(two)
        f.visit(one)
        self.assert_counts(2)

    def test_unavailable_directory_offers_retry_and_preserves_a_pending_batch(self):
        f = self.f
        path = f.inbox / 'queued.jpg'
        image(path)
        original = path.read_bytes()

        def unavailable(doc):
            self.assertEqual(f.status, 200)
            self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
            self.assertIn('Could not read the import directory', doc.text_content())
            self.assertIsNone(redirect(doc))
            self.assertNotIn('FilesystemIterator', doc.text_content())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)

        form = import_form(f)
        with denied_access(f.inbox, read=True):
            # Write access without directory read access must not create an
            # album or a batch from a previously opened form.
            f.inbox.chmod(0o300)
            unavailable(f.submit(form, **{'images[]': [path.name], 'users_pega': '1', 'submit': 'Submit'}))
        self.assertEqual(list(f.inbox.glob('*.json')), [])
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)

        link, _ = queue(f, import_form(f), [path.name])
        checkpoint, = f.inbox.glob('*.json')
        initial = checkpoint.read_bytes()
        offline = f.inbox.with_name('offline')
        f.inbox.rename(offline)
        try:
            with self.subTest(case='missing'):
                unavailable(f.acp('acpimport', 'import_images'))
                self.assertFalse(f.inbox.exists())
        finally:
            offline.rename(f.inbox)
        with self.subTest(case='unreadable'), denied_access(f.inbox, read=True):
            unavailable(f.acp('acpimport', 'import_images'))
        with self.subTest(case='resume'), denied_access(f.inbox, read=True):
            f.inbox.chmod(0o300)
            unavailable(f.visit(link))
        self.assertEqual(checkpoint.read_bytes(), initial)
        self.assertEqual(path.read_bytes(), original)
        f.visit(link)
        self.assert_counts(1)

    def test_unwritable_progress_does_not_start_or_repeat_work(self):
        f = self.f
        names = [f'{n}.jpg' for n in range(11)]
        for name in names:
            image(f.inbox / name)

        def assert_failure(doc):
            self.assertEqual(f.status, 200)
            self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
            self.assertIn('Could not save the import. Check the import directory and try again.', doc.text_content())
            self.assertNotIn('successfully created', doc.text_content())
            self.assertIsNone(redirect(doc))
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)

        with denied_access(f.inbox):
            assert_failure(f.submit(import_form(f), **{'images[]': names, 'users_pega': '1', 'submit': 'Submit'}))
            self.assertEqual(list(f.inbox.glob('*.json')), [])
        # Fail after the directory permission check, in this board's PHP process only.
        module = f.board / 'ext/phpbbgallery/acpimport/acp/main_module.php'
        module.write_text(module.read_text() + r"""
            function fail_checkpoint($stage) {
                if (@file_get_contents('checkpoint-failure') === $stage) {
                    \unlink('checkpoint-failure');
                    return true;
                }
                return false;
            }
            function fopen($path, $mode) {
                if ($mode === 'xb' && str_ends_with($path, '.json') && fail_checkpoint('open')) {
                    return false;
                }
                return \fopen($path, $mode);
            }
            function fwrite($fp, $data) {
                if (str_ends_with(stream_get_meta_data($fp)['uri'], '.json') && fail_checkpoint('short')) {
                    return \fwrite($fp, $data, 1);
                }
                return \fwrite($fp, $data);
            }
            function writing_checkpoint($fp) {
                $info = stream_get_meta_data($fp);
                return str_starts_with($info['mode'], 'x') && str_ends_with($info['uri'], '.json');
            }
            function fflush($fp) {
                return \fflush($fp) && !(writing_checkpoint($fp) && fail_checkpoint('flush'));
            }
            function fclose($fp) {
                $checkpoint = writing_checkpoint($fp);
                return \fclose($fp) && !($checkpoint && fail_checkpoint('close'));
            }
        """)
        fail = f.board / 'adm/checkpoint-failure'
        before = {path: path.read_bytes() for path in f.inbox.iterdir() if path.is_file()}
        owner = f.sql('SELECT personal_album_id FROM g_gallery_users WHERE user_id=2').fetchall()
        profile = f.sql('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2').fetchall()
        count = f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_pegas'")
        failures = ('open', 'short', 'flush', 'close')
        for reason in failures:
            with self.subTest(stage='initial', reason=reason):
                fail.write_text(reason)
                assert_failure(f.submit(import_form(f), **{'images[]': names, 'users_pega': '1', 'submit': 'Submit'}))
                self.assertFalse(fail.exists())
                self.assertEqual({p: p.read_bytes() for p in f.inbox.iterdir() if p.is_file()}, before)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)
                self.assertEqual(f.sql('SELECT personal_album_id FROM g_gallery_users WHERE user_id=2').fetchall(), owner)
                self.assertEqual(f.sql('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2').fetchall(), profile)
                self.assertEqual(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_pegas'"), count)
        # A failed album COMMIT must also discard the completed initial checkpoint.
        f.sql('CREATE TABLE permit (id INTEGER PRIMARY KEY)')
        f.sql('CREATE TABLE pending (ref INTEGER REFERENCES permit(id) DEFERRABLE INITIALLY DEFERRED)')
        f.sql('CREATE TRIGGER reject_commit AFTER INSERT ON g_gallery_albums '
              'BEGIN INSERT INTO pending (ref) VALUES (1); END')
        assert_failure(f.submit(import_form(f), **{'images[]': names, 'users_pega': '1', 'submit': 'Submit'}))
        self.assertEqual({p: p.read_bytes() for p in f.inbox.iterdir() if p.is_file()}, before)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)
        f.sql('DROP TRIGGER reject_commit')
        link, _ = queue(f, import_form(f), names)
        with denied_access(f.inbox):
            assert_failure(f.visit(link))
        before = {path: path.read_bytes() for path in f.inbox.iterdir() if path.is_file()}
        files = set(f.source.iterdir())
        for reason in failures:
            with self.subTest(stage='next', reason=reason):
                fail.write_text(reason)
                assert_failure(f.visit(link))
                self.assertFalse(fail.exists())
                self.assertEqual({p: p.read_bytes() for p in f.inbox.iterdir() if p.is_file()}, before)
                self.assertEqual(set(f.source.iterdir()), files)
                self.assertEqual(f.value("SELECT COUNT(*) FROM g_config_text WHERE config_name LIKE 'phpbbgallery_import_%'"), 0)
        finish = redirect(f.visit(link))
        f.visit(finish)
        self.assert_counts(11)

    def test_failed_commit_keeps_the_same_checkpoint_and_counter_offset(self):
        f = self.f
        names = [f'photo{i}.jpg' for i in range(21)]
        for name in names:
            image(f.inbox / name)
        doc = f.submit(import_form(f), **{'images[]': names, 'users_pega': '1',
                       'image_name': 'Photo {NUM}', 'image_num': '7', 'submit': 'Submit'})
        first = redirect(doc)
        second = redirect(f.visit(first))
        self.assert_counts(10)
        before = {p.name: p.read_bytes() for p in f.inbox.iterdir() if p.is_file()}
        self.assertEqual(len(list(f.inbox.glob('*.json'))), 1)
        saved = set(f.source.iterdir())

        # Deferred constraints allow every INSERT but reject the final COMMIT.
        f.sql('CREATE TABLE permit (id INTEGER PRIMARY KEY)')
        f.sql('CREATE TABLE pending (ref INTEGER REFERENCES permit(id) DEFERRABLE INITIALLY DEFERRED)')
        f.sql('CREATE TRIGGER reject_commit AFTER INSERT ON g_gallery_images '
              'BEGIN INSERT INTO pending (ref) VALUES (1); END')
        doc = f.visit(second)
        self.assertEqual(f.status, 200)
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertIsNone(redirect(doc))
        self.assert_counts(10)
        self.assertEqual(set(f.source.iterdir()), saved)
        self.assertEqual({p.name: p.read_bytes() for p in f.inbox.iterdir() if p.is_file()}, before)

        f.sql('DROP TRIGGER reject_commit')
        third = redirect(f.visit(second))
        self.assertTrue(third)
        self.assert_counts(20)
        f.visit(second)
        self.assert_counts(20)
        f.visit(third)
        self.assert_counts(21)
        titles = [r[0] for r in f.sql('SELECT image_name FROM g_gallery_images ORDER BY image_id')]
        self.assertEqual(titles, [f'Photo {n}' for n in range(7, 28)])
        self.assertEqual(list(f.inbox.glob('*.json')), [])

    def test_failed_insert_rolls_back_the_group_and_can_be_retried(self):
        f = self.f
        # A first upload to a public album creates the owner's counter row
        # inside the batch. Later errors must still roll back the whole group.
        album = f.album()
        original = f.inbox / 'photo.jpg'
        image(original)
        image(f.inbox / 'other.jpg')
        data = original.read_bytes()
        before = set(f.source.iterdir())
        doc = f.submit(import_form(f), **{'images[]': ['other.jpg', original.name], 'album_id': album,
                       'filename': 'filename', 'submit': 'Submit'})
        link = redirect(doc)
        self.assertTrue(link)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_users WHERE user_id=2'), 0)
        f.sql("""CREATE TRIGGER reject_photo BEFORE INSERT ON g_gallery_images
                 WHEN NEW.image_name = 'photo'
                 BEGIN SELECT RAISE(FAIL, 'refuse'); END""")
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertIsNone(redirect(doc))
        self.assertEqual(original.read_bytes(), data)
        self.assertTrue((f.inbox / 'other.jpg').exists())
        self.assertEqual(set(f.source.iterdir()), before)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        f.sql('DROP TRIGGER reject_photo')
        f.sql("""CREATE TRIGGER reject_album BEFORE UPDATE OF album_images ON g_gallery_albums
                 WHEN NEW.album_images > 0 BEGIN SELECT RAISE(FAIL, 'refuse'); END""")
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_users WHERE user_id=2'), 0)
        self.assertEqual(int(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'")), 0)
        self.assertEqual(original.read_bytes(), data)
        self.assertTrue((f.inbox / 'other.jpg').exists())
        self.assertEqual(set(f.source.iterdir()), before)
        f.sql('DROP TRIGGER reject_album')
        f.visit(link)
        self.assert_counts(2)

    def test_bad_pixels_do_not_abort_the_batch(self):
        f = self.f
        image(f.inbox / 'good.jpg')
        damaged = f.inbox / 'damaged.png'
        image(damaged, fmt='PNG', size=(1600, 900))
        # A valid PNG header is enough for getimagesize, but not for resizing.
        bad_data = damaged.read_bytes()[:50]
        damaged.write_bytes(bad_data)
        before = set(f.source.iterdir())
        link, _ = queue(f, import_form(f), ['good.jpg', damaged.name])
        doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertIn(damaged.name, doc.text_content())
        self.assertEqual(damaged.read_bytes(), bad_data)
        self.assertFalse((f.inbox / 'good.jpg').exists())
        self.assertEqual(len(set(f.source.iterdir()) - before), 1)
        self.assert_counts(1)

    def test_unwritable_destination_leaves_original(self):
        f = self.f
        original = f.inbox / 'copy.jpg'
        image(original)
        link, _ = queue(f, import_form(f), [original.name])
        with denied_access(f.source):
            doc = f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertIn(original.name, doc.text_content())
        self.assertTrue(original.is_file())
        self.assert_counts(0)
