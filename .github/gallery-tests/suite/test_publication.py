"""Publish pending photos only once and within the current album and member limits."""

from concurrent.futures import ThreadPoolExecutor
import io
import json
from pathlib import Path
import tempfile
import time
import unittest
import zipfile

from lxml import html
from PIL import Image

from lab import Forum, fresh, install, jpeg, php, server
from web import confirm


class PublicationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))

    def setUp(self):
        board = fresh(self.template)
        self.f = f = board.__enter__()
        self.addCleanup(board.__exit__, None, None, None)
        self.album = f.album()
        f.role(self.album)
        f.config('allow_rotate', 1)
        f.config('num_uploads', 2)
        # The first login can load and cache the upload service in the PHP server.
        if self._testMethodName == 'test_missing_upload_file_is_not_published_or_credited':
            self.inject_staged_file_removal()
        f.login()
        self.path = f'app.php/gallery/album/{self.album}/upload'

    def quota(self, album, member):
        f = self.f
        f.sql('UPDATE g_gallery_roles SET i_unlimited=0,i_count=?', member)
        f.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")
        f.config('album_images', album)
        f.purge()

    def edit(self, *names):
        upload = self.f.visit(self.path).get_element_by_id('postform')
        result = self.f.post_upload(upload, [(name + '.jpg', jpeg()) for name in names])
        return html.fromstring(result.read(), base_url=result.geturl()).get_element_by_id('postform')

    def check_totals(self, n):
        f = self.f
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=1'), n)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), n)
        self.assertEqual(f.value('SELECT SUM(user_images) FROM g_gallery_users WHERE user_id=2') or 0, n)
        self.assertEqual(int(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'")), n)

    def test_zero_batch_limit_keeps_album_and_member_quotas(self):
        f = self.f
        f.config('num_uploads', 0)
        f.config('album_images', -1)
        f.purge()
        page = f.visit(self.path)
        limit = int(php(f.board, '-r', "echo ini_get('max_file_uploads');").stdout)
        self.assertIn(f'var limit_fields = {limit};', page.text_content())
        self.assertEqual(f.upload(self.album, 'regular.jpg', jpeg()), (200, None))
        _, rows = f.upload(self.album, 'quick.jpg', jpeg(), quick=True)
        self.assertTrue(rows[0].get('url'))
        self.check_totals(2)
        edit = self.edit('pending')
        for album, member in [(2, 4), (4, 2)]:
            with self.subTest(album=album, member=member):
                self.quota(album, member)
                self.assertFalse(f.visit(self.path).xpath('//form[@id="postform"]'))
                retry = f.submit(edit, submit='Submit')
                self.assertIn('allowed to upload', retry.text_content())
                edit = retry.get_element_by_id('postform')
                self.check_totals(2)
        self.quota(3, 3)
        f.submit(edit, submit='Submit')
        self.check_totals(3)
        # Reusing a stale form leaves no drafts or guest name to display.
        stale = f.submit(edit, submit='Submit')
        self.assertEqual(f.status, 200)
        self.assertFalse(stale.xpath('//input[@name="upload_ids[0]"]'))
        self.check_totals(3)

    def test_quota_retry_preserves_each_rotation_and_caption(self):
        f = self.f
        # A two-colour photo distinguishes left and right even though
        # either quarter-turn has the same width and height.
        source = Image.new('RGB', (480, 320), 'red')
        source.paste('blue', (240, 0, 480, 320))
        data = io.BytesIO()
        source.save(data, 'JPEG')
        upload = f.visit(self.path).get_element_by_id('postform')
        response = f.post_upload(upload, [(name + '.jpg', data.getvalue()) for name in ('first', 'second')])
        form = html.fromstring(response.read(), base_url=response.geturl()).get_element_by_id('postform')
        fields = {'image_name[0]': 'One', 'image_name[1]': 'Two', 'message[0]': 'A',
                  'message[1]': 'B', 'rotate[0]': '90', 'rotate[1]': '270'}
        for album, member in ((1, 2), (0, 2), (2, 0)):
            self.quota(album, member)
            page = f.submit(form, **fields, submit='Submit')
            self.assertEqual(f.status, 200)
            form = page.get_element_by_id('postform')
            self.assertEqual({key: form.fields.get(key) for key in fields}, fields)
            self.check_totals(0)
        self.quota(2, 2)
        f.submit(form, submit='Submit')
        self.check_totals(2)
        for name, path in f.sql('SELECT image_name,image_filename FROM g_gallery_images'):
            with Image.open(f.source / path) as photo:
                self.assertEqual(photo.size, (320, 480))
                top, bottom = photo.getpixel((160, 80)), photo.getpixel((160, 400))
                self.assertEqual((top[2] > top[0], bottom[2] > bottom[0]),
                                 {'One': (True, False), 'Two': (False, True)}[name])

    def test_failed_plain_update_does_not_lose_the_first_credit(self):
        f = self.f
        form = self.edit('first', 'second')
        f.sql("""CREATE TRIGGER refused BEFORE UPDATE OF image_name ON g_gallery_images
                 WHEN OLD.image_name='second' BEGIN SELECT RAISE(ABORT, 'fixture'); END""")
        page = f.submit(form, **{'image_name[0]': 'One', 'image_name[1]': 'Two', 'message[1]': 'B',
                                'rotate[0]': '90', 'rotate[1]': '0', 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        self.assertIn('SQL error', page.text_content())
        self.check_totals(1)
        self.assertEqual(f.sql('SELECT image_status,image_name FROM g_gallery_images ORDER BY image_id').fetchall(),
                         [(1, 'One'), (3, 'second')])
        retry = page.get_element_by_id('postform')
        self.assertNotIn('image_name[1]', retry.fields)
        self.assertEqual((retry.fields.get('image_name[0]'), retry.fields.get('message[0]')), ('Two', 'B'))
        f.sql('DROP TRIGGER refused')
        f.submit(retry, submit='Submit')
        self.check_totals(2)

    def test_mixed_quick_upload_returns_successes_and_errors(self):
        f = self.f
        before = set(f.source.iterdir())
        for n, empty_first in enumerate((True, False), 1):
            with self.subTest(empty_first=empty_first):
                form = f.visit(self.path).get_element_by_id('postform')
                data = jpeg((400 + n, 300))
                parts = [('photo%d.jpg' % n, data), ('empty.jpg', b'')]
                response = json.load(f.post_upload(form, parts[::-1] if empty_first else parts, quick=True))
                saved, = [s for s in response['files'] if s.get('url')]
                self.assertEqual(len([s for s in response['files'] if s.get('error')]), 1)
                self.check_totals(n)
                self.assertFalse(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=3'))
                paths = [f.source / row[0] for row in f.sql('SELECT image_filename FROM g_gallery_images ORDER BY image_id')]
                self.assertEqual(set(f.source.iterdir()) - before, set(paths))
                self.assertEqual(paths[-1].read_bytes(), data)
                self.assertEqual(saved['size'], len(data))
                page = f.visit(saved['url'])
                self.assertEqual(f.status, 200)
                self.assertIn('photo%d' % n, page.text_content())

    def inject_staged_file_removal(self):
        module = self.f.board / 'ext/phpbbgallery/core/upload.php'
        source = module.read_text()
        marker = 'return $this->file_to_database($additional_sql_data);'
        self.assertEqual(source.count(marker), 1)
        module.write_text(source.replace(marker, """
            if (unlink($this->file->get('destination_file'))) {
                file_put_contents('removed-staged-file', $this->file->get('uploadname'));
            }
        """ + marker))

    def test_missing_upload_file_is_not_published_or_credited(self):
        f = self.f
        before = set(f.source.iterdir())
        marker = f.board / 'removed-staged-file'
        self.assertFalse(marker.exists())
        _, response = f.upload(self.album, 'gone.jpg', jpeg(), quick=True)
        self.assertTrue(marker.is_file(), 'The fixture did not remove the staged upload')
        self.assertEqual(marker.read_text(), 'gone.jpg')
        self.assertEqual(len(response), 1)
        self.assertIn('error', response[0])
        self.assertNotIn('url', response[0])
        self.assertIn('gone.jpg', response[0]['error'])
        self.assertFalse(f.value('SELECT COUNT(*) FROM g_gallery_images'))
        self.assertEqual(set(f.source.iterdir()), before)
        self.check_totals(0)

    def test_missing_source_between_steps_cannot_be_published(self):
        f = self.f
        edit = self.edit('missing')
        key, name = f.sql('SELECT image_id,image_filename FROM g_gallery_images').fetchone()
        path = f.source / name
        original = path.read_bytes()
        path.unlink()
        for state in ('missing', 'empty'):
            with self.subTest(state=state):
                if state == 'empty':
                    path.touch()
                page = f.submit(edit, **{'image_name[0]': 'Retry me', 'submit': 'Submit'})
                self.assertEqual(f.status, 200)
                self.assertNotIn('uploaded successfully', page.text_content())
                self.assertIn('Invalid Image', page.text_content())
                self.assertEqual(f.value('SELECT image_status FROM g_gallery_images WHERE image_id=?', key), 3)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_watch WHERE image_id=?', key), 0)
                self.check_totals(0)
                edit = page.get_element_by_id('postform')
                self.assertEqual(edit.fields.get('image_name[0]'), 'Retry me')
        path.write_bytes(original)
        f.submit(edit, submit='Submit')
        self.assertEqual(f.sql('SELECT image_status,image_name FROM g_gallery_images').fetchone(), (1, 'Retry me'))
        self.check_totals(1)

    def test_file_removed_during_publication_rolls_back_credits_and_draft(self):
        f = self.f
        form = self.edit('late')
        name = f.value('SELECT image_filename FROM g_gallery_images')
        photo = f.source / name
        before = photo.read_bytes()
        # The first file check has passed. Remove it when the real UPDATE is executed.
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = '$this->last_query_text = $query;'
        self.assertEqual(source.count(marker), 1)
        driver.write_text(source.replace(marker, marker + """
            if (str_starts_with(ltrim($query), 'UPDATE g_gallery_images') &&
                str_contains($query, 'image_status') && is_file('late-removal')) {
                if (unlink(file_get_contents('late-removal'))) {
                    unlink('late-removal');
                }
            }
        """))
        flag = f.board / 'late-removal'
        flag.write_text(str(photo))
        page = f.submit(form, **{'image_name[0]': 'Retry', 'submit': 'Submit'})
        self.assertFalse(flag.exists() or photo.exists())
        self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 3)
        self.assertIn('Invalid Image', page.text_content())
        self.check_totals(0)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_watch'), 0)
        photo.write_bytes(before)
        f.submit(page.get_element_by_id('postform'), submit='Submit')
        self.check_totals(1)
        self.assertEqual(f.value('SELECT image_name FROM g_gallery_images'), 'Retry')

    def test_removal_at_commit_preserves_bytes_or_withdraws_credit(self):
        f = self.f
        form = self.edit('late')
        photo = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        original = photo.read_bytes()
        files = set(f.source.iterdir())
        # Stop just inside COMMIT after the last in-transaction file check.
        # Python removes the file independently of the PHP web server.
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = "return $this->dbo->exec('COMMIT');"
        self.assertEqual(source.count(marker), 1)
        driver.write_text(source.replace(marker, """
            if (is_file('remove-photo') && $this->dbo->querySingle(
                "SELECT COUNT(*) FROM g_gallery_images WHERE image_name='Ready' AND image_status=1")) {
                touch('at-commit');
                for ($i = 0; $i < 500 && is_file('remove-photo'); $i++) {
                    usleep(10000);
                    clearstatcache();
                }
            }
        """ + marker))
        flag, waiting = f.board / 'remove-photo', f.board / 'at-commit'
        with ThreadPoolExecutor(max_workers=1) as pool:
            for blocked in (True, False):
                flag.touch()
                result = pool.submit(f.submit, form, **{'image_name[0]': 'Ready', 'submit': 'Submit'})
                try:
                    deadline = time.monotonic() + 15
                    while not waiting.exists() and not result.done() and time.monotonic() < deadline:
                        time.sleep(.01)
                    self.assertTrue(waiting.exists())
                    waiting.unlink()
                    photo.unlink()
                    if blocked:
                        # A competing directory prevents exclusive creation on any platform.
                        photo.mkdir()
                finally:
                    flag.unlink()
                page = result.result(timeout=20)
                self.assertEqual(set(f.source.iterdir()), files)
                if blocked:
                    self.assertTrue(photo.is_dir())
                    self.assertNotIn('uploaded successfully', page.text_content())
                    self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 3)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_watch'), 0)
                    self.check_totals(0)
                    photo.rmdir()
                    photo.write_bytes(original)
                    form = page.get_element_by_id('postform')
        self.assertEqual(photo.read_bytes(), original)
        self.check_totals(1)

    def test_missing_source_in_mixed_batch_only_publishes_surviving_photo(self):
        f = self.f
        edit = self.edit('lost', 'ready')
        lost = f.source / f.value("SELECT image_filename FROM g_gallery_images WHERE image_name='lost'")
        lost.unlink()
        page = f.submit(edit, submit='Submit')
        self.assertEqual(f.status, 200)
        self.assertIn('Invalid Image', page.text_content())
        retry = page.get_element_by_id('postform')
        self.assertEqual(retry.fields.get('image_name[0]'), 'lost')
        self.assertNotIn('image_name[1]', retry.fields)
        self.assertEqual(dict(f.sql('SELECT image_name,image_status FROM g_gallery_images')), {'lost': 3, 'ready': 1})
        self.check_totals(1)

    def test_quick_zip_publishes_only_valid_entries_that_fit(self):
        f = self.f
        f.config('allow_zip', 1)
        f.config('num_uploads', 4)
        f.sql("""CREATE TRIGGER refused BEFORE UPDATE OF image_status ON g_gallery_images
                 WHEN OLD.image_name='broken' BEGIN SELECT RAISE(ABORT, 'fixture'); END""")

        def make_zip(parts):
            data = io.BytesIO()
            with zipfile.ZipFile(data, 'w') as archive:
                for name, content in parts:
                    archive.writestr(name, content)
            return data.getvalue()

        def upload(parts):
            _, rows = f.upload(self.album, 'images.zip', make_zip(parts), quick=True)
            self.assertFalse(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=3'))
            return rows

        # Interleave validation and publication failures. Neither directory order
        # nor the time the error was discovered should change the response.
        parts = [('z.jpg', jpeg()), ('broken.jpg', jpeg()), ('a.jpg', jpeg()),
                 ('portrait<b>.jpg', b''), ('invalid:name.jpg', jpeg())]
        for reverse in (False, True):
            with self.subTest(reverse=reverse):
                self.quota(10, 10)
                rows = upload(parts[::-1] if reverse else parts)
                if reverse:
                    rows.reverse()
                self.assertEqual([row.get('name') for row in rows], ['z', None, 'a', None, None])
                self.assertTrue(rows[0].get('url') and rows[2].get('url'))
                self.assertIn('SQL error', rows[1]['error'])
                self.assertIn('portrait&lt;b&gt;.jpg', rows[3]['error'])
                self.assertIn('invalid:name.jpg', rows[4]['error'])
        self.check_totals(4)
        self.quota(5, 10)
        rows = upload([('first.jpg', jpeg()), ('later.jpg', jpeg()), ('last.jpg', jpeg())])
        self.assertEqual([row.get('name') for row in rows], ['first', None])
        self.assertIn('allowed to upload', rows[1]['error'])
        self.check_totals(5)
        self.quota(10, 10)
        rows = upload([('one.jpg', b''), ('two.jpg', b'')])
        self.assertEqual(len(rows), 1)
        self.assertIn('one.jpg', rows[0]['error'])
        self.assertIn('two.jpg', rows[0]['error'])
        self.check_totals(5)

        # The two-step form must reserve the same first entry as quick upload.
        self.quota(6, 10)
        parts = [('zebra.jpg', jpeg((411, 300))), ('middle.jpg', jpeg()), ('ant.jpg', jpeg((433, 300)))]
        form = f.visit(self.path).get_element_by_id('postform')
        response = f.post_upload(form, [('regular.zip', make_zip(parts))])
        page = html.fromstring(response.read(), base_url=response.geturl())
        self.assertIn('allowed to upload', page.text_content())
        edit = page.get_element_by_id('postform')
        self.assertEqual(edit.fields.get('image_name[0]'), 'zebra')
        self.assertNotIn('image_name[1]', edit.fields)
        (image_id, filename), = f.sql('SELECT image_id,image_filename FROM g_gallery_images WHERE image_status=3')
        self.assertEqual((f.source / filename).read_bytes(), parts[0][1])
        f.submit(edit, submit='Submit')
        self.assertEqual(f.value('SELECT image_name FROM g_gallery_images WHERE image_id=?', image_id), 'zebra')
        self.check_totals(6)

    def test_rejected_quick_update_leaves_no_pending_copy(self):
        f = self.f
        before = set(f.source.iterdir())
        f.sql("""CREATE TRIGGER refused BEFORE UPDATE OF image_status ON g_gallery_images
                 BEGIN SELECT RAISE(ABORT, 'fixture'); END""")
        _, rows = f.upload(self.album, 'quick.jpg', jpeg(), quick=True)
        self.assertEqual(len(rows), 1)
        self.assertIn('SQL error', rows[0]['error'])
        self.check_totals(0)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertEqual(set(f.source.iterdir()), before)

    def test_credit_write_failure_rolls_back_the_claim(self):
        f = self.f
        f.sql("INSERT OR REPLACE INTO g_gallery_users (user_id,user_permissions,user_images) VALUES(2,'',0)")
        form = self.edit('photo')
        for existing in (True, False):
            with self.subTest(existing_member=existing):
                if existing:
                    failure = 'UPDATE OF user_images ON g_gallery_users'
                else:
                    # Inserting the first user row must preserve DBAL error handling
                    # for the subsequent write to the global counter.
                    f.sql('DELETE FROM g_gallery_users WHERE user_id=2')
                    failure = "UPDATE OF config_value ON g_config WHEN OLD.config_name='phpbb_gallery_num_images'"
                f.sql(f"CREATE TRIGGER refused BEFORE {failure} BEGIN SELECT RAISE(ABORT, 'fixture'); END")
                doc = f.submit(form, **{'image_name[0]': 'Changed', 'submit': 'Submit'})
                f.sql('DROP TRIGGER refused')
                self.assertEqual(f.status, 200)
                self.assertIn('SQL error', doc.text_content())
                self.check_totals(0)
                self.assertEqual(f.sql('SELECT image_status,image_name FROM g_gallery_images').fetchone(), (3, 'photo'))
                form = doc.get_element_by_id('postform')
        f.submit(form, submit='Submit')
        self.check_totals(1)

    def test_moderation_rechecks_a_reduced_album_limit(self):
        f = self.f
        f.sql('UPDATE g_gallery_roles SET i_approve=0,m_status=1')
        self.quota(2, 3)
        f.submit(self.edit('first', 'second'), submit='Submit')
        ids = f.sql('SELECT image_id FROM g_gallery_images WHERE image_status=0 ORDER BY image_id').fetchall()
        self.assertEqual(len(ids), 2)
        self.quota(1, 3)
        for key, in ids:
            page = confirm(f, f.visit(f'app.php/gallery/moderate/image/{key}/approve'))
            self.assertEqual(f.status, 200)
        self.assertIn('quota', page.text_content())
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=0'), 1)
        self.check_totals(1)

    def race(self, same, album, member, angle='0'):
        f = self.f
        self.quota(album, member)
        first = self.edit('first')
        second = first if same else self.edit('second')
        # Stop one worker after reading the pending batch and before publication.
        # The second PHP process finishes, leaving the first a stale view.
        controller = f.board / 'ext/phpbbgallery/core/controller/upload.php'
        source = controller.read_text()
        marker = '$saved = $this->finish_upload('
        self.assertEqual(source.count(marker), 2)
        controller.write_text(source.replace(marker, """
            if (is_file('pause-publication')) {
                unlink('pause-publication');
                touch('paused');
                for ($i = 0; $i < 700 && !is_file('resume'); $i++) usleep(20000);
            }
        """ + marker))
        with server(f.board) as (base, logs):
            other = Forum(f.board, base, logs)
            self.addCleanup(other.db.close)
            for cookie in f.cookies.cookiejar:
                other.cookies.cookiejar.set_cookie(cookie)
            time.sleep(1.05)
            (f.board / 'pause-publication').touch()
            fields = {**dict(first.form_values()), 'image_name[0]': 'Late', 'rotate[0]': angle, 'submit': 'Submit'}
            with ThreadPoolExecutor(max_workers=1) as pool:
                late = pool.submit(other.visit, self.path, fields)
                try:
                    for _ in range(400):
                        if (f.board / 'paused').exists() or late.done():
                            break
                        time.sleep(.02)
                    self.assertTrue((f.board / 'paused').exists())
                    f.submit(second, **{'image_name[0]': 'Winner', 'submit': 'Submit'})
                    self.assertEqual(f.status, 200)
                finally:
                    (f.board / 'resume').touch()
                doc = late.result()
                self.assertEqual(other.status, 200)
                self.assertNotIn('uploaded successfully', doc.text_content())
                if same:
                    self.assertFalse(doc.xpath('//input[@name="upload_ids[0]"]'))
                else:
                    self.assertEqual(doc.get_element_by_id('postform').fields.get('image_name[0]'), 'Late')
        self.check_totals(1)
        self.assertEqual(f.value('SELECT image_name FROM g_gallery_images WHERE image_status=1'), 'Winner')

    def test_double_submit_counts_once_even_with_spare_capacity(self):
        self.race(True, 5, 5)

    def test_double_submit_with_rotation_cannot_overwrite_the_winner(self):
        before = set(self.f.source.iterdir())
        self.race(True, 5, 5, '90')
        path = self.f.source / self.f.value('SELECT image_filename FROM g_gallery_images')
        self.assertEqual(set(self.f.source.iterdir()) - before, {path})
        with Image.open(path) as photo:
            self.assertEqual(photo.size, (480, 320))

    def test_last_album_slot(self):
        self.race(False, 1, 5)

    def test_last_member_slot_with_rotation(self):
        self.race(False, 5, 1, '90')

    def test_pending_approval_occupies_the_last_album_slot(self):
        f = self.f
        f.sql('UPDATE g_gallery_roles SET i_approve=0')
        self.quota(1, 3)
        stale = f.visit(self.path).get_element_by_id('postform')
        f.submit(self.edit('waiting'), submit='Submit')
        self.assertEqual(f.value('SELECT album_images_real FROM g_gallery_albums'), 1)
        self.check_totals(0)
        before = set(f.source.iterdir())
        for quick in (False, True):
            with self.subTest(quick=quick):
                response = f.post_upload(stale, [('extra.jpg', jpeg())], quick=quick)
                self.assertEqual(response.status, 200)
                notice = json.load(response)['MESSAGE_TEXT'] if quick else html.fromstring(response.read()).text_content()
                self.assertIn('This album has reached the quota', notice)
                self.assertEqual(f.sql('SELECT image_name,image_status FROM g_gallery_images').fetchall(), [('waiting', 0)])
                self.assertEqual(set(f.source.iterdir()), before)
                self.check_totals(0)
