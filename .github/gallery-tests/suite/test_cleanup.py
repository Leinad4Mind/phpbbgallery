"""Regression checks for the Cleanup ACP on an isolated phpBB board."""
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlsplit

import lab
from lab import denied_access, fresh, image, install
from web import choices, confirm, import_form, queue


class CleanupTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.template = install(Path(directory.name))

    def setUp(self):
        if self._testMethodName == 'test_replacement_without_hard_links_preserves_both_files':
            self.enterContext(patch.object(lab, 'PHP', [*lab.PHP, '-d', 'disable_functions=link']))
        debug = self._testMethodName not in (
            'test_move_rechecks_files_in_production',
            'test_three_empty_personal_galleries_keep_the_previous_owner',
        )
        self.f = self.enterContext(fresh(self.template, debug=debug))
        if debug:
            with (self.f.board.parent / 'debug.php').open('a') as helper:
                helper.write("\nif (is_file(__DIR__ . '/race.php')) require __DIR__ . '/race.php';")
        self.album = self.f.album()
        self.f.role(self.album)
        self.f.login(acp=True)

    def form(self, scan=''):
        doc = self.f.acp('acpcleanup', 'cleanup', '&check_mode=' + scan)
        return doc.get_element_by_id('acp_gallery')

    def request_delete(self, form, **fields):
        doc = self.f.submit(form, delete='Delete', **fields)
        self.assertEqual(self.f.status, 200)
        self.assertTrue(doc.xpath('//input[@name="confirm"]'))
        return doc

    def admin_logs(self, action):
        rows = self.f.sql("""SELECT description FROM g_gallery_log
                             WHERE log_type='admin' AND log_action=? ORDER BY log_id""", action)
        return [json.loads(row[0]) for row in rows]

    def test_move_preserves_changed_sources_and_frees_the_import_name(self):
        f = self.f
        names = ['replaced.jpg', 'changed.jpg', 'vanished.jpg', 'same.jpg', 'partial.jpg', 'nolink.jpg']
        for name in names:
            image(f.source / name)
        original = (f.source / names[0]).read_bytes()
        image(f.board / 'replacement.jpg', 'blue')
        replacement = (f.board / 'replacement.jpg').read_bytes()
        doc = self.request_delete(self.form('entry'), **{'entry[]': names, 'move_to_import': 1})
        # Change the source immediately after the real copy, on this request only.
        helper = f.board.parent / 'race.php'
        helper.write_text(r"""<?php namespace phpbbgallery\acpcleanup;
            function stream_copy_to_stream($input, $output) {
                $path = stream_get_meta_data($input)['uri'];
                $bytes = \stream_copy_to_stream($input, $output, basename($path) === 'partial.jpg' ? 1 : -1);
                if (basename($path) === 'changed.jpg') {
                    file_put_contents($path, 'changed');
                } elseif (basename($path) === 'same.jpg') {
                    $mtime = filemtime($path);
                    file_put_contents($path, str_repeat('x', $bytes));
                    touch($path, $mtime);
                } else {
                    unlink($path);
                    if (!in_array(basename($path), ['vanished.jpg', 'partial.jpg'])) {
                        copy(__DIR__ . '/forum/replacement.jpg', $path);
                    }
                }
                return $bytes;
            }
            function link($source, $destination) {
                return basename($source) !== 'nolink.jpg' && \link($source, $destination);
            }
        """)
        try:
            result = confirm(f, doc)
        finally:
            helper.unlink()
        self.assertEqual(f.status, 200)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual((f.source / 'replaced.jpg').read_bytes(), replacement)
        self.assertEqual((f.source / 'changed.jpg').read_bytes(), b'changed')
        self.assertFalse((f.source / 'vanished.jpg').exists())
        self.assertEqual((f.source / 'same.jpg').read_bytes(), b'x' * len(original))
        self.assertFalse((f.source / 'partial.jpg').exists())
        self.assertEqual((f.source / 'nolink.jpg').read_bytes(), replacement)
        self.assertEqual((f.inbox / 'nolink.jpg').read_bytes(), original)
        self.assertFalse(any((f.inbox / name).exists() for name in names[:-1]))
        partial, = f.inbox.glob('recovered-*.part')
        self.assertEqual(partial.read_bytes(), original[:1])
        recovered = list(f.inbox.glob('recovered-*.jpg'))
        self.assertEqual([path.read_bytes() for path in recovered], [original] * 4)
        self.assertIn('recovered-', result.text_content())
        self.assertIn('rename the import file', result.text_content())
        doc = self.request_delete(self.form('entry'), **{'entry[]': ['replaced.jpg'], 'move_to_import': 1})
        self.assertFalse(confirm(f, doc).xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse((f.source / 'replaced.jpg').exists())
        self.assertEqual((f.inbox / 'replaced.jpg').read_bytes(), replacement)
        self.assertEqual([path.read_bytes() for path in recovered], [original] * 4)

    def test_failed_source_removal_undoes_only_our_copy_and_allows_retry(self):
        f = self.f
        source = f.source / 'retry.jpg'
        destination = f.inbox / source.name
        image(source)
        data = source.read_bytes()

        def move():
            doc = self.request_delete(self.form('entry'), **{'entry[]': [source.name], 'move_to_import': 1})
            return confirm(f, doc)

        with denied_access(f.source):
            self.assertTrue(move().xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(source.read_bytes(), data)
        self.assertFalse(destination.exists())
        self.assertFalse(move().xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(destination.read_bytes(), data)
        self.assertFalse(source.exists())

        # An unrelated file is still protected, even if it happens to be identical.
        source.write_bytes(data)
        self.assertTrue(move().xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(source.read_bytes(), data)
        self.assertEqual(destination.read_bytes(), data)

    def test_failed_move_identifies_incomplete_copy_in_import_directory(self):
        f = self.f
        source = f.source / 'partial & <photo>.jpg'
        destination = f.inbox / source.name
        image(source)
        original = source.read_bytes()
        fields = {'entry[]': [source.name], 'move_to_import': 1}
        doc = self.request_delete(self.form('entry'), **fields)
        # A short copy followed by loss of write permission prevents rollback.
        helper = f.board.parent / 'race.php'
        mode = f.inbox.stat().st_mode
        helper.write_text(r"""<?php namespace phpbbgallery\acpcleanup;
            function stream_copy_to_stream($input, $output) {
                $bytes = \stream_copy_to_stream($input, $output, 1);
                chmod(dirname(stream_get_meta_data($output)['uri']), 0555);
                return $bytes;
            }
        """)
        try:
            result = confirm(f, doc)
        finally:
            f.inbox.chmod(mode)
            helper.unlink()
        self.assertEqual(f.status, 200)
        self.assertEqual(source.read_bytes(), original)
        self.assertEqual(destination.read_bytes(), original[:1])
        warning = result.xpath('//*[contains(@class,"errorbox")]')[0].text_content()
        self.assertIn('import directory', warning)
        self.assertIn(source.name, warning)
        self.assertIn('may be incomplete', warning)
        self.assertFalse(result.xpath('//photo'))
        # Retrying must not overwrite the remaining file, even with access restored.
        retry = confirm(f, self.request_delete(self.form('entry'), **fields))
        self.assertTrue(retry.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(source.read_bytes(), original)
        self.assertEqual(destination.read_bytes(), original[:1])
        self.assertEqual(self.admin_logs('clean_deletefiles'), [])

    def test_orphan_selection_preserves_exact_filename_bytes(self):
        f = self.f
        legacy = 'água.jpg'.encode('cp1252').decode('utf-8', 'surrogateescape')
        names = ['água.jpg', 'a\u0301gua.jpg', ' água.jpg', 'água.jpg ', legacy]
        originals = {}
        for index, name in enumerate(names):
            image(f.source / name, color=(index * 40, 100, 160))
            originals[name] = (f.source / name).read_bytes()
        form = self.form('entry')
        keys = choices(form, 'entry')
        self.assertEqual(len(set(keys)), len(names))
        labels = form.xpath('//select[@id="entry"]/option/text()')
        self.assertEqual(len(set(labels)), len(names))
        self.assertIn('água.jpg', labels)
        special = [key for key, label in zip(keys, labels) if label != 'água.jpg']
        doc = self.request_delete(form, **{'entry[]': special, 'move_to_import': 1})
        confirm(f, doc, False)
        self.assertTrue(all((f.source / name).is_file() for name in names))
        doc = self.request_delete(self.form('entry'), **{'entry[]': special, 'move_to_import': 1})
        result = confirm(f, doc)
        self.assertFalse(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual((f.source / names[0]).read_bytes(), originals[names[0]])
        self.assertFalse((f.inbox / names[0]).exists())
        for name in names[1:]:
            self.assertFalse((f.source / name).exists())
            self.assertEqual((f.inbox / name).read_bytes(), originals[name])

        # All recovered files can be selected in the importer without renaming them.
        f.role(system=-2)
        form = import_form(f)
        self.assertCountEqual(choices(form, 'images'), special)
        self.assertEqual(len(set(form.xpath('//select[@id="images"]/option/text()'))), 4)
        link, _ = queue(f, form, special)
        f.visit(link)
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value("SELECT COUNT(*) FROM g_gallery_images WHERE image_name='água'"), 4)
        self.assertFalse(any((f.inbox / name).exists() for name in names))
        self.assertEqual((f.source / names[0]).read_bytes(), originals[names[0]])

    def test_orphan_control_characters_and_undefined_legacy_byte(self):
        f = self.f
        names = ['abc\r1.jpg', 'abc\n1.jpg', 'abc\ufeff1.jpg', os.fsdecode(b'abc\x811.jpg')]
        for i, name in enumerate(names):
            image(f.source / name, color=(15 * i, 30 * i, 58 * i))
        originals = {name: (f.source / name).read_bytes() for name in names}
        form = self.form('entry')
        keys = choices(form, 'entry')
        self.assertCountEqual(keys, [os.fsencode(name).hex() for name in names])
        self.assertEqual(len(set(form.xpath('//select[@id="entry"]/option/text()'))), len(names))
        doc = self.request_delete(form, **{'entry[]': keys, 'move_to_import': 1})
        self.assertFalse(confirm(f, doc).xpath('//*[contains(@class,"errorbox")]'))
        for name, data in originals.items():
            self.assertFalse((f.source / name).exists())
            self.assertEqual((f.inbox / name).read_bytes(), data)

        f.role(system=-2)
        form = import_form(f)
        self.assertCountEqual(choices(form, 'images'), keys)
        self.assertEqual(len(set(form.xpath('//select[@id="images"]/option/text()'))), len(names))
        link, _ = queue(f, form, keys)
        f.visit(link)
        self.assertEqual(f.status, 200)
        rows = f.sql('SELECT image_filename FROM g_gallery_images')
        self.assertCountEqual([(f.source / row[0]).read_bytes() for row in rows], originals.values())
        self.assertFalse(any((f.inbox / name).exists() for name in names))

    def test_move_rechecks_files_and_never_replaces_destination(self):
        self.check_partial_move_and_delete()

    def test_move_rechecks_files_in_production(self):
        self.check_partial_move_and_delete()

    def check_partial_move_and_delete(self):
        f = self.f
        names = ['férias & sol.jpg', 'taken.jpg', 'directory.jpg', 'registered.jpg']
        for name in names:
            image(f.source / name)
        form = self.form('entry')
        self.assertEqual(set(choices(form, 'entry')), set(names))
        doc = self.request_delete(form, **{'entry[]': names, 'move_to_import': 1})
        original = (f.source / names[0]).read_bytes()
        image(f.inbox / 'taken.jpg', 'blue')
        existing = (f.inbox / 'taken.jpg').read_bytes()
        (f.inbox / 'directory.jpg').mkdir()
        f.photo(self.album, 'registered')
        result = confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual((f.inbox / names[0]).read_bytes(), original)
        self.assertFalse((f.source / names[0]).exists())
        self.assertEqual((f.inbox / 'taken.jpg').read_bytes(), existing)
        for name in names[1:]:
            self.assertTrue((f.source / name).is_file())

        self.assertEqual(self.admin_logs('clean_deletefiles'), [['LOG_CLEANUP_DELETE_FILES', 1]])

        # A partial deletion also counts only the files removed by this confirmation.
        doc = self.request_delete(self.form('entry'), **{'entry[]': names[1:3]})
        (f.source / 'directory.jpg').unlink()
        result = confirm(f, doc)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse((f.source / 'taken.jpg').exists())
        self.assertEqual((f.inbox / 'taken.jpg').read_bytes(), existing)
        self.assertEqual(self.admin_logs('clean_deletefiles'), [['LOG_CLEANUP_DELETE_FILES', 1]] * 2)

    def test_unreadable_source_stays_in_place(self):
        f = self.f
        path = f.source / 'unreadable.jpg'
        image(path)
        doc = self.request_delete(self.form('entry'), **{'entry[]': [path.name], 'move_to_import': 1})
        with denied_access(path, read=True):
            result = confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertTrue(path.is_file())
        self.assertFalse((f.inbox / path.name).exists())
        self.assertEqual(self.admin_logs('clean_deletefiles'), [])

    def test_unavailable_import_does_not_turn_move_into_delete(self):
        f = self.f
        path = f.source / 'recover.jpg'
        image(path)
        original = path.read_bytes()
        doc = self.request_delete(self.form('entry'), **{'entry[]': [path.name], 'move_to_import': 1})
        f.inbox.rename(f.inbox.with_name('offline'))
        result = confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertIn('Check the source and import directories before trying again.', result.text_content())
        self.assertEqual(path.read_bytes(), original)
        self.assertFalse(f.inbox.exists())
        self.assertEqual(self.admin_logs('clean_deletefiles'), [])

    def test_missing_source_scan_and_delete_use_current_disk_state(self):
        f = self.f
        lost, path = f.photo(self.album, 'Lost')
        restored, back = f.photo(self.album, 'Restored')
        path.unlink()
        back.unlink()
        form = self.form('source')
        self.assertEqual(set(choices(form, 'source')), {str(lost), str(restored)})
        flags = 'SELECT image_id,image_filemissing FROM g_gallery_images ORDER BY image_id'
        self.assertEqual(f.sql(flags).fetchall(), [(lost, 0), (restored, 0)])
        self.assertTrue(form.xpath('.//button[@name="check_mode" and @value="source"]'))
        invalid = f.submit(form, check_mode='source', form_token='invalid')
        self.assertIn('submitted form was invalid', invalid.text_content())
        self.assertEqual(f.sql(flags).fetchall(), [(lost, 0), (restored, 0)])
        form = f.submit(self.form(), check_mode='source').get_element_by_id('acp_gallery')
        self.assertEqual(f.sql(flags).fetchall(), [(lost, 1), (restored, 1)])
        doc = self.request_delete(form, **{'source[]': [lost, restored]})
        image(back)
        confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertTrue(back.exists())
        self.assertEqual(choices(self.form('source'), 'source'), [])
        self.assertEqual(f.sql(flags).fetchall(), [(restored, 1)])
        form = f.submit(self.form(), check_mode='source').get_element_by_id('acp_gallery')
        self.assertEqual(choices(form, 'source'), [])
        self.assertEqual(f.sql(flags).fetchall(), [(restored, 0)])

    def test_overlapping_author_and_source_selections_are_not_errors(self):
        f = self.f
        key, path = f.photo(self.album, 'Gone', 999, 'Former')
        path.unlink()
        doc = self.request_delete(self.form('source'), **{'source[]': [key], 'author[]': [key]})
        result = confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertFalse(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertNotIn('No eligible items', result.text_content())

    def test_replacement_at_source_removal_is_preserved(self):
        self.check_late_replacement(links=True)

    def test_replacement_without_hard_links_preserves_both_files(self):
        self.check_late_replacement(links=False)

    def test_move_reports_occupied_import_name_after_recovery(self):
        self.check_late_replacement(links=True, blocked='import')

    def test_move_reports_extra_source_name_after_recovery(self):
        self.check_late_replacement(links=True, blocked='source')

    def check_late_replacement(self, links, blocked=''):
        f = self.f
        source = f.source / 'replace & <photo>.jpg'
        image(source)
        data = source.read_bytes()
        doc = self.request_delete(self.form('entry'), **{'entry[]': [source.name], 'move_to_import': 1})
        # Replace the directory entry at the last possible moment, after all initial checks.
        helper = f.board.parent / 'race.php'
        helper.write_text(r"""<?php namespace phpbbgallery\acpcleanup;
            function swap_source($path) {
                if (basename($path) === 'replace & <photo>.jpg' && basename(dirname($path)) === 'source') {
                    file_put_contents($path . '.new', 'edited');
                    \rename($path . '.new', $path);
                }
            }
            function unlink($path) {
                swap_source($path);
                if (basename(dirname($path)) === 'BLOCKED_DIRECTORY') {
                    return false;
                }
                return \unlink($path);
            }
            function rename($path, $target) {
                swap_source($path);
                return \rename($path, $target);
            }
        """.replace('BLOCKED_DIRECTORY', blocked))
        try:
            result = confirm(f, doc)
        finally:
            helper.unlink()
        self.assertEqual(f.status, 200)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertIn('recovered-', result.text_content())
        if links:
            self.assertEqual(source.read_bytes(), b'edited')
            recovered, = f.inbox.glob('recovered-*.jpg')
            self.assertEqual(recovered.read_bytes(), data)
            destination = f.inbox / source.name
            if blocked == 'import':
                self.assertIn('import directory', result.text_content())
                self.assertTrue(destination.samefile(recovered))
            elif blocked == 'source':
                self.assertIn('source directory', result.text_content())
                self.assertFalse(destination.exists())
                recovered, = f.source.glob('recovered-*.jpg')
                self.assertTrue(source.samefile(recovered))
            if blocked:
                self.assertIn(source.name, result.text_content())
                self.assertIn(recovered.name, result.text_content())
                self.assertFalse(result.xpath('//photo'))
                self.assertEqual(self.admin_logs('clean_deletefiles'), [])
        else:
            self.assertFalse(source.exists())
            recovered, = f.source.glob('recovered-*.jpg')
            self.assertEqual(recovered.read_bytes(), b'edited')
            self.assertEqual((f.inbox / source.name).read_bytes(), data)

    def test_scans_offer_only_completed_uploads(self):
        f = self.f
        visible, missing = f.photo(self.album, 'Previous', 999, 'Former')
        pending, path = f.photo(self.album, 'In progress', 999, 'Former', status=3)
        missing.unlink()
        path.unlink()
        form = f.submit(self.form(), check_mode='source').get_element_by_id('acp_gallery')
        self.assertEqual(f.status, 200)
        self.assertEqual(choices(form, 'source'), [str(visible)])
        self.assertEqual(choices(form, 'author'), [str(visible)])
        self.assertEqual(f.value('SELECT image_filemissing FROM g_gallery_images WHERE image_id=?', pending), 0)
        f.sql('UPDATE g_gallery_images SET image_status=1 WHERE image_id=?', pending)
        form = self.form('source')
        for key in ('source', 'author'):
            self.assertCountEqual(choices(form, key), [str(visible), str(pending)])

    def test_stale_cleanup_actions_leave_incomplete_uploads_alone(self):
        f = self.f

        def no_action(result):
            self.assertEqual(f.status, 200)
            self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
            self.assertIn('No eligible items', result.text_content())

        pending, path = f.photo(self.album, 'In progress', 999, 'Former')
        path.unlink()
        form = self.form('source')
        f.sql('UPDATE g_gallery_images SET image_status=3 WHERE image_id=?', pending)
        for key in ('source', 'author'):
            doc = self.request_delete(self.form(), **{key + '[]': [pending]})
            no_action(confirm(f, doc))
        no_action(f.submit(form, **{'author[]': [pending], 'new_author': 'admin', 'submit': 'Submit'}))
        image(path)
        doc = f.submit(self.form(), **{'prune_album_ids[]': [self.album], 'prune': 'Prune'})
        no_action(confirm(f, doc))
        self.assertTrue(path.is_file())
        self.assertEqual(f.sql('SELECT image_id,image_user_id,image_status FROM g_gallery_images').fetchall(),
                         [(pending, 999, 3)])

    def test_offline_source_does_not_remove_records_or_mark_all_photos_missing(self):
        f = self.f
        key, path = f.photo(self.album, 'Restored')
        other, _ = f.photo(self.album, 'Other')
        path.unlink()
        doc = self.request_delete(self.form('source'), **{'source[]': [key]})
        image(path)
        f.source.rename(f.source.with_name('offline'))
        confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_id=?', key), 1)
        f.submit(self.form(), check_mode='source')
        self.assertEqual(f.status, 200)
        self.assertEqual(f.value('SELECT image_filemissing FROM g_gallery_images WHERE image_id=?', other), 0)

    def test_author_deletion_requires_confirmation_and_preserves_unselected_images(self):
        f = self.f
        first, one = f.photo(self.album, 'One', 999, 'Former')
        second, two = f.photo(f.album('Other', left=3, right=4), 'Two', 999, 'Former')
        keep, three = f.photo(self.album, 'Three', 999, 'Former')
        for accept in (False, True):
            doc = self.request_delete(self.form(), **{'author[]': [first, second]})
            self.assertTrue(one.exists() and two.exists())
            confirm(f, doc, accept)
            self.assertEqual(f.status, 200)
            self.assertEqual((one.exists(), two.exists()), (not accept, not accept))
        self.assertTrue(three.exists())
        self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images').fetchall(), [(keep,)])

    def test_reassignment_updates_image_comment_and_album(self):
        f = self.f
        key, _ = f.photo(self.album, 'Previous', 999, 'Former')
        comment = f.sql("""INSERT INTO g_gallery_comments
            (comment_image_id,comment_user_id,comment_username,comment)
            VALUES(?,999,'Former','Hello')""", key).lastrowid
        f.sql('UPDATE g_gallery_images SET image_last_comment=?,image_comments=1 WHERE image_id=?', comment, key)
        f.sql('INSERT INTO g_gallery_watch (album_id,user_id) VALUES(?,2)', self.album)
        f.sql('INSERT INTO g_gallery_watch (image_id,user_id) VALUES(?,2)', key)
        subscriptions = 'ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_subscriptions'
        self.assertIn('Former', f.visit(subscriptions).text_content())
        doc = f.submit(self.form(), **{'author[]': [key], 'comment[]': [comment],
                                      'new_author': 'ADMIN', 'submit': 'Submit'})
        self.assertEqual(f.status, 200)
        author = f.sql('SELECT user_id,username,user_colour FROM g_users WHERE user_id=2').fetchone()
        self.assertIn(f'Author changed to “{author[1]}”.', doc.xpath('//p/text()'))
        self.assertEqual(f.sql('''SELECT image_user_id,image_username,image_user_colour,
                               image_username_clean FROM g_gallery_images''').fetchone(), author + ('admin',))
        self.assertEqual(f.sql('''SELECT comment_user_id,comment_username,comment_user_colour
                               FROM g_gallery_comments''').fetchone(), author)
        self.assertEqual(f.sql('''SELECT album_last_user_id,album_last_username,album_last_user_colour
                               FROM g_gallery_albums''').fetchone(), author)
        self.assertEqual(f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'), 1)

        # The same subscriptions must now link to the new profile in all three places.
        page = f.visit(subscriptions)
        self.assertEqual(f.status, 200)
        for field, selected, count in [('album', self.album, 1), ('image', key, 2)]:
            row, = page.xpath(f'//input[@name="{field}_id_ary[]" and @value="{selected}"]/ancestor::li[1]')
            self.assertNotIn('Former', row.text_content())
            links = row.xpath('.//a[contains(@href,"memberlist.php")]')
            self.assertEqual(len(links), count)
            for link in links:
                self.assertEqual(link.text_content(), author[1])
                self.assertIn('#' + author[2], link.get('style', ''))
                params = parse_qs(urlsplit(link.get('href')).query)
                self.assertEqual(params['mode'], ['viewprofile'])
                self.assertEqual(params['u'], [str(author[0])])
        profile = f.visit(links[0].get('href'))
        self.assertEqual(f.status, 200)
        self.assertIn(author[1], profile.xpath('//dl[contains(@class,"profile-details")]/dd/span/text()'))

    def test_only_a_blank_author_defaults_to_guest(self):
        f = self.f
        key, _ = f.photo(self.album, 'Previous', 999, 'Former')
        for username, expected in [('unknown-gallery-member', (999, 'Former')), ('', (1, 'Guest'))]:
            doc = f.submit(self.form(), **{'author[]': [key], 'new_author': username, 'submit': 'Submit'})
            self.assertEqual(f.status, 200)
            self.assertEqual(f.sql('SELECT image_user_id,image_username FROM g_gallery_images').fetchone(), expected)
            self.assertEqual('Guest' in doc.text_content(), not username)

    def test_prune_rejects_invalid_tokens_and_dates_before_confirmation(self):
        f = self.f
        key, path = f.photo(self.album, 'Keep')
        before = path.read_bytes()
        fields = {'prune_album_ids[]': [self.album], 'prune': 'Prune', 'prune_time_check': 1}
        for date, token in [('2032-02-29', 'invalid'), ('2032-02-29', 'missing'), ('2030-02-31', None),
                            ('2030-01-02suffix', None), ('0030-01-02', None)]:
            with self.subTest(date=date):
                form = self.form()
                if token == 'missing':
                    form.xpath('.//input[@name="form_token"]')[0].drop_tree()
                    self.assertNotIn('form_token', dict(form.form_values()))
                elif token:
                    form.fields['form_token'] = token
                doc = f.submit(form, prune_time=date, **fields)
                self.assertEqual(f.status, 200)
                self.assertTrue(doc.xpath('//*[contains(@class,"errorbox")]'))
                self.assertFalse(doc.xpath('//input[@name="confirm"]'))
                self.assertIn('submitted form was invalid' if token else 'No search pattern', doc.text_content())
                self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images').fetchall(), [(key,)])
                self.assertEqual(path.read_bytes(), before)
        valid = f.submit(self.form(), prune_time='2032-02-29', **fields)
        self.assertTrue(valid.xpath('//input[@name="confirm"]'))
        confirm(f, valid, accept=False)
        self.assertEqual(path.read_bytes(), before)

    def test_prune_scopes_multiple_albums_and_keeps_other_photos(self):
        f = self.f
        second = f.album('Second', left=3, right=4)
        _, one = f.photo(self.album, 'First')
        _, two = f.photo(second, 'Second')
        keep, path = f.photo(f.album('Third', left=5, right=6), 'Third')
        doc = f.submit(self.form(), **{'prune_album_ids[]': [self.album, second], 'prune': 'Prune'})
        self.assertTrue(one.exists() and two.exists())
        confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertFalse(one.exists() or two.exists())
        self.assertTrue(path.exists())
        self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images').fetchall(), [(keep,)])

        # Each album commits separately. A failure in the next album must
        # report the error and still log the first, committed deletion.
        for mode, action, label in [
            ('prune', 'clean_prune', 'LOG_GALLERY_DELETED'),
            ('author', 'clean_deletenoauthors', 'LOG_CLEANUP_DELETE_NO_AUTHOR'),
            ('source', 'clean_deleteentries', 'LOG_CLEANUP_DELETE_ENTRIES'),
        ]:
            with self.subTest(mode=mode):
                first_id, first_file = f.photo(self.album, 'Removed', 999, 'Former')
                other_id, other_file = f.photo(second, 'Blocked', 999, 'Former')
                if mode == 'source':
                    first_file.unlink()
                    other_file.unlink()
                if mode == 'prune':
                    doc = f.submit(self.form(), **{'prune_album_ids[]': [self.album, second], 'prune': 'Prune'})
                else:
                    doc = self.request_delete(self.form(), **{mode + '[]': [first_id, other_id]})
                before = f.value('SELECT COALESCE(MAX(log_id),0) FROM g_gallery_log')
                f.sql(f"""CREATE TRIGGER reject_second BEFORE DELETE ON g_gallery_images
                          WHEN OLD.image_id={other_id} BEGIN SELECT RAISE(ABORT,'denied'); END""")
                result = confirm(f, doc)
                f.sql('DROP TRIGGER reject_second')
                self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
                self.assertFalse(first_file.exists())
                self.assertEqual(other_file.exists(), mode != 'source')
                self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images ORDER BY image_id').fetchall(),
                                 [(keep,), (other_id,)])
                logs = list(f.sql("""SELECT description FROM g_gallery_log WHERE log_type='admin'
                                     AND log_action=? AND log_id>?""", action, before))
                self.assertEqual([json.loads(row[0]) for row in logs],
                                 [[label, '#' + str(first_id) if mode == 'prune' else 1]])
                f.sql('DELETE FROM g_gallery_images WHERE image_id=?', other_id)
                other_file.unlink(missing_ok=True)

    def test_three_empty_personal_galleries_keep_the_previous_owner(self):
        f = self.f
        albums = []
        for user in (4, 3, 2):
            album = f.album('Owner' + str(user))
            albums.append(album)
            f.sql('UPDATE g_gallery_albums SET album_user_id=? WHERE album_id=?', user, album)
        f.config('num_pegas', 3)
        f.config('newest_pega_album_id', albums[-1])
        f.purge()
        doc = self.request_delete(self.form(), **{'personal_bad[]': [2]})
        result = confirm(f, doc)
        self.assertFalse(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(f.sql('SELECT album_id FROM g_gallery_albums WHERE album_user_id>0 ORDER BY album_id').fetchall(),
                         [(albums[0],), (albums[1],)])
        for name, value in [('num_pegas', 2), ('newest_pega_album_id', albums[1]), ('newest_pega_user_id', 3)]:
            self.assertEqual(int(f.value('SELECT config_value FROM g_config WHERE config_name=?', 'phpbb_gallery_' + name)), value)
        self.assertEqual(self.admin_logs('clean_personals'), [['LOG_ALBUM_DEL_ALBUM', '#' + str(albums[-1])]])

    def test_partial_personal_deletion_logs_only_committed_rows(self):
        f = self.f
        first = f.album('First')
        last = f.album('Second')
        f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id IN (?,?)', first, last)
        f.sql('UPDATE g_gallery_albums SET parent_id=? WHERE album_id=?', first, last)
        one, old = f.photo(first, 'Removed')
        two, other = f.photo(last, 'Blocked')
        f.sql(f"""CREATE TRIGGER reject_second BEFORE DELETE ON g_gallery_images
                  WHEN OLD.image_id={two} BEGIN SELECT RAISE(ABORT,'denied'); END""")
        doc = self.request_delete(self.form(), **{'personal_bad[]': [2]})
        result = confirm(f, doc)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertFalse(old.exists())
        self.assertTrue(other.is_file())
        self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images').fetchall(), [(two,)])
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums WHERE album_user_id=2'), 2)
        self.assertEqual(self.admin_logs('clean_personals'), [['LOG_GALLERY_DELETED', '#' + str(one)]])
        f.sql('DROP TRIGGER reject_second')
        # A skipped album row must leave the set intact, without false log entries.
        f.sql(f"""CREATE TRIGGER skip_album BEFORE DELETE ON g_gallery_albums
                  WHEN OLD.album_id={last} BEGIN SELECT RAISE(IGNORE); END""")
        doc = self.request_delete(self.form(), **{'personal_bad[]': [2]})
        result = confirm(f, doc)
        self.assertTrue(result.xpath('//*[contains(@class,"errorbox")]'))
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_albums WHERE album_user_id=2'), 2)
        self.assertEqual(self.admin_logs('clean_personals'), [
            ['LOG_GALLERY_DELETED', '#' + str(one)], ['LOG_GALLERY_DELETED', '#' + str(two)],
        ])
        f.sql('DROP TRIGGER skip_album')
        doc = self.request_delete(self.form(), **{'personal_bad[]': [2]})
        confirm(f, doc)
        self.assertEqual(self.admin_logs('clean_personals'), [
            ['LOG_GALLERY_DELETED', '#' + str(one)], ['LOG_GALLERY_DELETED', '#' + str(two)],
            ['LOG_ALBUM_DEL_ALBUM', '#' + str(first)], ['LOG_ALBUM_DEL_ALBUM', '#' + str(last)],
        ])

    def test_personal_deletion_clears_profile_and_uses_previous_owner(self):
        f = self.f
        previous = f.album('Previous')
        current = f.album('Current')
        f.sql('UPDATE g_gallery_albums SET album_user_id=3 WHERE album_id=?', previous)
        f.sql('UPDATE g_gallery_albums SET album_user_id=2 WHERE album_id=?', current)
        f.sql("INSERT OR REPLACE INTO g_profile_fields_data (user_id,pf_gallery_palbum) VALUES(2,?)", current)
        f.sql("""INSERT OR REPLACE INTO g_gallery_users (user_id,user_permissions,personal_album_id)
              VALUES(2,'',?)""", current)
        f.config('num_pegas', 2)
        f.config('newest_pega_album_id', current)
        key, path = f.photo(current, 'Published')
        draft, unfinished = f.photo(current, 'Unfinished', status=3)
        f.purge()
        # A concurrent reader can publish the old tree after the ACP has
        # invalidated it. Replay that write from a separate phpBB process.
        def visible(replay):
            result = lab.php(f.board, '-r', """
                require '../debug.php';
                define('IN_PHPBB', true);
                $phpbb_root_path = './';
                $phpEx = 'php';
                require 'common.php';
                if ($argv[1]) {
                    $cache->put('_albums', $cache->get('_snapshot'));
                }
                $tree = $phpbb_container->get('phpbbgallery.core.cache')->get_albums();
                if (!$argv[1]) {
                    $cache->put('_snapshot', $cache->get('_albums'));
                }
                echo implode(',', array_keys($tree));
            """, str(int(replay)))
            return set(map(int, result.stdout.split(',')))

        self.assertEqual(visible(False), {self.album, previous, current})
        doc = self.request_delete(self.form(), **{'personal_bad[]': [2]})
        confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertEqual(visible(True), {self.album, previous})
        self.assertFalse(path.exists() or unfinished.exists())
        self.assertEqual(self.admin_logs('clean_personals'), [
            ['LOG_GALLERY_DELETED', '#' + str(key)], ['LOG_GALLERY_DELETED', '#' + str(draft)],
            ['LOG_ALBUM_DEL_ALBUM', '#' + str(current)],
        ])
        self.assertEqual(f.value('SELECT COUNT(*) FROM g_gallery_images'), 0)
        self.assertEqual(f.value('SELECT personal_album_id FROM g_gallery_users WHERE user_id=2'), 0)
        self.assertEqual(f.value('SELECT pf_gallery_palbum FROM g_profile_fields_data WHERE user_id=2'), '')
        self.assertEqual(f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_newest_pega_album_id'"),
                         str(previous))

    def test_personal_deletion_stops_when_the_original_cannot_be_removed(self):
        f = self.f
        album = f.album('Former')
        f.sql('UPDATE g_gallery_albums SET album_user_id=999 WHERE album_id=?', album)
        photo, path = f.photo(album, 'Published', 999, 'Former')
        draft, pending = f.photo(album, 'Draft', 999, 'Former', status=3)
        doc = self.request_delete(self.form(), **{'personal[]': [999]})
        with denied_access(f.source):
            page = confirm(f, doc)
        self.assertIn('Some files could not be processed', page.text_content())
        self.assertTrue(path.is_file() and pending.is_file())
        self.assertEqual(f.value('SELECT album_user_id FROM g_gallery_albums WHERE album_id=?', album), 999)
        self.assertEqual(f.sql('SELECT image_id FROM g_gallery_images WHERE image_album_id=? ORDER BY image_id',
                               album).fetchall(), [(photo,), (draft,)])

    def test_restored_owner_keeps_their_personal_photos(self):
        f = self.f
        album = f.album('Former')
        f.sql('UPDATE g_gallery_albums SET album_user_id=999 WHERE album_id=?', album)
        key, path = f.photo(album, 'Previous', 999, 'Former')
        doc = self.request_delete(self.form(), **{'personal[]': [999]})
        f.sql('UPDATE g_users SET user_id=999 WHERE user_id=3')
        confirm(f, doc)
        self.assertEqual(f.status, 200)
        self.assertTrue(path.is_file())
        self.assertEqual(f.value('SELECT image_album_id FROM g_gallery_images WHERE image_id=?', key), album)
