"""Regression checks using the actual upload, edit, UCP and EXIF pages."""

import io
import json
from pathlib import Path
import tempfile
import time
import unittest
import zipfile
from unittest.mock import patch

from lxml import html
from PIL import Image

import lab
from lab import denied_access, fresh, install, jpeg
from web import confirm, new_contest


class GalleryTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))

    def forum(self, contest=False):
        board = fresh(self.template)
        f = board.__enter__()
        self.addCleanup(board.__exit__, None, None, None)
        if contest:
            album = new_contest(f, int(time.time()) + 86400)
        else:
            album = f.album()
            f.role(album)
        return f, album

    def test_edit_validation_and_saved_file(self):
        f, album = self.forum()
        f.config('allow_rotate', 1)
        f.config('max_height', 1024)
        f.login()
        f.upload(album, 'wide.jpg', jpeg((1200, 900)))
        key, filename, title, size = f.sql(
            'SELECT image_id,image_filename,image_name,filesize_upload FROM g_gallery_images').fetchone()
        original = f.source / filename
        data = original.read_bytes()

        def edit(angle, **values):
            page = f.visit(f'app.php/gallery/image/{key}/edit')
            form = next(x for x in page.forms if 'rotate[0]' in x.fields)
            response = f.submit(form, **{'rotate[0]': str(angle), 'submit': 'Submit', **values})
            self.assertEqual(f.status, 200)
            return response

        for angle, values in ((180, {'image_name[0]': ''}), (90, {'image_name[0]': ''}),
                              (90, {}), (45, {'image_name[0]': 'Changed'})):
            with self.subTest(angle=angle, fields=values):
                doc = edit(angle, **values)
                self.assertEqual(data, original.read_bytes())
                self.assertTrue(doc.xpath('//form[@id="postform"]'))
                if values.get('image_name[0]') == '':
                    self.assertIn('You must specify a name', doc.text_content())
                    self.assertNotIn('dimension size is too large', doc.text_content())
                elif angle == 90:
                    self.assertIn('dimension size is too large', doc.text_content())
                if angle == 45:
                    self.assertIn('rotation angle', doc.text_content())
                self.assertEqual(f.sql(
                    'SELECT image_name,filesize_upload FROM g_gallery_images WHERE image_id=?', key
                ).fetchone(), (title, size))
        # A previously accepted photo can also be above the current limits.
        f.config('max_height', 700)
        f.purge()
        message = edit(270).text_content()
        self.assertIn('dimension size is too large', message)
        self.assertIn('Maximum dimensions', message)
        self.assertIn('× 700', message)
        self.assertEqual(data, original.read_bytes())
        f.config('max_height', 1024)
        f.purge()
        edit(180)
        self.assertNotEqual(data, original.read_bytes())
        with Image.open(original) as photo:
            self.assertEqual(photo.size, (1200, 900))
        self.assertEqual(f.value('SELECT filesize_upload FROM g_gallery_images WHERE image_id=?', key),
                         original.stat().st_size)

    def upload_edit_form(self, f, album, photos):
        form = f.visit(f'app.php/gallery/album/{album}/upload').get_element_by_id('postform')
        response = f.post_upload(form, photos)
        doc = html.fromstring(response.read(), base_url=response.geturl())
        edit = doc.get_element_by_id('postform')
        self.assertEqual(edit.fields.get('mode'), 'upload_edit')
        return edit

    def test_failed_rotation_keeps_only_the_failed_upload_pending(self):
        f, album = self.forum()
        f.config('allow_rotate', 1)
        f.config('max_width', 1500)
        f.config('max_height', 1024)
        f.login()
        edit = self.upload_edit_form(f, album, [('wide.jpg', jpeg((1200, 900))), ('small.jpg', jpeg())])
        first = f.value("SELECT image_id FROM g_gallery_images WHERE image_name='wide'")
        original = f.source / f.value('SELECT image_filename FROM g_gallery_images WHERE image_id=?', first)
        data = original.read_bytes()
        row = 'SELECT * FROM g_gallery_images WHERE image_id=?'
        before = f.sql(row, first).fetchone()
        doc = f.submit(edit, **{'rotate[0]': '90', 'image_name[0]': 'New name', 'message[0]': 'New description',
                                'rotate[1]': '90', 'image_name[1]': 'Ready', 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        self.assertIn('dimension size is too large (Maximum dimensions 1500 × 1024)', doc.text_content())
        self.assertEqual(f.sql(row, first).fetchone(), before)
        self.assertEqual(original.read_bytes(), data)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_watch WHERE image_id=?', first), 0)
        saved = f.value("SELECT image_filename FROM g_gallery_images WHERE image_status=1 AND image_name='Ready'")
        with Image.open(f.source / saved) as photo:
            self.assertEqual(photo.size, (320, 480))
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 1)
        retry = doc.get_element_by_id('postform')
        self.assertEqual(retry.fields.get('image_name[0]'), 'New name')
        self.assertEqual(retry.fields.get('message[0]'), 'New description')
        self.assertNotIn('image_name[1]', retry.fields)
        for angle in ('-90', '45'):
            doc = f.submit(retry, **{'rotate[0]': angle, 'submit': 'Submit'})
            self.assertIn('rotation angle', doc.text_content())
            self.assertEqual(f.sql(row, first).fetchone(), before)
            self.assertEqual(original.read_bytes(), data)
            retry = doc.get_element_by_id('postform')
        f.config('max_filesize', 1)
        f.purge()
        doc = f.submit(retry, **{'rotate[0]': '180', 'submit': 'Submit'})
        self.assertIn('uploaded file is too large', doc.text_content())
        self.assertEqual(f.sql(row, first).fetchone(), before)
        self.assertEqual(original.read_bytes(), data)
        retry = doc.get_element_by_id('postform')
        f.config('max_filesize', 1048576)
        f.purge()
        f.submit(retry, **{'rotate[0]': '180', 'submit': 'Submit'})
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=1'), 2)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 2)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 2)
        self.assertEqual(f.value('SELECT image_name FROM g_gallery_images WHERE image_id=?', first), 'New name')
        self.assertNotEqual(original.read_bytes(), data)

    def test_rotation_unavailable_does_not_publish_upload(self):
        with patch.object(lab, 'PHP', [*lab.PHP, '-d', 'disable_functions=imagerotate']):
            f, album = self.forum()
        f.config('allow_rotate', 1)
        f.login()
        edit = self.upload_edit_form(f, album, [('photo.jpg', jpeg())])
        self.assertNotIn('rotate[0]', edit.fields)
        before = f.sql('SELECT * FROM g_gallery_images').fetchone()
        doc = f.submit(edit, **{'rotate[0]': '90', 'image_name[0]': 'Changed', 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        self.assertIn('rotation is unavailable', doc.text_content())
        self.assertEqual(f.sql('SELECT * FROM g_gallery_images').fetchone(), before)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 0)
        f.submit(doc.get_element_by_id('postform'), submit='Submit')
        self.assertEqual(f.sql('SELECT image_status,image_name FROM g_gallery_images').fetchone(), (1, 'Changed'))

    def test_guest_name_survives_upload_and_retry(self):
        f, album = self.forum()
        f.sql('UPDATE g_gallery_permissions SET perm_group_id=1')
        f.config('captcha_upload', 0)
        f.purge()
        author = 'Blue Moon'
        form = f.visit(f'app.php/gallery/album/{album}/upload').get_element_by_id('postform')
        form.fields['username'] = author
        response = f.post_upload(form, [('guest.jpg', jpeg())])
        edit = html.fromstring(response.read(), base_url=response.geturl()).get_element_by_id('postform')
        self.assertEqual(edit.fields['username'], author)
        self.assertTrue(edit.xpath('.//input[@name="username" and @readonly]'))
        f.config('album_images', 0)
        f.purge()
        retry = f.submit(edit, username='Other', submit='Submit').get_element_by_id('postform')
        self.assertEqual(retry.fields['username'], author)
        query = 'SELECT image_status,image_user_id,image_username FROM g_gallery_images'
        self.assertEqual(f.sql(query).fetchall(), [(3, 1, author)])
        f.config('album_images', 1)
        f.purge()
        f.submit(retry, submit='Submit')
        self.assertEqual(f.sql(query).fetchall(), [(1, 1, author)])

    def test_quota_changed_before_final_submission_preserves_each_caption(self):
        f, album = self.forum()
        f.config('num_uploads', 2)
        f.login()
        photos = [('first.jpg', jpeg()), ('second.jpg', jpeg())]
        edit = self.upload_edit_form(f, album, photos)
        original = f.sql('SELECT * FROM g_gallery_images ORDER BY image_id').fetchall()
        before = set(f.source.iterdir())
        for member_limit, album_limit in ((1, 10), (10, 1)):
            with self.subTest(member_limit=member_limit, album_limit=album_limit):
                f.sql('UPDATE g_gallery_roles SET i_unlimited=0,i_count=?', member_limit)
                f.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")
                f.config('album_images', album_limit)
                f.purge()
                doc = f.submit(edit, **{'image_name[0]': 'One', 'image_name[1]': 'Two',
                                        'message[0]': 'D1', 'message[1]': 'D2', 'submit': 'Submit'})
                self.assertEqual(f.status, 200)
                self.assertIn('allowed to upload', doc.text_content())
                form = doc.get_element_by_id('postform')
                self.assertEqual([(form.fields.get(f'image_name[{i}]'), form.fields.get(f'message[{i}]'))
                                  for i in (0, 1)], [('One', 'D1'), ('Two', 'D2')])
                quick = f.visit(f'app.php/gallery/album/{album}/upload').get_element_by_id('postform')
                result = json.load(f.post_upload(quick, photos, quick=True))
                self.assertIn('allowed to upload', result['files'][0]['error'])
                self.assertEqual(f.sql('SELECT * FROM g_gallery_images ORDER BY image_id').fetchall(), original)
                self.assertEqual(set(f.source.iterdir()), before)
                self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 0)
                edit = form
        f.config('album_images', 2)
        f.purge()
        f.submit(edit, submit='Submit')
        self.assertEqual(f.sql('SELECT image_name,image_status FROM g_gallery_images ORDER BY image_id').fetchall(),
                         [('One', 1), ('Two', 1)])
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 2)
        # Older templates can send empty inputs alongside the one remaining selection.
        f.config('album_images', 3)
        f.purge()
        quick = f.visit(f'app.php/gallery/album/{album}/upload').get_element_by_id('postform')
        result = json.load(f.post_upload(quick, [('', b''), ('last.jpg', jpeg())], quick=True))
        self.assertEqual(len(result['files']), 1)
        self.assertTrue(result['files'][0].get('url'))
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 3)
        # The stale form is still valid, but the last slot is now occupied.
        before = set(f.source.iterdir())
        for album_limit, expected in ((3, 'This album has reached the quota'),
                                      (4, 'You are not allowed to upload more than')):
            with self.subTest(album_limit=album_limit):
                f.config('album_images', album_limit)
                f.sql('UPDATE g_gallery_roles SET i_count=3')
                f.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")
                f.purge()
                response = f.post_upload(quick, [('extra.jpg', jpeg())], quick=True)
                self.assertEqual(response.status, 200)
                notice = json.load(response)
                self.assertIn(expected, notice['MESSAGE_TEXT'])
                self.assertNotIn('files', notice)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 3)
                self.assertEqual(set(f.source.iterdir()), before)

    def test_rotation_database_failure_preserves_file_and_cached_preview(self):
        for pending in (False, True):
            with self.subTest(pending=pending):
                f, album = self.forum()
                f.config('allow_rotate', 1)
                f.login()
                if pending:
                    form = self.upload_edit_form(f, album, [('photo.jpg', jpeg())])
                    key = f.value('SELECT image_id FROM g_gallery_images')
                else:
                    f.upload(album, 'photo.jpg', jpeg())
                    key = f.value('SELECT image_id FROM g_gallery_images')
                    form = f.visit(f'app.php/gallery/image/{key}/edit').get_element_by_id('postform')
                self.check_failed_rotation_and_retry(f, key, form, '90')

    def check_failed_rotation_and_retry(self, f, key, form, angle):
        row = f.sql('SELECT * FROM g_gallery_images WHERE image_id=?', key).fetchone()
        path = f.source / f.value('SELECT image_filename FROM g_gallery_images WHERE image_id=?', key)
        with Image.open(path) as original:
            width, height = original.size
        cache = f.source.parent / 'medium' / path.name
        cache.write_bytes(b'old preview')
        data = path.read_bytes()
        before = set(f.source.iterdir())
        f.sql("""CREATE TRIGGER refused BEFORE UPDATE OF image_name ON g_gallery_images
                 BEGIN SELECT RAISE(ABORT, 'fixture'); END""")
        doc = f.submit(form, **{'rotate[0]': angle, 'image_name[0]': 'Edited', 'submit': 'Submit'})
        self.assertEqual(f.sql('SELECT * FROM g_gallery_images WHERE image_id=?', key).fetchone(), row)
        self.assertEqual(path.read_bytes(), data)
        self.assertEqual(set(f.source.iterdir()), before)
        self.assertEqual(cache.read_bytes(), b'old preview')
        self.assertEqual(f.status, 200)
        self.assertIn('SQL error', doc.text_content())
        f.sql('DROP TRIGGER refused')
        retry = doc.get_element_by_id('postform')
        f.submit(retry, **{'rotate[0]': angle, 'submit': 'Submit'})
        self.assertEqual(f.sql('SELECT image_name,image_status FROM g_gallery_images WHERE image_id=?', key).fetchone(),
                         ('Edited', 1))
        self.assertFalse(cache.exists())
        with Image.open(path) as result:
            self.assertEqual(result.size, (height, width))

    def test_rotation_handles_commit_failure_and_lost_reply(self):
        f, album = self.forum()
        # Extensions can add nullable metadata through the upload event. A lost
        # COMMIT response must not restore the old bytes for a committed NULL.
        f.sql("ALTER TABLE g_gallery_images ADD COLUMN optional_caption TEXT DEFAULT 'before'")
        listener = f.board / 'ext/phpbbgallery/exif/event/exif_listener.php'
        code = listener.read_text()
        hook = 'public function upload_update_image_before($event)\n\t{'
        self.assertEqual(code.count(hook), 1)
        listener.write_text(code.replace(hook, hook + """
            $event['additional_sql_data'] = array_merge($event['additional_sql_data'], ['optional_caption' => null]);
        """))
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        setup = '$this->dbo->busyTimeout(60000);'
        commit = "return $this->dbo->exec('COMMIT');"
        self.assertEqual(source.count(setup), 1)
        self.assertEqual(source.count(commit), 1)
        source = source.replace(setup, setup + "$this->dbo->exec('PRAGMA foreign_keys=ON');")
        driver.write_text(source.replace(commit, """
            $ok = $this->dbo->exec('COMMIT');
            $marker = dirname(__DIR__, 3) . '/lose-rotation-reply';
            if ($ok && is_file($marker) && $this->dbo->querySingle("SELECT count(*) FROM g_gallery_images WHERE image_name='Edited'"))
            {
                unlink($marker);
                return false;
            }
            return $ok;
        """))
        f.config('allow_rotate', 1)
        f.login()
        form = self.upload_edit_form(f, album, [('photo.jpg', jpeg())])
        row = f.sql('SELECT * FROM g_gallery_images').fetchone()
        path = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        self.assertEqual(f.value('SELECT optional_caption FROM g_gallery_images'), 'before')
        path.chmod(0o640)
        data = path.read_bytes()
        files = set(f.source.iterdir())
        # This allows the real UPDATE, then rejects the COMMIT.
        f.sql('CREATE TABLE permit (id INTEGER PRIMARY KEY)')
        f.sql('CREATE TABLE pending (ref INTEGER REFERENCES permit(id) DEFERRABLE INITIALLY DEFERRED)')
        f.sql('CREATE TRIGGER refused AFTER UPDATE OF image_name ON g_gallery_images '
              'BEGIN INSERT INTO pending (ref) VALUES (1); END')
        doc = f.submit(form, **{'rotate[0]': '90', 'image_name[0]': 'Edited', 'submit': 'Submit'})
        self.assertIn('SQL error', doc.text_content())
        self.assertEqual(f.sql('SELECT * FROM g_gallery_images').fetchone(), row)
        self.assertEqual(set(f.source.iterdir()), files)
        self.assertEqual(path.read_bytes(), data)
        self.assertEqual(path.stat().st_mode & 0o777, 0o640)
        f.sql('DROP TRIGGER refused')
        marker = f.board / 'lose-rotation-reply'
        marker.touch()
        retry = doc.get_element_by_id('postform')
        f.submit(retry, **{'rotate[0]': '90', 'submit': 'Submit'})
        self.assertIsNone(f.value('SELECT optional_caption FROM g_gallery_images'))
        self.assertFalse(marker.exists())
        self.assertEqual(f.sql('SELECT image_name,image_status FROM g_gallery_images').fetchone(), ('Edited', 1))
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 1)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 1)
        with Image.open(path) as result:
            self.assertEqual(result.size, (320, 480))
        self.assertEqual(set(f.source.iterdir()), files)
        # Check the real recovery predicate against this committed row. An
        # empty description, a missing column and SQL NULL are distinct.
        result = lab.php(f.board, '-r', """
            define('IN_PHPBB', true);
            $phpbb_root_path = './';
            $phpEx = 'php';
            require 'common.php';
            $service = $phpbb_container->get('phpbbgallery.core.file.tool');
            $matches = new ReflectionMethod($service, 'rotation_matches');
            $matches->setAccessible(true);
            $where = 'image_id = ' . (int) $argv[1];
            foreach ([['optional_caption', null], ['optional_caption', ''], ['image_desc', null],
                      ['image_desc', ''], ['absent', null], ['absent', '']] as $test) {
                $out[] = $matches->invoke($service, $db, 'g_gallery_images', $where, [$test[0] => $test[1]]);
            }
            echo json_encode($out);
        """, str(f.value('SELECT image_id FROM g_gallery_images')))
        self.assertEqual(json.loads(result.stdout), [True, False, False, True, False, False])

    def test_rotation_of_png_gif_and_webp(self):
        f, album = self.forum()
        f.config('allow_rotate', 1)
        f.login()
        for fmt in ('PNG', 'GIF', 'WEBP'):
            with self.subTest(fmt=fmt):
                key, path = f.photo(album, fmt)
                target = path.with_suffix('.' + fmt.lower())
                path.unlink()
                Image.new('RGB', (110, 75), 'red').save(target, fmt)
                f.sql('UPDATE g_gallery_images SET image_filename=? WHERE image_id=?', target.name, key)
                form = f.visit(f'app.php/gallery/image/{key}/edit').get_element_by_id('postform')
                self.check_failed_rotation_and_retry(f, key, form, '270')
                self.assertEqual(f.status, 200)
                with Image.open(target) as saved:
                    self.assertEqual((saved.format, saved.size), (fmt, (75, 110)))
                self.assertEqual(f.value('SELECT filesize_upload FROM g_gallery_images WHERE image_id=?', key),
                                 target.stat().st_size)

    def test_imagerotate_returning_false_keeps_photo_pending(self):
        f, album = self.forum()
        # Simulate the GD error in this board only. The PHP function remains available.
        source = f.board / 'ext/phpbbgallery/core/file/file.php'
        source.write_text(source.read_text() + "\nfunction imagerotate($im, $angle, $bg) { return false; }\n")
        f.config('allow_rotate', 1)
        f.login()
        form = self.upload_edit_form(f, album, [('photo.jpg', jpeg())])
        self.assertIn('rotate[0]', form.fields)
        before = f.sql('SELECT * FROM g_gallery_images').fetchone()
        path = f.source / f.value('SELECT image_filename FROM g_gallery_images')
        data = path.read_bytes()
        doc = f.submit(form, **{'rotate[0]': '90', 'image_name[0]': 'New', 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        self.assertIn('rotation is unavailable', doc.text_content())
        self.assertEqual(f.sql('SELECT * FROM g_gallery_images').fetchone(), before)
        self.assertEqual(path.read_bytes(), data)

    def test_failed_write_preserves_the_original_and_title(self):
        f, album = self.forum()
        f.config('allow_rotate', 1)
        key, path = f.photo(album, 'Original')
        original = path.read_bytes()
        files = set(f.source.iterdir())
        f.login()
        form = f.visit(f'app.php/gallery/image/{key}/edit').get_element_by_id('postform')
        with denied_access(f.source):
            doc = f.submit(form, **{'rotate[0]': '180', 'image_name[0]': 'Changed', 'submit': 'Submit'})
            self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT image_name FROM g_gallery_images WHERE image_id=?', key), 'Original')
        self.assertEqual(original, path.read_bytes())
        self.assertEqual(files, set(f.source.iterdir()))
        self.assertIn('write access', doc.text_content())

    def test_resize_failure_identifies_the_file_and_leaves_no_record(self):
        f, album = self.forum()
        # Install the failure before the first HTTP request can load this class.
        f.config('allow_resize', 1)
        f.config('max_width', 1024)
        module = f.board / 'ext/phpbbgallery/core/file/file.php'
        source = module.read_text()
        marker = '$this->resized = true;'
        self.assertEqual(source.count(marker), 1)
        module.write_text(source.replace(marker, "touch('resize-attempted'); $this->resized = false;"))
        f.login()
        before = set(f.source.iterdir())
        _, files = f.upload(album, 'wide.jpg', jpeg((1500, 800)), quick=True)
        self.assertTrue((f.board / 'resize-attempted').is_file())
        self.assertEqual(len(files), 1)
        self.assertIn('wide.jpg', files[0]['error'])
        self.assertEqual(set(f.source.iterdir()), before)
        self.assertFalse(f.value('SELECT COUNT(*) FROM g_gallery_images'))

    def test_resize_narrow_photo(self):
        f, album = self.forum()
        f.login()
        _, files = f.upload(album, 'narrow.jpg', jpeg((1, 3200)), quick=True)
        self.assertEqual(len(files), 1)
        name = f.value('SELECT image_filename FROM g_gallery_images')
        with Image.open(f.source / name) as saved:
            self.assertEqual(saved.size, (1, 1024))

    def test_quick_upload_preference_and_resized_bytes(self):
        f, album = self.forum()
        f.config('allow_comments', 1)
        f.config('comment_user_control', 1)
        f.login()
        page = f.visit('ucp.php?i=-phpbbgallery-core-ucp-settings_module&mode=manage')
        f.submit(next(x for x in page.forms if 'allow_comments' in x.fields), allow_comments='0', submit='Submit')
        initial, files = f.upload(album, 'quick.jpg', jpeg((1550, 850)), quick=True)
        self.assertEqual(f.value('SELECT count(*) FROM g_gallery_images'), 1)
        name, size, allowed = f.sql(
            'SELECT image_filename,filesize_upload,image_allow_comments FROM g_gallery_images').fetchone()
        with self.subTest('response'):
            self.assertEqual(len(files), 1)
            self.assertTrue(files[0].get('url'))
        with self.subTest('default'):
            self.assertFalse(initial)
            self.assertEqual(allowed, 0)
        with self.subTest('resize'):
            with Image.open(f.source / name) as resized:
                self.assertEqual(resized.size[0], 1280)
            self.assertEqual(size, (f.source / name).stat().st_size)
        f.upload(album, 'normal.jpg', jpeg())
        self.assertEqual(f.value('SELECT count(*) FROM g_gallery_images WHERE image_allow_comments=0'), 2)

    def test_individual_comment_checkbox_overrides_the_member_default(self):
        f, album = self.forum()
        f.config('allow_comments', 1)
        f.config('comment_user_control', 1)
        f.login()
        for choice in (False, True):
            with self.subTest(allow=choice):
                f.sql('UPDATE g_gallery_users SET user_allow_comments=? WHERE user_id=2', int(not choice))
                form = f.visit(f'app.php/gallery/album/{album}/upload').get_element_by_id('postform')
                checkbox = form.inputs['allow_comments']
                self.assertEqual(checkbox.checked, not choice)
                checkbox.checked = choice
                response = f.post_upload(form, [('choice.jpg', jpeg())])
                edit = html.fromstring(response.read(), base_url=response.geturl()).get_element_by_id('postform')
                f.submit(edit, submit='Submit')
                self.assertEqual(f.sql('SELECT image_status,image_allow_comments FROM g_gallery_images '
                                       'ORDER BY image_id DESC LIMIT 1').fetchone(), (1, int(choice)))
                self.assertEqual(f.value('SELECT user_allow_comments FROM g_gallery_users WHERE user_id=2'),
                                 int(not choice))

    def test_comments_after_global_switch_is_reenabled(self):
        f, album = self.forum()
        f.sql('UPDATE g_gallery_roles SET c_post=1')
        f.config('allow_comments', 0)
        f.config('comment_user_control', 1)
        f.login()
        for quick in (False, True):
            f.upload(album, 'default.jpg', jpeg(), quick=quick)
        f.sql('UPDATE g_gallery_users SET user_allow_comments=0 WHERE user_id=2')
        for quick in (False, True):
            f.upload(album, 'optout.jpg', jpeg(), quick=quick)
        keys = [r[0] for r in f.sql('SELECT image_id FROM g_gallery_images ORDER BY image_id')]
        self.assertEqual(len(keys), 4)

        def forms():
            return [bool(f.visit(f'app.php/gallery/image/{key}').xpath('//form[@id="qr_postform"]')) for key in keys]

        self.assertEqual(forms(), [False] * 4)
        f.config('allow_comments', 1)
        f.purge()
        self.assertEqual(forms(), [True, True, False, False])

    def test_stats_repair_incorrect_nonzero_size(self):
        f, album = self.forum()
        key, path = f.photo(album)
        f.sql('UPDATE g_gallery_images SET filesize_upload=17 WHERE image_id=?', key)
        f.login(acp=True)
        form = f.acp('core', 'overview').get_element_by_id('action_stats_form')
        doc = f.submit(form, action_stats='Run')
        if doc.xpath('//input[@name="confirm"]'):
            confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT filesize_upload FROM g_gallery_images WHERE image_id=?', key),
                         path.stat().st_size)

    def test_upload_window(self):
        f, album = self.forum(contest=True)
        f.config('allow_zip', 1)
        f.login()
        route = f'app.php/gallery/album/{album}/upload'

        def start(offset):
            f.sql('UPDATE g_gallery_contests SET contest_start=?', int(time.time()) + offset)
            f.purge()

        # Keep an actual upload form and its valid token when the dates change.
        start(-60)
        form = f.visit(route).get_element_by_id('postform')
        before = set(f.source.rglob('*'))
        archive = io.BytesIO()
        with zipfile.ZipFile(archive, 'w') as bundle:
            bundle.writestr('valid.jpg', jpeg())
            bundle.writestr('empty.jpg', b'')
        # Before the start, during voting and after the contest ends.
        for offset in (86400, -90000, -200000):
            start(offset)
            self.assertFalse(f.visit(route).xpath('//form[@id="postform"]'))
            for quick, name, data in [(False, 'outside.jpg', jpeg()), (True, 'empty.jpg', b''),
                                      (True, 'outside.jpg', jpeg()), (True, 'mixed.zip', archive.getvalue())]:
                with self.subTest(offset=offset, quick=quick, name=name):
                    response = f.post_upload(form, [(name, data)], quick)
                    # phpBB returns the denial page (or JSON notice) with HTTP 200.
                    self.assertEqual(response.status, 200)
                    self.assertEqual(response.geturl(), form.action)
                    if quick:
                        self.assertEqual(json.load(response)['MESSAGE_TEXT'], 'You are not authorised to access this area.')
                    else:
                        doc = html.fromstring(response.read())
                        self.assertIn('You are not authorised to access this area.', doc.text_content())
                        self.assertFalse(doc.xpath('//form[@id="postform"]'))
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
                    self.assertEqual(set(f.source.rglob('*')), before)
        start(-60)
        response = f.post_upload(form, [('open.jpg', jpeg())], quick=True)
        self.assertTrue(json.load(response)['files'][0].get('url'))
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=1'), 1)
        self.assertEqual(f.upload(album, 'regular.jpg', jpeg()), (200, None))
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_status=1 AND image_contest=1'), 2)
        self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums WHERE album_id=?', album), 2)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 2)

    def test_empty_zip_reports_the_archive_and_preserves_existing_files(self):
        f, album = self.forum()
        f.config('allow_zip', 1)
        f.login()
        before = set(f.source.iterdir()), set(f.inbox.iterdir())
        for entry in ('', 'folder/', 'notes.txt'):
            with self.subTest(entry=entry):
                data = io.BytesIO()
                with zipfile.ZipFile(data, 'w') as archive:
                    if entry:
                        archive.writestr(entry, b'')
                _, rows = f.upload(album, 'empty.zip', data.getvalue(), quick=True)
                self.assertEqual(f.status, 200)
                self.assertEqual(len(rows), 1)
                self.assertIn('empty.zip', rows[0]['error'])
                self.assertIn('No images found.', rows[0]['error'])
                self.assertEqual((set(f.source.iterdir()), set(f.inbox.iterdir())), before)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
                self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 0)

    def test_subscription_labels_preserve_quotes_and_entities(self):
        f, album = self.forum()
        key, _ = f.photo(album)
        f.sql('INSERT INTO g_gallery_watch (album_id,user_id) VALUES(?,2)', album)
        f.sql('INSERT INTO g_gallery_watch (image_id,user_id) VALUES(?,2)', key)
        f.login()
        # A legacy row can contain literal quotes. phpBB form input is stored escaped.
        name = 'Café "A" & B'
        for title, expected in ((name, name), ('Café &quot;A&quot; &amp; B', name),
                                ("D'Água & Céu", "D'Água & Céu"), ('D&#039;Água &amp; Céu', "D'Água & Céu"),
                                ('Literal &amp;#039;', 'Literal &#039;')):
            with self.subTest(title=title):
                f.sql('UPDATE g_gallery_albums SET album_name=?', title)
                f.sql('UPDATE g_gallery_images SET image_name=?', title)
                page = f.visit('ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_subscriptions')
                for item, number in [('album', album), ('image', key)]:
                    box, = page.xpath(f'//input[@name="{item}_id_ary[]"]')
                    self.assertEqual(box.get('aria-label'), f'{expected} (#{number})')
                    self.assertEqual(box.get('value'), str(number))
                    self.assertEqual(set(box.attrib), {'type', 'name', 'aria-label', 'value'})

    def test_accessible_subscription_pages(self):
        f, album = self.forum()
        f.sql('INSERT INTO g_gallery_watch (album_id,user_id) VALUES(?,2)', album)
        ids = []
        for n in range(16):
            key, _ = f.photo(album, f'Photo{n}' if n < 15 else 'D&#039;Água &amp; Céu')
            ids.append(str(key))
            f.sql('INSERT INTO g_gallery_watch (image_id,user_id) VALUES(?,2)', key)
        f.login()
        page = f.visit('ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_subscriptions')
        boxes = '//input[@name="image_id_ary[]"]'
        self.assertEqual(page.xpath(boxes + '/@value'), ids[:15])
        with self.subTest('labels'):
            self.assertTrue(page.xpath('//input[@name="album_id_ary[]"]/@aria-label'))
            labels = page.xpath(boxes + '/@aria-label')
            self.assertEqual(len(set(labels)), 15)
            self.assertTrue(all(f'Photo{n}' in label for n, label in enumerate(labels)))
        links = page.xpath('//a[contains(@href,"start=15")]/@href')
        self.assertTrue(links)
        second = f.visit(links[0])
        self.assertEqual(second.xpath(boxes + '/@value'), ids[15:])
        self.assertEqual(second.xpath(boxes + '/@aria-label'), [f"D'Água & Céu (#{ids[15]})"])

    def test_exif_visibility_and_jpeg_extension(self):
        f, album = self.forum()
        f.login()
        data = jpeg(exif=True)
        for n, suffix in enumerate(('jpg', 'jpeg', 'JPG', 'JPEG'), 1):
            self.assertEqual(f.upload(album, 'lens.' + suffix, data), (200, None))
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), n)
            key = f.value('SELECT MAX(image_id) FROM g_gallery_images')
            # Check the upload listener before a page view can populate the cache.
            self.assertEqual(f.value('SELECT image_has_exif FROM g_gallery_images WHERE image_id=?', key), 3)
            for state in (0, 1):
                with self.subTest(suffix=suffix, default=state):
                    f.sql('UPDATE g_gallery_users SET user_viewexif=? WHERE user_id=2', state)
                    page = f.visit(f'app.php/gallery/image/{key}')
                    block = page.get_element_by_id('exif_data_fieldset')
                    self.assertIn('TestLens', block.text_content())
                    self.assertTrue(block.xpath('summary'))
                    self.assertEqual('open' in block.attrib, bool(state))

        # phpBB normalises multipart extensions before the event. Also call the
        # listener with the original uppercase extension and the uploaded bytes.
        path = f.source / f.value('SELECT image_filename FROM g_gallery_images WHERE image_id=?', key)
        result = lab.php(f.board, '-r', """
            define('IN_PHPBB', true);
            $phpbb_root_path = './';
            $phpEx = 'php';
            require 'common.php';
            $listener = $phpbb_container->get('phpbbgallery.exif.listener');
            $file = new class {
                public function get($name) { return $this->$name; }
                public $destination_file, $extension;
            };
            $file->destination_file = $argv[1];
            foreach (['JPG', 'JPEG'] as $file->extension) {
                $event = new ArrayObject(['file' => $file, 'additional_sql_data' => []]);
                $listener->upload_prepare_file_before($event);
                $data = $event['additional_sql_data'];
                $models[] = json_decode($data['image_exif_data'], true)['IFD0']['Model'];
            }
            echo json_encode($models);
        """, str(path))
        self.assertEqual(json.loads(result.stdout), ['TestLens', 'TestLens'])

    def test_exif_cache_survives_resize_and_reads_legacy_metadata(self):
        f, album = self.forum()
        f.login()
        f.upload(album, 'resized.jpeg', jpeg((1800, 900), exif=True))
        key, status, data = f.sql('SELECT image_id,image_has_exif,image_exif_data FROM g_gallery_images').fetchone()
        self.assertEqual(status, 3)
        with self.subTest('new metadata'):
            self.assertEqual(json.loads(data)['IFD0']['Model'], 'TestLens')

        # On older boards the original EXIF may only exist in the database.
        model = 'Câmara "A"; B'
        legacy = ('a:2:{s:4:"IFD0";a:1:{s:5:"Model";s:%d:"%s";}'
                  's:4:"EXIF";a:2:{s:15:"ISOSpeedRatings";i:400;s:7:"FNumber";s:5:"28/10";}}'
                  % (len(model.encode()), model))
        for value in (legacy, legacy[:-2], legacy + 'trailing', '{"EXIF":{"FNumber":"invalid"}}', ''):
            with self.subTest(cache=value):
                f.sql('UPDATE g_gallery_images SET image_has_exif=3,image_exif_data=? WHERE image_id=?', value, key)
                page = f.visit(f'app.php/gallery/image/{key}')
                self.assertEqual(f.status, 200)
                if value == legacy:
                    details = page.get_element_by_id('exif_data_fieldset').text_content()
                    self.assertIn(model, details)
                    self.assertIn('400', details)
                    self.assertIn('F/2.8', details)
                else:
                    self.assertFalse(page.xpath('//*[@id="exif_data_fieldset"]'))
                self.assertEqual(f.value('SELECT image_exif_data FROM g_gallery_images'), value)

    def test_change_author_preserves_dbal_error_mode(self):
        f, album = self.forum()
        f.sql('UPDATE g_gallery_roles SET m_edit=1')
        f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',1)")
        author = f.value('SELECT username FROM g_users WHERE user_id=3')
        photo, path = f.photo(album, 'Original')
        original = path.read_bytes()
        f.login()
        form = f.visit(f'app.php/gallery/image/{photo}/edit').get_element_by_id('postform')
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_users WHERE user_id=3'), 0)

        # A listener can enable DBAL error returns before the new author's
        # first credit. Observe the actual driver after the HTTP edit.
        entry = f.board / 'app.php'
        source = entry.read_text()
        hook = "$user->setup('app');"
        self.assertEqual(source.count(hook), 1)
        entry.write_text(source.replace(hook, hook + """
            $driver = $phpbb_container->get('dbal.conn.driver');
            $phpbb_container->get('dispatcher')->addListener('phpbbgallery.core.image_edit', function () use ($driver) {
                $driver->sql_return_on_error(true);
                register_shutdown_function(function () use ($driver) {
                    file_put_contents(__DIR__ . '/mode.json', json_encode($driver->return_on_error));
                });
            });
        """))
        f.submit(form, **{'image_name[0]': 'New', 'change_author': author, 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT image_user_id FROM g_gallery_images WHERE image_id=?', photo), 3)
        self.assertEqual(path.read_bytes(), original)
        self.assertEqual(f.sql('SELECT user_id,user_images FROM g_gallery_users WHERE user_id IN (2,3) '
                               'ORDER BY user_id').fetchall(), [(2, 0), (3, 1)])
        self.assertIs(json.loads((f.board / 'mode.json').read_text()), True)

    def test_missing_zip_directory_or_entry(self):
        # In debug mode, an unhandled scandir/filesize warning turns into an HTTP 500.
        with fresh(self.template, debug=True) as f:
            album = f.album()
            f.role(album)
            f.config('allow_zip', 1)
            f.config('num_uploads', 2)
            upload = f.board / 'ext/phpbbgallery/core/upload.php'
            code = upload.read_text()
            hook = "$extracted = $this->extract_zip($this->zip_file->get('destination_file'), $tmp_dir);"
            self.assertEqual(code.count(hook), 1)
            upload.write_text(code.replace(hook, hook + """
                if ($uploadname !== 'empty.zip') { unlink($tmp_dir . 'entry_0.jpg'); }
                if ($uploadname !== 'mixed.zip') { rmdir($tmp_dir); }
            """))
            f.login()
            before = set(f.inbox.iterdir())
            for name, entries in [('empty.zip', []), ('full.zip', ['photo.jpg']),
                                  ('mixed.zip', ['lost.jpg', 'safe.jpg'])]:
                with self.subTest(archive=name):
                    data = io.BytesIO()
                    with zipfile.ZipFile(data, 'w') as archive:
                        for entry in entries:
                            archive.writestr(entry, jpeg())
                    _, rows = f.upload(album, name, data.getvalue(), quick=True)
                    self.assertEqual(f.status, 200)
                    self.assertEqual(set(f.inbox.iterdir()), before)
                    if name == 'mixed.zip':
                        self.assertEqual(len(rows), 2)
                        self.assertIn('lost.jpg', rows[0]['error'])
                        self.assertEqual(rows[1]['name'], 'safe')
                        self.assertTrue(rows[1].get('url'))
                    else:
                        self.assertEqual(len(rows), 1)
                        self.assertIn(name, rows[0]['error'])
                        self.assertIn('Could not upload attachment', rows[0]['error'])
                        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
            self.assertEqual(f.sql('SELECT image_name,image_status FROM g_gallery_images').fetchall(), [('safe', 1)])
            self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 1)
