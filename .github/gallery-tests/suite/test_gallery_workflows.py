"""Cross-layer regression cases on isolated copies of a live phpBB board."""
import json
from pathlib import Path
import tempfile
import unittest

from PIL import Image

from lab import MODULES, denied_access, fresh, install, jpeg, php
from web import confirm, personal


class GalleryWorkflowTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))

    def test_acp_reactivation_uses_the_installed_phpbb_success_messages(self):
        with fresh(self.template) as f:
            f.login(acp=True)
            messages = json.loads(php(f.board, '-r', """
                define('IN_PHPBB', true);
                require 'language/en/acp/extensions.php';
                echo json_encode(['enable' => $lang['EXTENSION_ENABLE_SUCCESS'],
                                  'disable' => $lang['EXTENSION_DISABLE_SUCCESS']]);
            """).stdout)

            def toggle(module, action):
                page = f.visit('adm/index.php?i=acp_extensions&mode=main'
                               f'&action={action}_pre&ext_name=phpbbgallery%2F{module}&sid={f.sid()}')
                page = f.submit(page.get_element_by_id('acp_extensions'), **{action: action.title()})
                self.assertEqual(f.status, 200)
                self.assertIn(messages[action], page.xpath('//div[contains(@class,"successbox")]/p/text()'))

            def states():
                return dict(f.sql("SELECT ext_name,ext_active FROM g_ext WHERE ext_name LIKE 'phpbbgallery/%'"))

            toggle('core', 'disable')
            self.assertEqual(states(), {'phpbbgallery/' + module: 0 for module in MODULES})
            for module in MODULES:
                toggle(module, 'enable')
            self.assertEqual(states(), {'phpbbgallery/' + module: 1 for module in MODULES})

    def test_disapproval_delivers_one_notification_per_author_and_album(self):
        with fresh(self.template) as f:
            first = f.album()
            second = f.album('Second', left=3, right=4)
            bootstrap = """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $user->session_begin();
                $auth->acl($user->data);
                $user->setup();
            """
            member = int(php(f.board, '-r', bootstrap + """
                require_once 'includes/functions_user.php';
                echo user_add(['username' => 'Artist', 'user_type' => USER_NORMAL, 'group_id' => 2,
                    'user_email' => 'artist@example.test', 'user_ip' => '127.0.0.1',
                    'user_password' => '', 'user_lang' => 'en', 'user_regdate' => time()]);
            """).stdout)
            self.assertGreater(member, 2)
            for other in (first, second):
                one, _ = f.photo(first, 'One', status=0)
                two, _ = f.photo(first, 'Two', status=0)
                three, _ = f.photo(other, 'Three', member, 'Artist', status=0)
                php(f.board, '-r', bootstrap + """
                    $phpbb_container->get('phpbbgallery.core.image')->delete_images(
                        array_map('intval', array_slice($argv, 1)), [], false, true);
                """, str(one), str(two), str(three))
                rows = f.sql("""SELECT user_id,item_parent_id,item_id FROM g_notifications n
                            JOIN g_notification_types t ON t.notification_type_id=n.notification_type_id
                            WHERE notification_type_name='phpbbgallery.core.notification.image_not_approved'
                            AND item_id >= ? ORDER BY user_id""", one).fetchall()
                self.assertEqual(rows, [(2, first, two), (member, other, three)])

    def test_duplicate_subscription_titles_have_distinct_accessible_names(self):
        with fresh(self.template) as f:
            # Keep album and photo IDs different to detect swapped link targets.
            f.album('Other')
            album = f.album('City', left=3, right=4)
            f.role(album)
            f.sql('INSERT INTO g_gallery_watch (album_id,user_id) VALUES(?,2)', album)
            ids = []
            for name in ('One', 'Two'):
                key, _ = f.photo(album, name)
                ids.append(key)
                f.sql('INSERT INTO g_gallery_watch (image_id,user_id) VALUES(?,2)', key)
            f.sql("UPDATE g_gallery_images SET image_name='Sunset'")
            f.sql("UPDATE g_gallery_albums SET album_last_image_id=?,album_last_image_name='Sunset' "
                  "WHERE album_id=?", ids[0], album)
            # Expose the optional U_IMAGE variables as a custom style would. Keep
            # the default links intact so their actual destinations are checked too.
            style = f.board / 'ext/phpbbgallery/core/styles/prosilver/template/gallery/ucp_gallery.html'
            template = style.read_text()
            for row in ('album_row', 'image_row'):
                label = 'aria-label="{' + row + '.CHECKBOX_LABEL}"'
                template = template.replace(label, label + ' data-image="{' + row + '.U_IMAGE}"')
            style.write_text(template)
            f.login()
            page = f.visit('ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_subscriptions')
            self.assertEqual(f.status, 200)
            for field, title, values in [('album', 'City', [album]), ('image', 'Sunset', ids)]:
                boxes = page.xpath(f'//input[@type="checkbox" and @name="{field}_id_ary[]"]')
                self.assertEqual([(b.get('value'), b.get('aria-label')) for b in boxes],
                                 [(str(key), f'{title} (#{key})') for key in values])
                for box, key in zip(boxes, values):
                    links = box.xpath('ancestor::li[1]//a/@href')
                    self.assertTrue(any(link.split('?')[0].endswith(f'/gallery/album/{album}') for link in links), links)
                    image_id = ids[0] if field == 'album' else key
                    self.assertTrue(box.get('data-image', '').endswith(f'/image/{image_id}/medium'))
                    image_links = [link for link in links if '/gallery/image/' in link]
                    self.assertTrue(image_links)
                    for link in image_links:
                        self.assertTrue(link.split('?')[0].endswith(f'/gallery/image/{image_id}'), link)
                    self.assertIn('Sunset', f.visit(image_links[0]).text_content())
                    self.assertEqual(f.status, 200)

    def test_rejected_rotation_can_be_retried_after_restoring_write_access(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.config('allow_rotate', 1)
            key, path = f.photo(album, 'Original')
            original = jpeg((480, 320))
            path.write_bytes(original)
            files = set(f.source.iterdir())
            f.login()
            route = f'app.php/gallery/image/{key}/edit'
            form = f.visit(route).get_element_by_id('postform')
            fields = {'rotate[0]': '90', 'image_name[0]': 'Rotated', 'submit': 'Submit'}
            with denied_access(f.source):
                page = f.submit(form, **fields)
                self.assertIn('write access', page.text_content())
            self.assertEqual(path.read_bytes(), original)
            self.assertEqual(f.value('SELECT image_name FROM g_gallery_images'), 'Original')
            self.assertEqual(set(f.source.iterdir()), files)
            f.submit(f.visit(route).get_element_by_id('postform'), **fields)
            self.assertEqual(f.status, 200)
            self.assertEqual(f.value('SELECT image_name FROM g_gallery_images'), 'Rotated')
            with Image.open(path) as image:
                self.assertEqual(image.size, (320, 480))
            self.assertEqual(set(f.source.iterdir()), files)

    def test_personal_album_deletion_keeps_other_public_photos_and_counts(self):
        for unfinished in (False, True):
            with self.subTest(unfinished=unfinished), fresh(self.template) as f:
                self.assertEqual(personal(f, unfinished), (1, 1))
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 1)
                self.assertEqual(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'"), '1')

    def personal_tree(self, f):
        f.role(system=-2)
        f.login()
        root = 'ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_albums'
        form = next(x for x in f.visit(root).forms if 'initialise' in x.action)
        f.submit(form, submit=form.xpath('.//input[@name="submit"]/@value')[0])
        album = f.value('SELECT album_id FROM g_gallery_albums WHERE album_user_id=2')
        child = f.album('Child', parent=album, left=2, right=3)
        f.sql('UPDATE g_gallery_albums SET left_id=1,right_id=4 WHERE album_id=?', album)
        f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id=?', child)
        _, first = f.photo(album, 'First')
        photo, second = f.photo(child, 'Second')
        f.sql('UPDATE g_gallery_users SET user_images=2 WHERE user_id=2')
        f.sql('INSERT INTO g_gallery_watch (image_id,user_id) VALUES(?,2)', photo)
        f.config('num_images', 2)
        return f.visit(root), album, child, photo, first, second

    def test_personal_subalbum_late_unlink_failure_keeps_parent_and_warns_member(self):
        with fresh(self.template) as f:
            service = f.board / 'ext/phpbbgallery/core/file/file.php'
            source = service.read_text()
            marker = 'namespace phpbbgallery\\core\\file;'
            self.assertEqual(source.count(marker), 1)
            service.write_text(source.replace(marker, marker + r"""
                function unlink($path) {
                    return basename($path) === 'Second.jpg' ? false : \unlink($path);
                }
            """))
            page, album, child, _, first, second = self.personal_tree(f)
            link = page.xpath(f'//a[contains(@href,"action=delete") and contains(@href,"album_id={child}")]/@href')[0]
            doc = confirm(f, f.visit(link))
            self.assertIn('Please contact the board administrator', doc.text_content())
            self.assertNotIn('Albums successful deleted', doc.text_content())
            self.assertEqual(f.sql('SELECT album_id,left_id,right_id FROM g_gallery_albums').fetchall(), [(album, 1, 2)])
            self.assertEqual(f.sql('SELECT image_album_id FROM g_gallery_images').fetchall(), [(album,)])
            self.assertEqual(f.sql('SELECT personal_album_id,user_images FROM g_gallery_users WHERE user_id=2').fetchone(),
                             (album, 1))
            self.assertTrue(first.exists() and second.exists())
            log = f.value("SELECT description FROM g_gallery_log WHERE log_action='file_delete_failed'")
            self.assertIn('source/Second.jpg', json.loads(log)[1])

    def test_personal_deletion_failed_photo_removal_preserves_the_whole_tree(self):
        with fresh(self.template) as f:
            page, album, child, photo, first, second = self.personal_tree(f)
            link = page.xpath(f'//a[contains(@href,"action=delete") and contains(@href,"album_id={album}")]/@href')[0]

            def snapshot():
                return ([f.sql(f'SELECT * FROM g_gallery_{name} ORDER BY 1').fetchall()
                         for name in ('images', 'albums', 'watch')],
                        f.sql('SELECT personal_album_id,user_images FROM g_gallery_users WHERE user_id=2').fetchone(),
                        f.value('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2'),
                        f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'"),
                        first.read_bytes(), second.read_bytes())

            before = snapshot()
            # Interrupt both rollback attempts after the first deletes. The UCP
            # must stop before phpBB's normal footer commits the open transaction.
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = "return @$this->dbo->exec('ROLLBACK');"
            self.assertEqual(source.count(marker), 1)
            f.sql(f"""CREATE TRIGGER skip_child BEFORE DELETE ON g_gallery_albums
                      WHEN OLD.album_id={child} BEGIN SELECT RAISE(IGNORE); END""")
            try:
                page = f.visit(link)
                driver.write_text(source.replace(marker, r"throw new \RuntimeException('Rollback interrupted');"))
                doc = confirm(f, page)
            finally:
                driver.write_text(source)
                f.sql('DROP TRIGGER skip_child')
            self.assertEqual(f.status, 503)
            self.assertIn('Could not confirm the database rollback', doc.text_content())
            f.logs.seek(0)
            self.assertEqual(f.logs.read().count(f'Gallery rollback unconfirmed for album {album}'.encode()), 1)
            self.assertEqual(snapshot(), before)
            # Neither a skipped photo nor a skipped child album can leave a partial deletion.
            for table, field, key in [('images', 'image_id', photo), ('albums', 'album_id', child)]:
                with self.subTest(skipped=table):
                    f.sql(f"""CREATE TRIGGER skip_child BEFORE DELETE ON g_gallery_{table}
                              WHEN OLD.{field}={key} BEGIN SELECT RAISE(IGNORE); END""")
                    doc = confirm(f, f.visit(link))
                    f.sql('DROP TRIGGER skip_child')
                    self.assertNotIn('Albums successful deleted', doc.text_content())
                    self.assertEqual(snapshot(), before)
            with denied_access(f.source):
                doc = confirm(f, f.visit(link))
                self.assertIn('Check the file permissions', doc.text_content())
            self.assertEqual(snapshot(), before)
            doc = confirm(f, f.visit(link))
            self.assertIn('Albums successful deleted', doc.text_content())
            self.assertFalse(first.exists() or second.exists())
            for table in ('albums', 'images', 'watch'):
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_' + table), 0)
            self.assertEqual(f.sql('SELECT personal_album_id,user_images FROM g_gallery_users WHERE user_id=2').fetchone(),
                             (0, 0))
            self.assertEqual(f.value('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2'), '')
            self.assertEqual(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'"), '0')

    def test_personal_directory_filters_and_pagination(self):
        with fresh(self.template) as f:
            f.config('pegas_index_album', 0)
            f.role(system=-3)
            f.role(system=-2)
            authors = [(2, 'admin'), (3, 'Zita'), (4, 'Zoe'), (5, '7days')]
            for user, name in authors:
                f.sql('UPDATE g_users SET username=?,username_clean=? WHERE user_id=?', name, name.lower(), user)
                album = f.album(name)
                f.sql('UPDATE g_gallery_albums SET album_user_id=? WHERE album_id=?', user, album)
                f.role(album)
            f.config('num_pegas', len(authors))
            f.config('items_per_page', 1)
            f.purge()
            f.login()

            def check_page(url, expected):
                page = f.visit(url)
                self.assertEqual(f.status, 200)
                links = page.xpath('//a[contains(@href,"gallery/album/")]/text()')
                self.assertEqual([name for _, name in authors if name in links], [expected])
                return page

            root = 'app.php/gallery/users?first_char='
            for invalid in ('ab', '%25'):
                with self.subTest(invalid=invalid):
                    page = check_page(root + invalid, '7days')
                    links = page.xpath('//div[contains(@class,"pagination")]//a[contains(@href,"gallery/users")]/@href')
                    self.assertTrue(links)
                    self.assertFalse(any('first_char' in link for link in links))
                    second = next(link for link in links if 'gallery/users/2' in link)
                    check_page(second, 'admin')
            check_page(root + 'a', 'admin')
            check_page(root + 'other', '7days')
            page = check_page(root + 'Z', 'Zita')
            second = page.xpath('//a[contains(@href,"gallery/users/2")]/@href')
            self.assertTrue(second)
            page = check_page(second[0], 'Zoe')
            back = page.xpath('//div[contains(@class,"pagination")]//a[contains(@href,"gallery/users")]/@href')
            self.assertTrue(back)
            check_page(back[0], 'Zita')
            for allowed in (0, 1, 0):
                f.sql('UPDATE g_gallery_roles SET a_list=?', allowed)
                f.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")
                f.purge()
                doc = f.visit('app.php/gallery')
                self.assertEqual(f.status, 200)
                links = doc.xpath('//a[@class="forumtitle" and contains(@href,"gallery/users")]')
                self.assertEqual([link.text_content() for link in links], ['Total personal galleries: 4'] if allowed else [])

    def test_upload_date_label_in_album_and_search(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.photo(album, 'City')
            f.config('album_display', 254)
            f.config('search_display', 45)
            f.login()
            for route in (f'app.php/gallery/album/{album}', 'app.php/gallery/search/recent'):
                with self.subTest(route=route):
                    page = f.visit(route)
                    self.assertEqual(f.status, 200)
                    label, = page.xpath('//span[@class="sr-only" and text()="Uploaded on:"]')
                    self.assertTrue(label.tail.strip())
                    self.assertEqual(label.getprevious().get('aria-hidden'), 'true')

    def fail_personal_resync(self, f, confirmation, step):
        # Force a real DBAL error and rollback, not an empty result set.
        driver = f.board / 'phpbb/db/driver/sqlite3.php'
        source = driver.read_text()
        marker = '$this->last_query_text = $query;'
        self.assertEqual(source.count(marker), 1)
        match = {
            'count': "strpos($query, 'SELECT COUNT(*) AS num_pegas') === 0",
            'owner': "strpos($query, 'SELECT a.album_id, u.user_id, u.username, u.user_colour') === 0",
            'write': "strpos($query, 'UPDATE g_config') === 0 && strpos($query, 'phpbb_gallery_newest_pega_user_id') !== false",
        }[step]
        failure = f.board / 'recount-error'
        failure.unlink(missing_ok=True)
        driver.write_text(source.replace(marker, """
            if (""" + match + """) {
                file_put_contents(dirname(__DIR__, 3) . '/recount-error', (int) $this->get_transaction());
                $query = 'SELECT * FROM missing_gallery_table';
            }
        """ + marker))
        try:
            result = confirm(f, confirmation)
        finally:
            driver.write_text(source)
        self.assertEqual(failure.read_text(), '1')
        self.assertEqual(f.status, 200)
        return result.text_content()

    def personal_stats(self, f):
        return f.sql("""SELECT config_name, config_value FROM g_config
                        WHERE config_name LIKE 'phpbb_gallery_%pega%' ORDER BY config_name""").fetchall()

    def test_ucp_recount_error_rolls_back_without_writing_stale_totals(self):
        with fresh(self.template) as f:
            previous = f.album('Previous')
            f.sql('UPDATE g_gallery_albums SET album_user_id=3 WHERE album_id=?', previous)
            page, album, _, _, first, second = self.personal_tree(f)
            f.config('num_pegas', 2)
            link = page.xpath(f'//a[contains(@href,"action=delete") and contains(@href,"album_id={album}")]/@href')[0]

            def snapshot():
                return (self.personal_stats(f), first.read_bytes(), second.read_bytes(),
                        f.sql('SELECT album_id FROM g_gallery_albums ORDER BY album_id').fetchall(),
                        f.sql('SELECT personal_album_id,user_images FROM g_gallery_users WHERE user_id=2').fetchone(),
                        f.value('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2'),
                        f.value('SELECT COUNT(*) FROM g_gallery_images'))

            before = snapshot()
            for step in ('count', 'owner', 'write'):
                with self.subTest(step=step):
                    text = self.fail_personal_resync(f, f.visit(link), step)
                    self.assertEqual(snapshot(), before)
                    self.assertIn('SQL error', text)
            self.assertIn('Albums successful deleted', confirm(f, f.visit(link)).text_content())
            self.assertFalse(first.exists() or second.exists())
            settings = dict(self.personal_stats(f))
            self.assertEqual(settings['phpbb_gallery_num_pegas'], '1')
            self.assertEqual(settings['phpbb_gallery_newest_pega_album_id'], str(previous))

    def test_acp_recount_errors_do_not_report_success_or_remove_albums(self):
        with fresh(self.template) as f:
            album = f.album('Personal')
            f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id=?', album)
            f.config('num_pegas', 1)
            f.config('newest_pega_album_id', album)
            f.login(acp=True)
            before = self.personal_stats(f)
            form = f.acp('core', 'overview').get_element_by_id('action_personals_form')
            text = self.fail_personal_resync(f, f.submit(form, action_personals='Run'), 'owner')
            self.assertIn('SQL error', text)
            self.assertNotIn('Resynchronised personal albums', text)
            self.assertEqual(self.personal_stats(f), before)

            def delete():
                form = f.acp('acpcleanup', 'cleanup').get_element_by_id('acp_gallery')
                return f.submit(form, delete='Delete', **{'personal_bad[]': [2]})

            text = self.fail_personal_resync(f, delete(), 'count')
            self.assertIn('SQL error', text)
            self.assertNotIn('Personal albums from selected users deleted', text)
            self.assertEqual(self.personal_stats(f), before)
            self.assertEqual(f.value('SELECT album_id FROM g_gallery_albums'), album)
            self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_log WHERE log_action='clean_personals'"), 0)
            self.assertIn('Personal albums from selected users deleted', confirm(f, delete()).text_content())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)
