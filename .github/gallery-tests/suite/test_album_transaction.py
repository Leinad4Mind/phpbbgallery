"""Album deletion must leave a usable tree if a child write fails."""
from pathlib import Path
import tempfile
import unittest

from lab import fresh, install
from test_albums import album_form


class AlbumTransactionTest(unittest.TestCase):
    def test_failure_removing_child_preserves_parent_files_rows_and_tree(self):
        with tempfile.TemporaryDirectory() as work:
            template = install(Path(work))
            for action in ('move', 'delete'):
                with self.subTest(action=action), fresh(template) as f:
                    parent = f.album('Parent', right=4)
                    child = f.album('Child', parent=parent, left=2, right=3)
                    other = f.album('Other', left=5, right=6)
                    f.role(parent)
                    _, first = f.photo(parent, 'First')
                    key, second = f.photo(child, 'Second')
                    f.config('num_images', 2)
                    f.login(acp=True)
                    f.sql("INSERT OR REPLACE INTO g_gallery_users (user_id,user_permissions,user_images) VALUES(2,'',2)")

                    def snapshot():
                        return [f.sql(f'SELECT * FROM g_gallery_{name} ORDER BY 1').fetchall()
                                for name in ('images', 'albums', 'permissions')] + [
                                    f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2'),
                                    f.value("SELECT config_value FROM g_config WHERE config_name='phpbb_gallery_num_images'")]

                    state = snapshot()
                    files = [first.read_bytes(), second.read_bytes()]
                    f.sql(f"""CREATE TRIGGER reject_child BEFORE DELETE ON g_gallery_images
                          WHEN OLD.image_id={key} BEGIN SELECT RAISE(ABORT,'Child delete failed'); END""")
                    f.submit(album_form(f, 'delete', parent), action_subalbums='delete',
                             action_images=action, images_to_id=other, update='Submit')
                    self.assertEqual(snapshot(), state)
                    self.assertEqual([first.read_bytes(), second.read_bytes()], files)
                    f.sql('DROP TRIGGER reject_child')
                    f.submit(album_form(f, 'delete', parent), action_subalbums='delete',
                             action_images=action, images_to_id=other, update='Submit')
                    self.assertEqual(f.status, 200)
                    self.assertEqual(f.sql('SELECT album_id FROM g_gallery_albums').fetchall(), [(other,)])
                    self.assertFalse(second.exists())
                    self.assertEqual(first.exists(), action == 'move')
