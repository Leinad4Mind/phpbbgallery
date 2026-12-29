"""Regression cases for album maintenance and contests on a disposable phpBB board."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import socket
import tempfile
import time
import unittest
from urllib.parse import urlsplit

from lab import denied_access, Forum, fresh, install, php, server
from web import confirm, new_contest


def album_form(f, action, album=0):
    return f.acp('core', 'manage', f'&action={action}&a={album}').get_element_by_id('acp_gallery')


def setting(f, key):
    return f.value('SELECT config_value FROM g_config WHERE config_name=?', 'phpbb_gallery_' + key)


class AlbumTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.template = install(Path(directory.name))

    def test_invalid_moves_leave_files_rows_permissions_and_tree_intact(self):
        with fresh(self.template) as f:
            parent = f.album('Parent', right=4)
            child = f.album('Child', parent=parent, left=2, right=3)
            other = f.album('Other', left=5, right=6)
            category = f.album('Category', kind=0, left=7, right=8)
            f.role(parent)
            key, path = f.photo(parent)
            f.login(acp=True)
            tree = f.sql('SELECT album_id,parent_id,left_id,right_id FROM g_gallery_albums').fetchall()
            for fields in [
                dict(action_subalbums='move', subalbums_to_id=0),
                dict(action_subalbums='move', subalbums_to_id=999),
                dict(action_subalbums='move', subalbums_to_id=child),
                dict(action_images='move', images_to_id=other, action_subalbums='move', subalbums_to_id=parent),
                dict(action_images='move', images_to_id=child),
                dict(action_images='move', images_to_id=category),
                dict(action_subalbums=''),
                dict(action_images='unknown'),
            ]:
                doc = f.submit(album_form(f, 'delete', parent), update='Submit', **fields)
                self.assertEqual(f.status, 200)
                self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
                self.assertTrue(path.is_file(), fields)
                self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images WHERE image_id=?', key), parent)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_permissions WHERE perm_album_id=?', parent), 1)
                self.assertEqual(f.sql('SELECT album_id,parent_id,left_id,right_id FROM g_gallery_albums').fetchall(), tree)

    def test_invalid_parent_on_category_conversion_preserves_photos(self):
        with fresh(self.template) as f:
            parent = f.album('Parent', right=4)
            child = f.album('Child', parent=parent, left=2, right=3)
            key, path = f.photo(parent)
            f.login(acp=True)
            doc = f.submit(album_form(f, 'edit', parent), update='Submit', album_type=0,
                           parent_id=child, type_action='delete')
            self.assertEqual(f.status, 200)
            errors = doc.xpath('//*[contains(@class,"errorbox")]')
            self.assertTrue(any('The album parent you selected is invalid' in e.text_content() for e in errors))
            self.assertTrue(path.is_file())
            self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images WHERE image_id=?', key), parent)
            self.assertEqual(f.value('SELECT album_type FROM g_gallery_albums WHERE album_id=?', parent), 1)

    def test_delete_moves_children_and_preserves_credit_for_other_images(self):
        with fresh(self.template) as f:
            parent = f.album('Parent', right=4)
            child = f.album('Child', parent=parent, left=2, right=3)
            other = f.album('Other', left=5, right=6)
            _, deleted = f.photo(parent, 'Removed')
            _, kept = f.photo(child, 'Kept')
            f.config('num_images', 2)
            f.login(acp=True)
            f.sql("INSERT OR REPLACE INTO g_gallery_users (user_id,user_permissions,user_images) VALUES(2,'',2)")
            f.submit(album_form(f, 'delete', parent), action_subalbums='move', subalbums_to_id=other, update='Submit')
            self.assertEqual(f.status, 200)
            self.assertEqual(f.sql('SELECT album_id,parent_id,left_id,right_id FROM g_gallery_albums ORDER BY left_id').fetchall(),
                             [(other, 0, 1, 4), (child, other, 2, 3)])
            self.assertFalse(deleted.exists())
            self.assertTrue(kept.is_file())
            self.assertEqual(int(setting(f, 'num_images')), 1)
            self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 1)

    def test_category_deletion_clears_album_metadata(self):
        with fresh(self.template) as f:
            category = f.album('Category', kind=0)
            f.role(category)
            for table in ('modscache', 'watch'):
                f.sql(f'INSERT INTO g_gallery_{table} (album_id,user_id) VALUES(?,2)', category)
            f.login(acp=True)
            form = album_form(f, 'delete', category)
            self.assertNotIn('action_images', form.fields)
            f.submit(form, update='Submit')
            for table in ('albums', 'modscache', 'watch', 'permissions'):
                field = 'perm_album_id' if table == 'permissions' else 'album_id'
                self.assertEqual(f.value(f'SELECT COUNT(*) FROM g_gallery_{table} WHERE {field}=?', category), 0, table)

    def test_personal_resync_clears_stale_statistics(self):
        with fresh(self.template, debug=True) as f:
            expected = {'num_pegas': '0', 'newest_pega_user_id': '0', 'newest_pega_username': '',
                        'newest_pega_user_colour': '', 'newest_pega_album_id': '0'}
            for key in expected:
                f.config(key, 123)
            f.login(acp=True)
            offset = f.logs.tell()
            form = f.acp('core', 'overview').get_element_by_id('action_personals_form')
            confirmation = f.submit(form, action_personals='Run')
            result = confirm(f, confirmation)
            self.assertEqual(f.status, 200)
            log = os.pread(f.logs.fileno(), f.logs.tell() - offset, offset).decode(errors='replace')
            for text in (confirmation.text_content(), result.text_content(), log):
                self.assertNotRegex(text, r'(?i)phpbb debug|\b(?:warning|notice|fatal error|deprecated)\b')
            self.assertEqual({key: setting(f, key) for key in expected}, expected)

    def test_invalid_dates_are_returned_for_correction(self):
        with fresh(self.template) as f:
            f.login(acp=True)
            for end in ('', '2030-02-31 10:00'):
                with self.subTest(end=end):
                    dates = dict(contest_start='2030-01-01 10:00', contest_rating='2030-01-02 10:00', contest_end=end)
                    doc = f.submit(album_form(f, 'add'), album_name='Contest', album_type=2, update='Submit', **dates)
                    self.assertEqual(f.status, 200)
                    self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
                    form = doc.get_element_by_id('acp_gallery')
                    self.assertEqual({key: form.fields[key] for key in dates}, dates)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 0)

    def test_each_local_date_uses_its_own_offset(self):
        with fresh(self.template) as f:
            f.sql("UPDATE g_users SET user_timezone='Europe/Lisbon' WHERE user_id=2")
            f.login(acp=True)
            dates = dict(contest_start='2030-03-30 10:00', contest_rating='2030-03-31 10:00',
                         contest_end='2030-04-01 10:00')
            f.submit(album_form(f, 'add'), album_name='Spring', album_type=2, update='Submit', **dates)
            row = f.sql('SELECT contest_album_id,contest_rating,contest_end FROM g_gallery_contests').fetchone()
            self.assertIsNotNone(row)
            self.assertEqual(row[1:], (23 * 3600, 47 * 3600))
            form = album_form(f, 'edit', row[0])
            self.assertEqual({key: form.fields[key] for key in dates}, dates)

    def test_contest_upload_link_respects_schedule(self):
        with fresh(self.template) as f:
            now = int(time.time())
            album = new_contest(f, now + 86400)
            f.login()
            for start, can_upload in ((now + 86400, False), (now - 60, True), (now - 90000, False)):
                f.sql('UPDATE g_gallery_contests SET contest_start=?', start)
                doc = f.visit(f'app.php/gallery/album/{album}')
                self.assertEqual(f.status, 200)
                self.assertEqual(bool(doc.xpath('//a[contains(@href,"/upload")]')), can_upload)

    def test_expiry_displays_scores_and_extension_resets_results(self):
        with fresh(self.template) as f:
            now = int(time.time())
            album = new_contest(f, now - 300000)
            # The ineligible entries have both the lowest IDs and the highest ratings.
            for status in (0, 3):
                f.photo(album, f'Hidden{status}', status=status)
            runner_up, _ = f.photo(album, 'Second')
            third, _ = f.photo(album, 'Third')
            winner, _ = f.photo(album, 'Winner', 3, 'Artist')
            f.sql('UPDATE g_gallery_images SET image_contest=1,image_rate_avg=1000,image_rate_points=10,image_rates=1')
            f.sql('UPDATE g_gallery_images SET image_rate_avg=500,image_rate_points=5 WHERE image_status=1')
            f.sql('UPDATE g_gallery_images SET image_rate_avg=700,image_rate_points=7 WHERE image_id=?', winner)
            f.config('album_display', 254)
            f.config('allow_rates', 1)
            f.login(acp=True)
            doc = f.visit(f'app.php/gallery/album/{album}')
            self.assertIn('7', doc.xpath('//a[contains(@href,"#rating")]/text()'))
            podium = 'SELECT contest_marked,contest_first,contest_second,contest_third FROM g_gallery_contests'
            self.assertEqual(f.sql(podium).fetchone(), (0, winner, runner_up, third))
            self.assertEqual(list(f.sql('SELECT image_id,image_contest_rank FROM g_gallery_images '
                                        'WHERE image_contest_rank>0 ORDER BY image_contest_rank')),
                             [(winner, 1), (runner_up, 2), (third, 3)])
            f.submit(album_form(f, 'edit', album), update='Submit',
                     contest_end=time.strftime('%Y-%m-%d %H:%M', time.gmtime(now + 86400)))
            self.assertEqual(f.sql(podium).fetchone(), (1, 0, 0, 0))
            self.assertEqual(f.sql('SELECT DISTINCT image_contest,image_contest_rank,image_contest_end FROM g_gallery_images').fetchall(),
                             [(1, 0, 0)])
            self.assertEqual(int(setting(f, 'contests_ended')), 0)

    def test_resync_clears_obsolete_ranks_and_skips_non_contests(self):
        with fresh(self.template) as f:
            now = int(time.time())
            closed = new_contest(f, now - 300000)
            active = new_contest(f, now - 30)
            other = f.album('Ordinary')
            stale, _ = f.photo(closed, 'NoLongerApproved', status=0)
            winner, _ = f.photo(closed, 'Eligible')
            f.photo(closed, 'Unfinished', status=3)
            f.photo(active, 'Contestant')
            f.photo(other, 'Regular')
            f.sql('UPDATE g_gallery_images SET image_contest_rank=1,image_contest_end=123 WHERE image_id=?', stale)
            f.sql('UPDATE g_gallery_contests SET contest_marked=0,contest_first=? WHERE contest_album_id=?',
                  stale, closed)
            php(f.board, '-r', """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $phpbb_container->get('phpbbgallery.core.contest')->resync_albums(array_slice($argv, 1));
            """, str(closed), str(active), str(other))
            self.assertEqual(f.sql("""SELECT contest_marked,contest_first,contest_second,contest_third
                                  FROM g_gallery_contests ORDER BY contest_album_id""").fetchall(),
                             [(0, winner, 0, 0), (1, 0, 0, 0)])
            self.assertEqual(f.sql("""SELECT image_contest,image_contest_rank,image_contest_end
                                  FROM g_gallery_images ORDER BY image_id""").fetchall(),
                             [(0, 0, 0), (0, 1, now - 127200), (0, 0, 0), (1, 0, 0), (0, 0, 0)])

    def test_acp_move_out_of_closed_contest_keeps_photo_and_clears_contest(self):
        with fresh(self.template) as f:
            album = new_contest(f, int(time.time()) - 300000)
            other = f.album('Archive', left=3, right=4)
            f.role(other)
            f.sql('UPDATE g_gallery_roles SET m_move=1')
            key, path = f.photo(album, 'Winner')
            runner, second = f.photo(album, 'Runner')
            original = path.read_bytes()
            f.login(acp=True)
            f.visit(f'app.php/gallery/album/{album}')
            self.assertEqual(int(setting(f, 'contests_ended')), 1)
            podium = 'SELECT contest_first,contest_second,contest_third FROM g_gallery_contests'
            self.assertEqual(f.sql(podium).fetchone(), (key, runner, 0))
            confirm(f, f.visit(f'app.php/gallery/moderate/image/{key}/move', {'moving_target': other}))
            self.assertEqual(f.status, 200)
            self.assertEqual(path.read_bytes(), original)
            photo = """SELECT image_album_id,image_contest,image_contest_rank,image_contest_end
                       FROM g_gallery_images WHERE image_id=?"""
            self.assertEqual(f.sql(photo, key).fetchone(), (other, 0, 0, 0))
            self.assertEqual(f.sql(podium).fetchone(), (runner, 0, 0))
            self.assertEqual(f.value('SELECT image_contest_rank FROM g_gallery_images WHERE image_id=?', runner), 1)
            self.assertEqual(dict(f.sql('SELECT album_id,album_images FROM g_gallery_albums')), {album: 1, other: 1})
            self.assertEqual(f.value("SELECT image FROM g_gallery_log WHERE log_action='move'"), key)
            f.submit(album_form(f, 'delete', album), action_images='move', images_to_id=other, update='Submit')
            self.assertEqual(f.status, 200)
            self.assertTrue(path.is_file() and second.is_file())
            self.assertEqual(f.sql(photo, runner).fetchone(), (other, 0, 0, 0))
            self.assertEqual(f.sql(photo, key).fetchone(), (other, 0, 0, 0))
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_contests'), 0)
            self.assertEqual(int(setting(f, 'contests_ended')), 0)

    def test_category_with_unexpected_photos_is_not_silently_emptied(self):
        with fresh(self.template) as f:
            category = f.album('Category', kind=0)
            key, path = f.photo(category)
            f.login(acp=True)
            doc = f.submit(album_form(f, 'delete', category), update='Submit')
            self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
            self.assertTrue(path.is_file())
            self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images WHERE image_id=?', key), category)
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums WHERE album_id=?', category), 1)

    def test_stats_repair_resumes_at_last_id_and_stops_at_initial_high_water_mark(self):
        def next_page(doc):
            url = doc.xpath('//meta[@http-equiv="refresh"]/@content')[0].split('url=', 1)[1]
            self.assertIn(url, doc.xpath('//a/@href'))
            # phpBB builds absolute links using the configured host, not the test server's port.
            self.assertTrue(urlsplit(url).path.endswith('/adm/index.php'))
            return 'adm/index.php?' + urlsplit(url).query

        with fresh(self.template) as f:
            album = f.album('Large')
            for n in range(501):
                _, path = f.photo(album, f'Photo{n}')
            size = path.stat().st_size
            f.sql('UPDATE g_gallery_images SET filesize_upload=17')
            f.login(acp=True)
            form = f.acp('core', 'overview').get_element_by_id('action_stats_form')
            doc = confirm(f, f.submit(form, action_stats='Run'))
            repaired = 'SELECT COUNT(*) FROM g_gallery_images WHERE filesize_upload=?'
            self.assertEqual(f.status, 200)
            self.assertEqual(f.value(repaired, size), 250)
            resume = next_page(doc)
            # A changed cursor requires fresh confirmation.
            for bad in (resume.replace('after=250', 'after=251'), resume.replace('end=501', 'end=600'),
                        resume.replace('hash=', 'hash=invalid')):
                invalid = f.visit(bad)
                self.assertTrue(invalid.xpath('//input[@name="confirm"]'))
                self.assertEqual(f.value(repaired, size), 250)
            later, _ = f.photo(album, 'New')
            f.sql('UPDATE g_gallery_images SET filesize_upload=20 WHERE image_id=1')
            doc = f.visit(resume)
            self.assertEqual(f.value(repaired, size), 499)
            last = next_page(doc)
            doc = f.visit(last)
            self.assertEqual(f.status, 200)
            self.assertTrue(doc.xpath('//form[@id="action_stats_form"]'))
            self.assertEqual(f.value(repaired, size), 500)
            # Another request deletes the high-water ID. Replaying the two
            # signed links must terminate on both a full batch and an empty one.
            f.sql('DELETE FROM g_gallery_images WHERE image_id=501')
            path.unlink()
            f.sql('UPDATE g_gallery_images SET filesize_upload=17 WHERE image_id=251')
            for url in (resume, last):
                doc = f.visit(url)
                self.assertEqual(f.status, 200)
                self.assertFalse(doc.xpath('//meta[@http-equiv="refresh"]'))
                self.assertTrue(doc.xpath('//form[@id="action_stats_form"]'))
                self.assertEqual(f.value(repaired, size), 499)
            self.assertEqual(f.value('SELECT filesize_upload FROM g_gallery_images WHERE image_id=1'), 20)
            self.assertEqual(f.value('SELECT filesize_upload FROM g_gallery_images WHERE image_id=?', later), 0)

    def test_upgrade_recounts_old_locked_photos_before_removing_one(self):
        with fresh(self.template) as f:
            php(f.board, 'bin/phpbbcli.php', 'extension:disable', '-n', 'phpbbgallery/core')
            # Model a board upgraded from the last migration before the counter fix.
            f.sql("DELETE FROM g_migrations WHERE migration_name LIKE '%recount_visible_images'")
            f.sql('DROP INDEX g_gallery_images_uid')
            album = f.album('Existing')
            f.photo(album, 'Approved')
            locked, path = f.photo(album, 'Locked', status=2)
            f.photo(album, 'Pending', status=0)
            f.photo(album, 'Unfinished', status=3)
            f.photo(album, 'Other', author=3, status=2)
            f.sql('UPDATE g_gallery_images SET image_comments=2')
            f.sql("""INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images,watch_own)
                     VALUES(2,'',1,1)""")
            f.config('num_images', 1)
            f.config('num_comments', 2)
            counters = "config_name IN ('phpbb_gallery_num_images', 'phpbb_gallery_num_comments')"
            f.sql(f'UPDATE g_config SET is_dynamic=0 WHERE {counters}')
            php(f.board, 'bin/phpbbcli.php', 'extension:enable', '-n', 'phpbbgallery/core')
            self.assertEqual(f.value(f'SELECT SUM(is_dynamic) FROM g_config WHERE {counters}'), 2)
            self.assertEqual(f.value("SELECT COUNT(*) FROM sqlite_master WHERE type='index' "
                                     "AND tbl_name='g_gallery_images' AND name='g_gallery_images_uid'"), 1)
            self.assertEqual([row[2] for row in f.sql('PRAGMA index_info(g_gallery_images_uid)')],
                             ['image_user_id'])
            credits = 'SELECT user_images,watch_own FROM g_gallery_users WHERE user_id=?'
            self.assertEqual(f.sql(credits, 2).fetchone(), (2, 1))
            self.assertEqual(f.value(credits, 3), 1)
            self.assertEqual((setting(f, 'num_images'), setting(f, 'num_comments')), ('3', '6'))
            php(f.board, '-r', """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $phpbb_container->get('phpbbgallery.core.image')->delete_images(array((int) $argv[1]), array(), false);
            """, str(locked))
            self.assertFalse(path.exists())
            self.assertEqual(f.sql(credits, 2).fetchone(), (1, 1))
            self.assertEqual((setting(f, 'num_images'), setting(f, 'num_comments')), ('2', '4'))

    def test_personal_gallery_count_follows_list_permission(self):
        with fresh(self.template) as f:
            f.config('pegas_index_album', 0)
            f.role(system=-3)
            f.login()
            for allowed in (0, 1, 0):
                f.sql('UPDATE g_gallery_roles SET a_list=?', allowed)
                f.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")
                f.purge()
                doc = f.visit('app.php/gallery')
                self.assertEqual(f.status, 200)
                links = doc.xpath('//a[@class="forumtitle" and contains(@href,"gallery/users")]')
                self.assertEqual([link.text_content() for link in links], ['Total personal galleries: 0'] if allowed else [])

    def test_stats_repair_pauses_on_timeout_and_clears_sizes_of_missing_copies(self):
        with fresh(self.template) as f:
            # Inject a deadline in the disposable phpBB installation only.
            functions = f.board / 'includes/functions.php'
            source = functions.read_text()
            marker = 'function still_on_time($extra_time = 15)\n{'
            self.assertIn(marker, source)
            functions.write_text(source.replace(marker, marker + """
                if (is_file(__DIR__ . '/../pause-sizes')) { return false; }
            """))
            album = f.album()
            first, path = f.photo(album, 'Missing')
            path.unlink()
            second, present = f.photo(album, 'Existing')
            third, removed = f.photo(album, 'Deleted')
            f.sql('UPDATE g_gallery_images SET filesize_upload=17,filesize_medium=18,filesize_cache=19')
            query = 'SELECT filesize_upload,filesize_medium,filesize_cache FROM g_gallery_images WHERE image_id=?'
            f.login(acp=True)
            form = f.acp('core', 'overview').get_element_by_id('action_stats_form')
            doc = f.submit(form, action_stats='Run')
            stop = f.board / 'pause-sizes'
            stop.touch()
            doc = confirm(f, doc)
            self.assertEqual(f.sql(query, first).fetchone(), (0, 0, 0))
            self.assertEqual(f.sql(query, second).fetchone(), (17, 18, 19))
            url = doc.xpath('//meta[@http-equiv="refresh"]/@content')[0].split('url=', 1)[1]
            self.assertIn('after=1', url)
            # With the end ID now gone, the second deadline falls on the very
            # last row. There should be no empty continuation to a third page.
            f.sql('DELETE FROM g_gallery_images WHERE image_id=?', third)
            removed.unlink()
            doc = f.visit('adm/index.php?' + urlsplit(url).query)
            stop.unlink()
            self.assertFalse(doc.xpath('//meta[@http-equiv="refresh"]'))
            self.assertTrue(doc.xpath('//form[@id="action_stats_form"]'))
            self.assertEqual(f.sql(query, second).fetchone(), (present.stat().st_size, 0, 0))

    def test_concurrent_moderation_counts_only_the_request_that_changed_visibility(self):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            album = new_contest(f, int(time.time()) - 300000)
            f.sql('UPDATE g_gallery_contests SET contest_marked=0')
            photo, _ = f.photo(album, status=0)
            f.sql('UPDATE g_gallery_images SET image_comments=3')
            f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',0)")
            f.config('album_images', 1)
            f.purge()
            # One request wins the last slot while the other is waiting to
            # begin its transaction. The loser must report zero, not quota.
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = "return $this->dbo->exec('BEGIN IMMEDIATE');"
            self.assertEqual(source.count(marker), 1)
            driver.write_text(source.replace(marker, """
                if (!empty($GLOBALS['pause_moderator'])) {
                    $socket = stream_socket_client('tcp://127.0.0.1:' . $GLOBALS['pause_moderator']);
                    unset($GLOBALS['pause_moderator']);
                    stream_set_timeout($socket, 15);
                    fread($socket, 1);
                    fclose($socket);
                }
            """ + marker))

            def moderate(action, pause=False):
                result = php(f.board, '-r', """
                    define('IN_PHPBB', true);
                    $phpbb_root_path = './';
                    $phpEx = 'php';
                    require 'common.php';
                    $user->data['user_id'] = 2;
                    $image = $phpbb_container->get('phpbbgallery.core.image');
                    $GLOBALS['pause_moderator'] = (int) $argv[4];
                    echo json_encode($image->{$argv[1]}(array((int) $argv[2]), (int) $argv[3]));
                """, action, str(photo), str(album), str(gate.getsockname()[1] if pause else 0), check=False)
                return result.stdout.strip()

            for action, status in [('approve_images', 1), ('unapprove_images', 0), ('lock_images', 2)]:
                with self.subTest(action=action):
                    first = pool.submit(moderate, action, True)
                    channel, _ = gate.accept()
                    with channel:
                        self.assertEqual(moderate(action), '1')
                        self.assertFalse(first.done())
                    self.assertEqual(first.result(), '0')
                    expected = int(status != 0)
                    self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), status)
                    self.assertEqual(f.value('SELECT contest_first FROM g_gallery_contests'), photo if status == 1 else 0)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log WHERE log_action=?', action.split('_')[0]), 1)
                    self.assertEqual(int(setting(f, 'num_images')), expected)
                    self.assertEqual(int(setting(f, 'num_comments')), expected * 3)
                    self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), expected)

    def test_shared_cache_cannot_keep_precommit_counts(self):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            album = f.album()
            photo, _ = f.photo(album, status=0)
            f.sql('UPDATE g_gallery_images SET image_comments=3')
            f.purge()
            start = """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $user->data['user_id'] = 2;
            """

            def totals():
                return php(f.board, '-r', start + """
                    $cache->unload();
                    echo $config['phpbb_gallery_num_images'], '/', $config['phpbb_gallery_num_comments'];
                """).stdout.strip()

            # A second reader can rebuild the shared cache while the caller
            # still holds the transaction that changed the totals.
            self.assertEqual(totals(), '0/0')
            writer = pool.submit(php, f.board, '-r', start + """
                $db->sql_transaction('begin');
                $image = $phpbb_container->get('phpbbgallery.core.image');
                $changed = $image->approve_images([(int) $argv[1]], (int) $argv[2]);
                $cache->save();
                $socket = stream_socket_client('tcp://127.0.0.1:' . $argv[3]);
                stream_set_timeout($socket, 15);
                fread($socket, 1);
                fclose($socket);
                $db->sql_transaction('commit');
                echo $changed;
            """, str(photo), str(album), str(gate.getsockname()[1]))
            channel, _ = gate.accept()
            with channel:
                self.assertEqual(totals(), '0/0')
                self.assertFalse(writer.done())
            self.assertEqual(writer.result().stdout.strip(), '1')
            self.assertEqual((setting(f, 'num_images'), setting(f, 'num_comments')), ('1', '3'))
            self.assertEqual(totals(), '1/3')

    def test_stats_repair_preserves_unavailable_directories(self):
        with fresh(self.template) as f:
            album = f.album()
            f.photo(album)
            f.sql('UPDATE g_gallery_images SET filesize_upload=17,filesize_medium=18,filesize_cache=19')
            f.login(acp=True)
            source = f.source
            offline = source.with_name('offline')
            source.rename(offline)
            with denied_access(source.with_name('medium'), read=True):
                form = f.acp('core', 'overview').get_element_by_id('action_stats_form')
                confirm(f, f.submit(form, action_stats='Run'))
                self.assertEqual(f.status, 200)
                self.assertEqual(f.sql('SELECT filesize_upload,filesize_medium,filesize_cache FROM g_gallery_images').fetchone(),
                                 (17, 18, 0))
                self.assertFalse(source.exists())

    def test_moderation_rollback_keeps_visibility_credits_and_logs_together(self):
        with fresh(self.template) as f:
            album = f.album()
            photo, _ = f.photo(album, status=0)
            f.sql('UPDATE g_gallery_images SET image_comments=3')
            f.sql('DELETE FROM g_gallery_users WHERE user_id=2')
            f.sql("""CREATE TRIGGER reject_member BEFORE INSERT ON g_gallery_users
                     BEGIN SELECT RAISE(FAIL,'insert failed'); END""")
            for nested in ('no', 'failure', 'yes'):
                if nested == 'yes':
                    f.sql('DROP TRIGGER reject_member')
                result = php(f.board, '-r', """
                    define('IN_PHPBB', true);
                    $phpbb_root_path = './';
                    $phpEx = 'php';
                    require 'common.php';
                    $user->data['user_id'] = 2;
                    if ($argv[3] !== 'no') { $db->sql_transaction('begin'); }
                    $phpbb_container->get('phpbbgallery.core.image')->lock_images(array((int) $argv[1]), (int) $argv[2]);
                    if ($phpbb_container->get('dbal.conn.driver')->return_on_error) { exit('unexpected error mode'); }
                    if ($argv[3] === 'failure' && $db->get_transaction()) { exit('unexpected transaction'); }
                    if ($argv[3] === 'yes') {
                        if (!$db->get_transaction()) { exit('unexpected commit'); }
                        $db->sql_transaction('rollback');
                    }
                    echo 'done';
                """, str(photo), str(album), nested)
                self.assertTrue(result.stdout.endswith('done'), result.stdout[-800:])
                self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 0)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_users WHERE user_id=2'), 0)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log'), 0)
                self.assertEqual((setting(f, 'num_images'), setting(f, 'num_comments')), ('0', '0'))

    def test_concurrent_deletion_counts_a_photo_and_its_comments_once(self):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            album = f.album()
            photo, target = f.photo(album, 'Target')
            other, keep = f.photo(album, 'Keep')
            f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',2)")
            f.config('num_images', 2)
            f.config('num_comments', 6)
            f.sql('UPDATE g_gallery_images SET image_comments=3')
            for key in (photo, other):
                for _ in range(3):
                    f.sql("INSERT INTO g_gallery_comments(comment_image_id,comment_user_id,comment_username,comment) "
                          "VALUES(?,2,'admin','text')", key)
            f.purge()

            def check(remaining):
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), remaining)
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_comments'), remaining * 3)
                self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), remaining)
                self.assertEqual(int(setting(f, 'num_images')), remaining)
                self.assertEqual(int(setting(f, 'num_comments')), remaining * 3)
                self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), remaining)
                self.assertEqual(target.exists(), remaining == 2)
                self.assertTrue(keep.exists())

            # Let the second process delete after the first read its candidates.
            # The first must then accept zero affected rows without decrementing.
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = 'return @$query_id->finalize();'
            self.assertEqual(source.count(marker), 1)
            driver.write_text(source.replace(marker, """
                $done = @$query_id->finalize();
                if (!empty($GLOBALS['pause_delete']) &&
                    str_contains($this->last_query_text, 'image_filename, image_status, image_user_id, image_comments')) {
                    $socket = stream_socket_client('tcp://127.0.0.1:' . $GLOBALS['pause_delete']);
                    stream_set_timeout($socket, 15);
                    unset($GLOBALS['pause_delete']);
                    fread($socket, 1);
                    fclose($socket);
                }
                return $done;
            """))

            def delete(pause=False):
                result = php(f.board, '-r', """
                    define('IN_PHPBB', true);
                    $phpbb_root_path = './';
                    $phpEx = 'php';
                    require 'common.php';
                    $user->data['user_id'] = 2;
                    $db->sql_return_on_error(true);
                    $GLOBALS['pause_delete'] = (int) $argv[3];
                    $phpbb_container->get('phpbbgallery.core.moderate')->delete_images([(int) $argv[1]], [], (int) $argv[2]);
                    echo 'done';
                """, str(photo), str(album), str(gate.getsockname()[1] if pause else 0), check=False)
                self.assertTrue(result.stdout.endswith('done'), result.stdout[-800:])

            for write in ('DELETE ON g_gallery_images', 'DELETE ON g_gallery_comments',
                          'UPDATE OF user_images ON g_gallery_users', 'UPDATE OF config_value ON g_config '
                          "WHEN OLD.config_name='phpbb_gallery_num_images'"):
                with self.subTest(write=write):
                    f.sql(f"CREATE TRIGGER reject_delete BEFORE {write} "
                          "BEGIN SELECT RAISE(FAIL,'photo deletion failed'); END")
                    delete()
                    check(2)
                    f.sql('DROP TRIGGER reject_delete')
            first = pool.submit(delete, True)
            channel, _ = gate.accept()
            with channel:
                delete()
                check(1)
                self.assertFalse(first.done())
            first.result()
            check(1)

    def test_two_confirmed_disapprovals_log_and_report_one_deletion(self):
        for action in ('disapprove', 'delete'):
            with self.subTest(action=action):
                self.check_concurrent_removal(action)

    def check_concurrent_removal(self, action):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1,m_delete=1')
            if action == 'delete':
                photo, path = f.photo(album, 'Target', 3, 'Artist')
                f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(3,'',1)")
                f.config('num_images', 1)
            else:
                photo, path = f.photo(album, 'Target', status=0)
            f.login()
            # Pause the first confirmed request before the transactional removal.
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = 'return @$query_id->finalize();'
            self.assertEqual(source.count(marker), 1)
            driver.write_text(source.replace(marker, """
                $done = @$query_id->finalize();
                if (str_contains($this->last_query_text, 'image_filename, image_status, image_user_id, image_comments') &&
                    is_file('pause-deletion')) {
                    $socket = stream_socket_client('tcp://127.0.0.1:' . file_get_contents('pause-deletion'));
                    unlink('pause-deletion');
                    stream_set_timeout($socket, 15);
                    fread($socket, 1);
                    fclose($socket);
                }
                return $done;
            """))

            def remove(browser):
                if action == 'delete':
                    return confirm(browser, browser.visit(f'app.php/gallery/image/{photo}/delete')).text_content()
                doc = browser.visit(f'app.php/gallery/moderate/album/{album}/approve',
                                    {f'approval[{album}][]': photo, 'action[disapprove]': '1'})
                return confirm(browser, doc).text_content()

            with server(f.board) as (base, logs):
                other = Forum(f.board, base, logs)
                self.addCleanup(other.db.close)
                for cookie in f.cookies.cookiejar:
                    other.cookies.cookiejar.set_cookie(cookie)
                (f.board / 'pause-deletion').write_text(str(gate.getsockname()[1]))
                first = pool.submit(remove, other)
                channel, _ = gate.accept()
                with channel:
                    self.assertIn('Image deleted' if action == 'delete' else '1 image disapproved', remove(f))
                    self.assertFalse(first.done())
                late = first.result()
            self.assertFalse(path.exists())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log WHERE log_action=?', action), 1)
            if action == 'delete':
                self.assertIn('Image not deleted', late)
                self.assertEqual(int(setting(f, 'num_images')), 0)
                self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=3'), 0)
            else:
                self.assertIn('No images disapproved', late)

    def test_album_rollback_retracts_disapproval_notification(self):
        with fresh(self.template) as f:
            album = f.album()
            photo, path = f.photo(album, 'Pending', status=0)
            result = php(f.board, '-r', """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $user->session_begin();
                $auth->acl($user->data);
                $user->setup();
                $type = $phpbb_container->get('phpbbgallery.core.notification.image_not_approved');
                if ($type->get_email_template() !== false) { exit('unexpected mail template'); }
                $db->sql_transaction('begin');
                $deferred = [];
                $errors = $phpbb_container->get('phpbbgallery.core.album.manage')->delete_album_content(
                    (int) $argv[1], true, $deferred);
                if ($errors || !$db->get_transaction() || !$deferred) { exit('unexpected result'); }
                $result = $db->sql_query("SELECT COUNT(*) AS notices FROM g_notifications n
                    JOIN g_notification_types t ON t.notification_type_id=n.notification_type_id
                    WHERE notification_type_name='phpbbgallery.core.notification.image_not_approved'
                    AND item_id = " . (int) $argv[2]);
                echo $db->sql_fetchfield('notices');
                $db->sql_freeresult($result);
                $db->sql_transaction('rollback');
            """, str(album), str(photo))
            self.assertEqual(result.stdout.strip(), '1')
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_notifications WHERE item_id=?', photo), 0)
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_id=?', photo), 1)
            self.assertTrue(path.exists())

    def test_overview_counts_only_changes_and_reports_file_removal_errors(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1,m_delete=1')
            first, target = f.photo(album, 'Target')
            second, keep = f.photo(album, 'Keep')
            f.config('num_images', 2)
            f.login()
            f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',2)")

            def perform(action, ids):
                doc = f.visit(f'app.php/gallery/moderate/album/{album}/overview',
                              {'action[]': ids, 'select_action': action})
                form = next(x for x in doc.forms if x.xpath('.//input[@name="confirm"]'))
                value = form.xpath('.//input[@name="confirm"]/@value')[0]
                return f.submit(form, **{'action[]': ids, 'confirm': value}).text_content()

            self.assertIn('1 image locked', perform('lock', [first]))
            self.assertIn('No images locked', perform('lock', [first]))
            self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_log WHERE log_action='lock'"), 1)
            f.sql(f"""CREATE TRIGGER skip_busy_photo BEFORE DELETE ON g_gallery_images
                      WHEN OLD.image_id={second} BEGIN SELECT RAISE(IGNORE); END""")
            self.assertIn('1 image deleted', perform('delete', [first, second]))
            self.assertFalse(target.exists())
            self.assertTrue(keep.exists())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 1)
            self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 1)
            self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 1)
            self.assertIn('No images deleted', perform('delete', [second]))
            f.sql('DROP TRIGGER skip_busy_photo')
            with denied_access(f.source):
                error = perform('delete', [second])
            self.assertIn('no write access', error)
            self.assertNotIn('1 image deleted', error)
            self.assertTrue(keep.exists())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_id=?', second), 1)
            self.assertEqual(f.value('SELECT album_images FROM g_gallery_albums'), 1)
            self.assertEqual(int(setting(f, 'num_images')), 1)

    def refuse_unlink(self, f, path):
        # Simulate the disk refusing unlink after the preflight and database commit.
        service = f.board / 'ext/phpbbgallery/core/file/file.php'
        source = service.read_text()
        marker = 'namespace phpbbgallery\\core\\file;'
        self.assertEqual(source.count(marker), 1)
        service.write_text(source.replace(marker, marker + """
            function unlink($path) {
                if (basename($path) === '%s') {
                    return false;
                }
                return \\unlink($path);
            }
        """ % path.name))

    def test_disapproval_logs_committed_removal_even_when_unlink_fails(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1')
            photo, path = f.photo(album, 'Pending', status=0)
            self.refuse_unlink(f, path)
            f.login()
            route = f'app.php/gallery/moderate/album/{album}/approve'
            selection = {f'approval[{album}][]': photo, 'action[disapprove]': '1'}
            error = confirm(f, f.visit(route, selection))
            self.assertIn('could not be removed', error.text_content())
            self.assertIn('1 image disapproved', error.text_content())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
            self.assertTrue(path.is_file())
            logs = f.sql("SELECT album, description FROM g_gallery_log WHERE log_action='disapprove'").fetchall()
            self.assertEqual(len(logs), 1)
            self.assertEqual(logs[0][0], album)
            self.assertIn(path.name, logs[0][1])

    def test_denied_or_outdated_disapproval_keeps_the_photo_and_log_intact(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1')
            photo, path = f.photo(album, 'Pending', status=0)
            f.login()
            route = f'app.php/gallery/moderate/album/{album}/approve'
            selection = {f'approval[{album}][]': photo, 'action[disapprove]': '1'}
            with denied_access(f.source):
                error = confirm(f, f.visit(route, selection))
            self.assertIn('no write access', error.text_content())
            self.assertEqual(f.value('SELECT image_status FROM g_gallery_images WHERE image_id=?', photo), 0)
            pending = f.visit(route, selection)
            # Another moderator approved the photo while the confirmation was open.
            f.sql('UPDATE g_gallery_images SET image_status=1 WHERE image_id=?', photo)
            doc = confirm(f, pending)
            self.assertIn('No images disapproved', doc.text_content())
            self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_log WHERE log_action='disapprove'"), 0)
            self.assertEqual(f.value('SELECT image_status FROM g_gallery_images WHERE image_id=?', photo), 1)
            self.assertTrue(path.exists())

    def test_global_approval_reports_each_full_album_without_skipping_others(self):
        for full_first in (True, False):
            with self.subTest(full_first=full_first), fresh(self.template) as f:
                available = f.album('Has space')
                full = f.album('Full &amp; final', left=3, right=4)
                f.role(available)
                f.role(full)
                f.sql('UPDATE g_gallery_roles SET m_status=1')
                f.config('album_images', 1)
                f.config('num_images', 1)
                eligible, _ = f.photo(available, 'Eligible', status=0)
                blocked, _ = f.photo(full, 'Blocked', status=0)
                f.photo(full, 'Existing')
                f.login()
                f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',1)")

                route = 'app.php/gallery/moderate/approve'
                order = [(full, blocked), (available, eligible)]
                if not full_first:
                    order.reverse()
                fields = {f'approval[{album}][]': photo for album, photo in order}
                pending = f.visit(route, {**fields, 'action[approve]': '1'})
                self.assertEqual(pending.xpath('//input[starts-with(@name,"approval[")]/@name'), list(fields))
                page = confirm(f, pending)
                self.assertEqual(f.status, 200)
                states = dict(f.sql('SELECT image_id,image_status FROM g_gallery_images'))
                self.assertEqual((states[eligible], states[blocked]), (1, 0))
                message = page.get_element_by_id('page-body').text_content()
                self.assertIn('1 image approved', message)
                self.assertIn('Full & final', message)
                self.assertIn('reached the quota', message)

                # A single full album still returns the original quota message.
                single = confirm(f, f.visit(route, {f'approval[{full}][]': blocked, 'action[approve]': '1'}))
                self.assertIn('reached the quota', single.text_content())
                self.assertNotIn('No images approved', single.text_content())
                self.assertEqual(list(f.sql("SELECT album,image FROM g_gallery_log WHERE log_action='approve'")),
                                 [(available, eligible)])
                self.assertEqual(dict(f.sql('SELECT album_id,album_images FROM g_gallery_albums')),
                                 {available: 1, full: 1})
                self.assertEqual(int(setting(f, 'num_images')), 2)
                self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 2)

    def test_edit_moves_photo_and_metadata_together_or_keeps_both(self):
        with fresh(self.template) as f:
            album = f.album('Public')
            personal = f.album('admin', left=3, right=4)
            f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id=?', personal)
            f.role(album)
            f.role(system=-2)
            f.sql('UPDATE g_gallery_roles SET m_move=1,m_edit=1')
            f.sql("""INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images,personal_album_id)
                     VALUES(2,'',1,?)""", personal)
            key, path = f.photo(album, 'Original')
            original = path.read_bytes()
            f.login()
            uri = f'app.php/gallery/image/{key}/edit'

            def move():
                form = f.visit(uri).get_element_by_id('postform')
                return f.submit(form, **{'image_name[0]': 'Changed', 'move_to_personal': '1', 'submit': 'Submit'})

            f.sql("INSERT INTO g_gallery_reports(report_image_id,report_album_id,report_note) VALUES(?,?,'note')", key, album)
            for column, table, failure in (('image_album_id', 'images', 'IGNORE'),
                                           ('image_album_id', 'images', "ABORT,'move refused'"),
                                           ('report_album_id', 'reports', "ABORT,'report move refused'")):
                with self.subTest(table=table, failure=failure):
                    f.sql(f'''CREATE TRIGGER refused BEFORE UPDATE OF {column} ON g_gallery_{table}
                              BEGIN SELECT RAISE({failure}); END''')
                    page = move()
                    f.sql('DROP TRIGGER refused')
                    self.assertEqual(f.status, 200)
                    self.assertIn('SQL error', page.text_content())
                    self.assertEqual(f.sql('SELECT image_album_id,image_name FROM g_gallery_images').fetchone(),
                                     (album, 'Original'))
                    self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_log WHERE log_action='move'"), 0)
                    self.assertEqual(f.value('SELECT report_album_id FROM g_gallery_reports'), album)
                    self.assertEqual(path.read_bytes(), original)
            # The MCP disables the source in both pickers. A valid destination
            # can still become the current album before the moderator confirms.
            single = f'app.php/gallery/moderate/image/{key}/move'
            overview = f'app.php/gallery/moderate/album/{album}/overview'
            selection = {'select_action': 'move', 'action[]': key}
            for picker in (f.visit(single), f.visit(overview, selection)):
                self.assertEqual(picker.xpath('//select[@name="moving_target"]/option[@disabled]/@value'),
                                 [str(album)])
            same = f.visit(overview, dict(selection, moving_target=album))
            self.assertIn('No images were moved.', same.text_content())
            pending = f.visit(single, {'moving_target': personal})
            self.assertTrue(pending.xpath('//input[@name="confirm"]'))
            move()
            stale = confirm(f, pending)
            self.assertIn('No images were moved.', stale.text_content())
            self.assertEqual(path.read_bytes(), original)
            self.assertEqual(f.sql('SELECT image_album_id,image_name FROM g_gallery_images').fetchone(),
                             (personal, 'Changed'))
            self.assertEqual(f.value('SELECT report_album_id FROM g_gallery_reports'), personal)
            self.assertEqual(dict(f.sql('SELECT album_id,album_images FROM g_gallery_albums')), {album: 0, personal: 1})
            self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_log WHERE log_action='move'"), 1)

    def test_single_delete_logs_removal_when_disk_fails_after_commit(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_delete=1')
            key, path = f.photo(album, 'Artist', 3, 'Artist')
            f.config('num_images', 1)
            f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(3,'',1)")
            self.refuse_unlink(f, path)
            f.login()
            route = f'app.php/gallery/image/{key}/delete'
            query = "SELECT album,image FROM g_gallery_log WHERE log_action='delete'"
            with denied_access(f.source):
                error = confirm(f, f.visit(route))
            self.assertIn('no write access', error.text_content())
            self.assertEqual(list(f.sql(query)), [])
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 1)
            error = confirm(f, f.visit(route))
            self.assertTrue(path.is_file())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
            self.assertEqual(list(f.sql(query)), [(album, key)])
            self.assertIn('could not be removed', error.text_content())
            self.assertEqual(int(setting(f, 'num_images')), 0)
            self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=3'), 0)

    def test_global_moderation_reports_database_failure_and_processes_other_albums(self):
        for action in ('approve', 'disapprove'):
            with self.subTest(action=action), fresh(self.template) as f:
                albums = [f.album(title, left=2*i+1, right=2*i+2)
                          for i, title in enumerate(('First', 'Unavailable', 'Last'))]
                fields = {}
                paths = []
                for i, album in enumerate(albums):
                    f.role(album)
                    key, path = f.photo(album, 'Test%d' % i, status=0)
                    fields[f'approval[{album}][]'] = key
                    paths.append(path)
                f.sql('UPDATE g_gallery_roles SET m_status=1')
                f.login()
                f.sql("""CREATE TRIGGER deny_lock BEFORE UPDATE OF album_images ON g_gallery_albums
                    WHEN OLD.album_name='Unavailable' BEGIN SELECT RAISE(ABORT,'album unavailable'); END""")
                route = 'app.php/gallery/moderate/approve'
                result = confirm(f, f.visit(route, {**fields, f'action[{action}]': '1'}))
                message = result.get_element_by_id('page-body').text_content()
                self.assertEqual(f.status, 200)
                self.assertIn('Unavailable', message)
                self.assertIn('SQL error', message)
                self.assertNotIn('no write access', message)
                self.assertNotIn('quota', message)
                self.assertIn('2 images %sd' % action, message)
                states = dict(f.sql('SELECT image_album_id,image_status FROM g_gallery_images'))
                self.assertEqual(states, dict(zip(albums, [1, 0, 1])) if action == 'approve' else {albums[1]: 0})
                self.assertEqual([p.exists() for p in paths], [action == 'approve', True, action == 'approve'])
                self.assertEqual(sorted(row[0] for row in f.sql('SELECT album FROM g_gallery_log WHERE log_action=?', action)),
                                 [albums[0], albums[2]])

    def test_moderation_database_error_is_not_an_empty_success(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1,m_delete=1')
            key, path = f.photo(album, 'Original')
            f.config('num_images', 1)
            f.login()
            f.sql("""CREATE TRIGGER deny_lock BEFORE UPDATE OF album_images ON g_gallery_albums
                     BEGIN SELECT RAISE(ABORT,'album unavailable'); END""")
            for action in ('lock', 'unapprove', 'delete'):
                with self.subTest(action=action):
                    doc = f.visit(f'app.php/gallery/moderate/album/{album}/overview',
                                  {'action[]': [key], 'select_action': action})
                    form = next(x for x in doc.forms if x.xpath('.//input[@name="confirm"]'))
                    value = form.xpath('.//input[@name="confirm"]/@value')[0]
                    error = f.submit(form, **{'action[]': [key], 'confirm': value})
                    self.assertEqual(f.status, 200)
                    self.assertIn('SQL error', error.text_content())
                    self.assertNotIn('no write access', error.text_content())
                    self.assertNotIn('quota', error.text_content())
                    self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 1)
                    self.assertTrue(path.is_file())
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log'), 0)

    def test_individual_moderation_updates_album_author_and_global_visibility(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1')
            photo, path = f.photo(album, 'Artist', 3, 'Artist', status=0)
            f.sql('DELETE FROM g_gallery_users WHERE user_id=3')
            f.login()
            link = f'app.php/gallery/moderate/image/{photo}/'
            credits = 'SELECT user_images FROM g_gallery_users WHERE user_id=3'
            # The first publication inserts the author record. The following
            # counter write must still return an error to the moderator.
            f.sql("""CREATE TRIGGER reject_config BEFORE UPDATE OF config_value ON g_config
                     WHEN OLD.config_name='phpbb_gallery_num_images' BEGIN SELECT RAISE(FAIL,'denied counter'); END""")
            # A caller that owns the transaction must retain its DBAL error
            # mode after the author INSERT, including on the next failed write.
            with self.subTest(action='outer transaction'):
                result = php(f.board, '-r', """
                    define('IN_PHPBB', true);
                    $phpbb_root_path = './';
                    $phpEx = 'php';
                    require 'common.php';
                    $user->data['user_id'] = 2;
                    $db->sql_return_on_error(true);
                    $db->sql_transaction('begin');
                    $image = $phpbb_container->get('phpbbgallery.core.image');
                    $changed = $image->lock_images(array((int) $argv[1]), (int) $argv[2]);
                    echo json_encode(array($changed, $db->get_transaction(),
                        $phpbb_container->get('dbal.conn.driver')->return_on_error));
                """, str(photo), str(album))
                self.assertEqual(result.stdout.strip(), '[null,false,true]')
                self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 0)
                self.assertIsNone(f.sql(credits).fetchone())
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log'), 0)
            failure = confirm(f, f.visit(link + 'approve'))
            f.sql('DROP TRIGGER reject_config')
            with self.subTest(action='counter error'):
                self.assertEqual(f.status, 200)
                self.assertIn('SQL error', failure.text_content())
                self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log'), 0)
                self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), 0)
                self.assertIsNone(f.sql(credits).fetchone())
                self.assertEqual(int(setting(f, 'num_images')), 0)
            for action, status, message in [('approve', 1, '1 image approved'),
                                            ('unapprove', 0, '1 image waiting for approval'),
                                            ('lock', 2, '1 image locked'),
                                            ('approve', 1, '1 image approved')]:
                with self.subTest(action=action, status=status):
                    doc = confirm(f, f.visit(link + action))
                    self.assertEqual(f.status, 200)
                    self.assertIn(message, doc.text_content())
                    self.assertTrue(path.is_file())
                    self.assertEqual(f.value('SELECT image_status FROM g_gallery_images'), status)
                    visible = int(status != 0)
                    self.assertEqual(f.value(credits), visible)
                    self.assertEqual(int(setting(f, 'num_images')), visible)
                    self.assertEqual(f.sql('SELECT album_images,album_images_real FROM g_gallery_albums').fetchone(),
                                     (visible, 1))

    def test_approval_and_removal_credit_each_author_once(self):
        with fresh(self.template) as f:
            album = f.album()
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1,m_delete=1')
            keys = [f.photo(album, 'Photo%d' % i, uid, name, status=0)[0]
                    for i, (uid, name) in enumerate(((2, 'admin'), (3, 'Artist'), (3, 'Artist')))]
            f.sql('UPDATE g_gallery_images SET image_comments=image_id')
            f.login()
            for uid in (2, 3):
                f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(?,'',0)", uid)
            for action in ('approve', 'delete'):
                doc = f.visit(f'app.php/gallery/moderate/album/{album}/overview',
                              {'action[]': keys, 'select_action': action})
                form = next(x for x in doc.forms if x.xpath('.//input[@name="confirm"]'))
                value = form.xpath('.//input[@name="confirm"]/@value')[0]
                f.submit(form, **{'action[]': keys, 'confirm': value})
                self.assertEqual(f.status, 200)
                credited = int(action == 'approve')
                self.assertEqual(dict(f.sql('SELECT user_id,user_images FROM g_gallery_users WHERE user_id IN (2,3)')),
                                 {2: credited, 3: 2 * credited})
                self.assertEqual(int(setting(f, 'num_images')), 3 * credited)
                self.assertEqual(int(setting(f, 'num_comments')), sum(keys) * credited)

    def test_batch_disapproval_reports_late_file_failure_and_finishes_next_album(self):
        with fresh(self.template) as f:
            first = f.album('First')
            second = f.album('Last', left=3, right=4)
            for album in (first, second):
                f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_status=1')
            denied, leftover = f.photo(first, 'Pending', status=0)
            allowed, removed = f.photo(second, 'Other', status=0)
            self.refuse_unlink(f, leftover)
            f.login()
            selection = {f'approval[{first}][]': denied, f'approval[{second}][]': allowed,
                         'action[disapprove]': '1'}
            doc = confirm(f, f.visit('app.php/gallery/moderate/approve', selection))
            message = doc.get_element_by_id('page-body').text_content()
            self.assertIn('2 images disapproved', message)
            self.assertIn('First', message)
            self.assertIn('could not be removed', message)
            self.assertTrue(leftover.is_file())
            self.assertFalse(removed.exists())
            self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
            self.assertEqual(list(f.sql("SELECT album FROM g_gallery_log WHERE log_action='disapprove' ORDER BY album")),
                             [(first,), (second,)])

    def test_moderation_preserves_the_callers_dbal_error_mode(self):
        with fresh(self.template) as f:
            source = f.album('Source')
            target = f.album('Target', left=3, right=4)

            def exercise(action, mode, nested, reject):
                name = f'{action}-{mode}-{nested}-{reject}'
                photo, path = f.photo(source, name)
                if reject:
                    write = {'move': 'UPDATE OF image_album_id', 'lock': 'UPDATE OF image_status',
                             'delete': 'DELETE'}[action]
                    f.sql(f"""CREATE TRIGGER reject_{photo} BEFORE {write} ON g_gallery_images
                              WHEN OLD.image_id={photo} BEGIN SELECT RAISE(FAIL,'denied write'); END""")
                result = php(f.board, '-r', """
                    define('IN_PHPBB', true);
                    $phpbb_root_path = './';
                    $phpEx = 'php';
                    require 'common.php';
                    $user->data['user_id'] = 2;
                    $image = $phpbb_container->get('phpbbgallery.core.image');
                    $driver = $phpbb_container->get('dbal.conn.driver');
                    $db->sql_return_on_error((bool) $argv[5]);
                    if ($argv[6]) { $db->sql_transaction('begin'); }
                    $ids = [(int) $argv[1]];
                    $album = (int) $argv[2];
                    switch ($argv[4]) {
                        case 'move':
                            $ok = $image->move_image($ids, (int) $argv[3], $album);
                            break;
                        case 'lock':
                            $ok = $image->lock_images($ids, $album) === 1;
                            break;
                        case 'delete':
                            $ok = $phpbb_container->get('phpbbgallery.core.moderate')->delete_images($ids, [], $album);
                            break;
                        case 'defer':
                            $ok = $image->delete_images($ids, [], false, true);
                            break;
                    }
                    echo json_encode([$ok, $driver->return_on_error, $db->get_transaction()]);
                    if ($db->get_transaction()) { $db->sql_transaction('rollback'); }
                """, str(photo), str(source), str(target), action, str(int(mode)), str(int(nested)))
                # DBAL rolls back a failed statement. A nested moderator cannot
                # unlink files, but an album deletion may defer them to commit.
                success = not reject and not (nested and action == 'delete')
                self.assertTrue(result.stdout.startswith('['), result.stdout[-900:])
                self.assertEqual(json.loads(result.stdout), [success, mode, nested and not reject])
                committed = success and not nested
                self.assertEqual(path.is_file(), not (committed and action == 'delete'))
                row = f.sql('SELECT image_album_id,image_status FROM g_gallery_images WHERE image_id=?', photo).fetchone()
                expected = {'move': (target, 1), 'lock': (source, 2), 'delete': None}
                self.assertEqual(row, expected[action] if committed else (source, 1))
                if action == 'move':
                    logs = f.sql("SELECT description FROM g_gallery_log WHERE log_action='move' AND image=?", photo)
                    self.assertEqual([json.loads(r[0]) for r in logs],
                                     [['LOG_GALLERY_MOVED', name, 'Target']] if committed else [])

            for action in ('move', 'lock', 'delete', 'defer'):
                for mode in (False, True):
                    for nested in ([True] if action == 'defer' else [False, True]):
                        with self.subTest(action=action, mode=mode, nested=nested):
                            exercise(action, mode, nested, False)
                        if not nested or action == 'move':
                            with self.subTest(action=action, mode=mode, nested=nested, reject=True):
                                exercise(action, mode, nested, True)
