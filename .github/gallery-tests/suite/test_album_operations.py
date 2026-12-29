"""ACP and moderator requests on a disposable board, including a concurrent cache reader."""
from concurrent.futures import ThreadPoolExecutor
import json
from pathlib import Path
import socket
import tempfile
import time
import unittest

from PIL import Image

from lab import denied_access, fresh, install, jpeg, php
from test_albums import album_form, setting
from web import new_contest


def cached_albums(f, pause=0):
    # Each read starts a new PHP process, sharing only the board and persistent cache.
    result = php(f.board, '-r', """
        define('IN_PHPBB', true);
        $phpbb_root_path = './';
        $phpEx = 'php';
        require 'common.php';
        if ($argv[1]) {
            $cache->destroy('_albums');
            $GLOBALS['pause_reader'] = (int) $argv[1];
        }
        echo json_encode(array_keys($phpbb_container->get('phpbbgallery.core.cache')->get_albums()));
    """, str(pause))
    return json.loads(result.stdout)


class AlbumOperationsTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.template = install(Path(directory.name))

    def test_translated_album_removal_log_keeps_each_destination(self):
        # The log passes the photo destination, child destination and removed
        # album, in that order. Translators can reorder the placeholders.
        result = php(self.template, '-r', """
            define('IN_PHPBB', true);
            $logs = [];
            foreach (glob('ext/phpbbgallery/core/language/*/info_acp_gallery_logs.php') as $path) {
                $lang = [];
                require $path;
                $logs[basename(dirname($path))] = sprintf($lang['LOG_ALBUM_DEL_MOVE_IMAGES_MOVE_ALBUMS'],
                    'photo-target', 'child-target', 'deleted-album');
            }
            echo json_encode($logs);
        """)
        logs = json.loads(result.stdout)
        self.assertIn('de', logs)
        for language, text in logs.items():
            with self.subTest(language=language):
                for name in ('photo-target', 'child-target', 'deleted-album'):
                    self.assertEqual(text.count(name), 1, text)

    def test_unconfirmed_rollback_warns_in_the_acp_and_the_server_log(self):
        with fresh(self.template) as f:
            target = f.album('Target')
            _, path = f.photo(target, 'Photo')
            before = path.read_bytes()
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            # Throw from the tree after the photo row has been removed.
            query = '$this->last_query_text = $query;'
            self.assertEqual(source.count(query), 1)
            source = source.replace(query, r"""
                $tree = dirname(__DIR__, 3) . '/tree-error';
                if (strpos($query, 'DELETE FROM g_gallery_albums') === 0 && is_file($tree)) {
                    unlink($tree);
                    throw new \RuntimeException('Tree interrupted');
                }
            """ + query)
            marker = "return @$this->dbo->exec('ROLLBACK');"
            self.assertEqual(source.count(marker), 1)
            driver.write_text(source.replace(marker, r"""
                $signal = dirname(__DIR__, 3) . '/stop-rollback';
                if (is_file($signal)) {
                    $mode = file_get_contents($signal);
                    unlink($signal);
                    if ($mode === 'double-exception') {
                        file_put_contents($signal, 'exception');
                    }
                    if ($mode === 'exception' || $mode === 'double-exception') {
                        throw new \RuntimeException('Rollback interrupted');
                    }
                    if ($mode === 'lost-reply') {
                        $this->dbo->exec('ROLLBACK');
                    }
                    return false;
                }
            """ + marker))
            f.login(acp=True)
            signal = f.board / 'stop-rollback'
            for mode in ('refused', 'lost-reply', 'exception', 'double-exception'):
                with self.subTest(mode=mode), denied_access(f.source):
                    form = album_form(f, 'delete', target)
                    signal.write_text(mode)
                    doc = f.submit(form, action_images='delete', update='Submit')
                    self.assertFalse(signal.exists())
                    if mode == 'double-exception':
                        self.assertEqual(f.status, 503)
                    warning = 'Could not confirm the database rollback'
                    if mode == 'exception':
                        # The second attempt did confirm the rollback.
                        self.assertNotIn(warning, doc.text_content())
                        self.assertIn('Check the file permissions', doc.text_content())
                    else:
                        self.assertIn(warning, doc.text_content())
                    self.assertNotIn('This album has been deleted successfully', doc.text_content())
                    self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images'), target)
                    self.assertEqual(path.read_bytes(), before)

            # A confirmed retry must still propagate the original tree exception.
            tree = f.board / 'tree-error'
            tree.touch()
            signal.write_text('exception')
            result = php(f.board, '-r', """
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                $user->data['user_id'] = 2;
                try {
                    $phpbb_container->get('phpbbgallery.core.album.manage')->delete_album((int) $argv[1]);
                } catch (RuntimeException $error) {
                    echo $error->getMessage(), $db->get_transaction() ? ', open' : ', closed';
                }
            """, str(target))
            self.assertTrue(result.stdout.strip().endswith('Tree interrupted, closed'), result.stdout[-500:])
            self.assertFalse(tree.exists() or signal.exists())

            # With neither rollback confirmed, the ACP must see the warning
            # and stop before its normal footer can commit the open transaction.
            form = album_form(f, 'delete', target)
            tree.touch()
            signal.write_text('double-exception')
            doc = f.submit(form, action_images='delete', update='Submit')
            self.assertFalse(tree.exists() or signal.exists())
            self.assertEqual(f.status, 503)
            self.assertIn('Could not confirm the database rollback', doc.text_content())
            self.assertNotIn('Tree interrupted', doc.text_content())
            self.assertEqual(f.value('SELECT album_id FROM g_gallery_albums'), target)
            self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images'), target)
            self.assertEqual(path.read_bytes(), before)
            f.logs.seek(0)
            log = f.logs.read()
            warning = f'Gallery rollback unconfirmed for album {target}'.encode()
            self.assertEqual(log.count(warning), 4)
            self.assertEqual(log.count(warning + b' after RuntimeException'), 1)

    def test_denied_unlink_rolls_back_the_whole_tree(self):
        with fresh(self.template) as f:
            parent = f.album('Parent', right=4)
            child = f.album('Child', parent=parent, left=2, right=3)
            f.role(parent)
            _, original = f.photo(parent, 'First')
            _, second = f.photo(child, 'Second')
            watermarked = f.source.parent / 'medium' / 'Second_wm.jpg'
            watermarked.write_bytes(jpeg())
            files = [original, second, watermarked]
            contents = [path.read_bytes() for path in files]
            f.config('num_images', 2)
            f.login(acp=True)
            f.sql("INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images) VALUES(2,'',2)")
            for directory in (f.source, watermarked.parent):
                with self.subTest(directory=directory.name), denied_access(directory):
                    doc = f.submit(album_form(f, 'delete', parent), action_subalbums='delete',
                                   action_images='delete', update='Submit')
                    self.assertIn('Check the file permissions', doc.text_content())
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums'), 2)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 2)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_permissions'), 1)
                    self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_log'), 0)
                    self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 2)
                    self.assertEqual(int(setting(f, 'num_images')), 2)
                    self.assertEqual([path.read_bytes() for path in files], contents)
            doc = f.submit(album_form(f, 'delete', parent), action_subalbums='delete',
                           action_images='delete', update='Submit')
            self.assertIn('This album has been deleted successfully', doc.text_content())
            self.assertFalse(any(path.exists() for path in files))

    def test_delete_invalidates_concurrent_reads_and_reports_late_unlink_failure(self):
        self.check_late_unlink_failure(move_child=False)

    def test_delete_reports_late_unlink_failure_after_moving_children(self):
        self.check_late_unlink_failure(move_child=True)

    def check_late_unlink_failure(self, move_child):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            target = f.album('Target', right=4 if move_child else 2)
            fields = {'action_images': 'delete', 'update': 'Submit'}
            if move_child:
                child = f.album('Child', parent=target, left=2, right=3)
                other = f.album('Survivor', left=5, right=6)
                _, keep = f.photo(child, 'Keep')
                data = keep.read_bytes()
                fields.update(action_subalbums='move', subalbums_to_id=other)
                before, after = [target, child, other], [other, child]
            else:
                other = f.album('Survivor', left=3, right=4)
                before, after = [target, other], [other]
            _, path = f.photo(target, 'Photo')
            # Pause the ACP request just before COMMIT, after its filesystem checks.
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = '$this->last_query_text = $query;'
            commit = "return $this->dbo->exec('COMMIT');"
            self.assertEqual(source.count(marker), 1)
            self.assertEqual(source.count(commit), 1)
            source = source.replace(marker, marker + """
                if (str_starts_with(ltrim($query), 'DELETE FROM g_gallery_albums')) {
                    $GLOBALS['deleting_album'] = true;
                }
            """)
            driver.write_text(source.replace(commit, """
                if (!empty($GLOBALS['deleting_album'])) {
                    unset($GLOBALS['deleting_album']);
                    $channel = stream_socket_client('tcp://127.0.0.1:%d');
                    stream_set_timeout($channel, 15);
                    fread($channel, 1);
                    fclose($channel);
                }
            """ % gate.getsockname()[1] + commit))

            f.login(acp=True)
            form = album_form(f, 'delete', target)
            self.assertEqual(cached_albums(f), before)
            deletion = pool.submit(f.submit, form, **fields)
            channel, _ = gate.accept()
            with channel, denied_access(f.source):
                self.assertEqual(cached_albums(f), before)
                channel.sendall(b'x')
                doc = deletion.result()
            self.assertEqual([row[0] for row in f.sql('SELECT album_id FROM g_gallery_albums ORDER BY left_id')], after)
            self.assertEqual(cached_albums(f), after)
            if move_child:
                self.assertEqual(f.value('SELECT parent_id FROM g_gallery_albums WHERE album_id=?', child), other)
                self.assertEqual(f.sql('SELECT image_album_id FROM g_gallery_images').fetchall(), [(child,)])
                self.assertEqual(keep.read_bytes(), data)
            self.assertTrue(path.is_file())
            self.assertNotIn('This album has been deleted successfully', doc.text_content())
            self.assertIn('Check the Gallery log', doc.text_content())
            log = f.value("SELECT description FROM g_gallery_log WHERE log_action='file_delete_failed'")
            self.assertIn('source/Photo.jpg', json.loads(log)[1])
            logs = f.visit('adm/index.php?i=-phpbbgallery-core-acp-gallery_logs_module&mode=main&lf=admin&sid=' + f.sid())
            self.assertIn('source/Photo.jpg', logs.text_content())

    def test_new_reader_rejects_an_old_tree_before_cache_writer_rechecks(self):
        for action in ('delete', 'add', 'personal', 'move'):
            with self.subTest(action=action):
                self.check_concurrent_tree_change(action)

    def check_concurrent_tree_change(self, action):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(20)
            target = f.album('Target')
            other = f.album('Survivor', left=3, right=4)
            driver = f.board / 'phpbb/cache/driver/file.php'
            source = driver.read_text()
            marker = "$this->_write('data' . $var_name, $var, time() + $ttl);"
            self.assertEqual(source.count(marker), 1)
            pause = """
                if ($var_name === '_albums' && !empty($GLOBALS['pause_reader'])) {
                    $channel = stream_socket_client('tcp://127.0.0.1:' . $GLOBALS['pause_reader']);
                    stream_set_timeout($channel, 20);
                    fread($channel, 1);
                    fclose($channel);
                }
            """
            driver.write_text(source.replace(marker, pause + marker + pause))
            if action == 'personal':
                f.role(system=-2)
                f.login()
                page = f.visit('ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_albums')
                form = next(x for x in page.forms if 'initialise' in x.action)
            else:
                f.login(acp=True)
                if action != 'move':
                    form = album_form(f, action, target if action == 'delete' else 0)

            reader = pool.submit(cached_albums, f, gate.getsockname()[1])
            # Commit after the slow reader's generation check but before its cache write.
            channel, _ = gate.accept()
            with channel:
                if action == 'delete':
                    f.submit(form, action_images='delete', update='Submit')
                    expected = [other]
                elif action == 'move':
                    f.acp('core', 'manage', f'&action=move_up&a={other}')
                    expected = [other, target]
                else:
                    if action == 'personal':
                        f.submit(form, submit=form.xpath('.//input[@name="submit"]/@value')[0])
                    else:
                        f.submit(form, album_name='New', album_type=1, update='Submit')
                    new = f.value('SELECT MAX(album_id) FROM g_gallery_albums')
                    self.assertGreater(new, other)
                    expected = [target, other, new]
                self.assertEqual(f.status, 200)
                rows = f.sql('SELECT album_id FROM g_gallery_albums ORDER BY album_user_id,left_id')
                self.assertEqual([row[0] for row in rows], expected)

            # The stale cache entry is now on disk. A new process must see the current tree.
            channel, _ = gate.accept()
            with channel:
                self.assertEqual(cached_albums(f), expected)
                self.assertFalse(reader.done())
            self.assertEqual(reader.result(), [target, other])
            self.assertEqual(cached_albums(f), expected)

    def test_slow_reader_cannot_repopulate_the_old_tree_after_commit(self):
        with fresh(self.template) as f, socket.socket() as gate, ThreadPoolExecutor(max_workers=1) as pool:
            gate.bind(('127.0.0.1', 0))
            gate.listen()
            gate.settimeout(15)
            target = f.album('Target')
            other = f.album('Survivor', left=3, right=4)
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            marker = 'return @$query_id->finalize();'
            self.assertEqual(source.count(marker), 1)
            driver.write_text(source.replace(marker, """
                $done = @$query_id->finalize();
                if (!empty($GLOBALS['pause_reader']) && str_contains($this->last_query_text, 'a.display_in_rrc')) {
                    $channel = stream_socket_client('tcp://127.0.0.1:' . $GLOBALS['pause_reader']);
                    unset($GLOBALS['pause_reader']);
                    stream_set_timeout($channel, 15);
                    fread($channel, 1);
                    fclose($channel);
                }
                return $done;
            """))
            f.login(acp=True)
            form = album_form(f, 'delete', target)
            reader = pool.submit(cached_albums, f, gate.getsockname()[1])
            channel, _ = gate.accept()
            with channel:
                doc = f.submit(form, action_images='delete', update='Submit')
                self.assertIn('This album has been deleted successfully', doc.text_content())
                self.assertFalse(reader.done())
            self.assertEqual(reader.result(), [target, other])
            self.assertEqual(cached_albums(f), [other])

    def test_move_or_commit_failure_preserves_the_deleted_parent_and_its_files(self):
        with fresh(self.template) as f:
            parent = f.album('Parent', right=4)
            child = f.album('Child', parent=parent, left=2, right=3)
            other = f.album('Destination', left=5, right=6)
            f.role(parent)
            _, path = f.photo(parent, 'Original')
            data = path.read_bytes()
            driver = f.board / 'phpbb/db/driver/sqlite3.php'
            source = driver.read_text()
            setup = '$this->dbo->busyTimeout(60000);'
            self.assertEqual(source.count(setup), 1)
            driver.write_text(source.replace(setup, setup + "$this->dbo->exec('PRAGMA foreign_keys=ON');"))
            f.login(acp=True)
            f.sql('CREATE TABLE permit (id INTEGER PRIMARY KEY)')
            f.sql('CREATE TABLE pending (ref INTEGER REFERENCES permit(id) DEFERRABLE INITIALLY DEFERRED)')
            tree = 'SELECT album_id, parent_id, left_id, right_id FROM g_gallery_albums ORDER BY left_id'
            before = f.sql(tree).fetchall()
            failures = {
                'move': f"""BEFORE UPDATE OF left_id ON g_gallery_albums WHEN OLD.album_id={child}
                            BEGIN SELECT RAISE(ABORT, 'fixture'); END""",
                'commit': """AFTER DELETE ON g_gallery_albums BEGIN INSERT INTO pending (ref) VALUES (1); END""",
            }
            for name, trigger in failures.items():
                with self.subTest(stage=name):
                    f.sql('CREATE TRIGGER refused ' + trigger)
                    doc = f.submit(album_form(f, 'delete', parent), action_images='delete', action_subalbums='move',
                                   subalbums_to_id=other, update='Submit')
                    self.assertNotIn('This album has been deleted successfully', doc.text_content())
                    self.assertEqual(f.sql(tree).fetchall(), before)
                    self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images'), parent)
                    self.assertEqual(f.value('SELECT perm_album_id FROM g_gallery_permissions'), parent)
                    self.assertEqual(path.read_bytes(), data)
                    f.sql('DROP TRIGGER refused')
            f.submit(album_form(f, 'delete', parent), action_images='delete', action_subalbums='move',
                     subalbums_to_id=other, update='Submit')
            self.assertEqual(f.sql(tree).fetchall(), [(other, 0, 1, 4), (child, other, 2, 3)])
            self.assertFalse(path.exists())

    def test_edit_closed_contest_updates_winner_dates_without_reopening(self):
        with fresh(self.template) as f:
            start = (int(time.time()) // 60) * 60 - 5 * 86400
            album = new_contest(f, start)
            winner, _ = f.photo(album, 'Winner')
            f.photo(album, 'Pending', status=0)
            f.sql("UPDATE g_users SET user_timezone='UTC' WHERE user_id=2")
            f.login(acp=True)
            f.visit(f'app.php/gallery/album/{album}')
            self.assertEqual(f.value('SELECT contest_first FROM g_gallery_contests'), winner)
            end = start + 3 * 86400
            doc = f.submit(album_form(f, 'edit', album), update='Submit',
                           contest_end=time.strftime('%Y-%m-%d %H:%M', time.gmtime(end)))
            self.assertIn('Album has been updated successfully', doc.text_content())
            self.assertEqual(f.sql('SELECT contest_marked,contest_first,contest_second,contest_third FROM g_gallery_contests').fetchone(),
                             (0, winner, 0, 0))
            self.assertEqual(f.sql('SELECT image_contest_rank,image_contest_end FROM g_gallery_images ORDER BY image_id').fetchall(),
                             [(1, end), (0, 0)])
            self.assertEqual(int(setting(f, 'contests_ended')), 1)

    def test_legacy_move_and_rotate_requires_two_separate_edits(self):
        with fresh(self.template) as f:
            album = f.album('Gallery')
            personal = f.album('admin')
            f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id=?', personal)
            f.role(album)
            f.sql('UPDATE g_gallery_roles SET m_move=1,m_edit=1')
            f.sql("""INSERT OR REPLACE INTO g_gallery_users(user_id,user_permissions,user_images,personal_album_id)
                     VALUES(2,'',0,?)""", personal)
            f.config('allow_rotate', 1)
            f.login()
            f.upload(album, 'wide.jpg', jpeg())
            key = f.value('SELECT image_id FROM g_gallery_images')
            path = f.source / f.value('SELECT image_filename FROM g_gallery_images')
            before = path.read_bytes()
            row = f.sql('SELECT * FROM g_gallery_images').fetchone()
            uri = f'app.php/gallery/image/{key}/edit'
            form = f.visit(uri).get_element_by_id('postform')
            self.assertNotIn('move_to_personal', form.fields)
            doc = f.submit(form, **{'rotate[0]': '90', 'image_name[0]': 'Rotated',
                                    'move_to_personal': '1', 'submit': 'Submit'})
            self.assertIn('separate edits', doc.text_content())
            self.assertEqual(f.sql('SELECT * FROM g_gallery_images').fetchone(), row)
            self.assertEqual(path.read_bytes(), before)
            f.submit(doc.get_element_by_id('postform'), **{'rotate[0]': '90', 'submit': 'Submit'})
            with Image.open(path) as saved:
                self.assertEqual(saved.size, (320, 480))
            self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images'), album)
            f.submit(f.visit(uri).get_element_by_id('postform'), move_to_personal='1', submit='Submit')
            self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images'), personal)
