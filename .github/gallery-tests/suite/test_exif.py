"""EXIF cache recovery and display on real phpBB image pages."""
from io import BytesIO
import json
from pathlib import Path
import tempfile
import unittest

from PIL import Image

from lab import fresh, install, jpeg


class ExifTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.template = install(Path(temp.name))

    def setUp(self):
        self.f = self.enterContext(fresh(self.template))
        self.album = self.f.album()
        self.f.role(self.album)
        self.f.login()

    def test_invalid_cached_and_unknown_metadata_are_reread(self):
        f = self.f
        for suffix in ('JPG', 'JPEG'):
            key, path = f.photo(self.album, suffix)
            path.unlink()
            path = path.with_suffix('.' + suffix)
            path.write_bytes(jpeg(exif=True))
            for status, value in [(3, '{"IFD0":'), (3, 'a:1:{'), (3, '[]'), (2, '')]:
                with self.subTest(suffix=suffix, cache=value):
                    f.sql('UPDATE g_gallery_images SET image_filename=?,image_has_exif=?,image_exif_data=? WHERE image_id=?',
                          path.name, status, value, key)
                    page = f.visit(f'app.php/gallery/image/{key}')
                    self.assertEqual(f.status, 200)
                    self.assertIn('TestLens', page.get_element_by_id('exif_data_fieldset').text_content())
                    state, data = f.sql('SELECT image_has_exif,image_exif_data FROM g_gallery_images WHERE image_id=?', key).fetchone()
                    self.assertEqual(state, 3)
                    self.assertEqual(json.loads(data)['IFD0']['Model'], 'TestLens')

    def test_legacy_iso_lists_and_nulls_do_not_hide_the_only_copy(self):
        f = self.f
        key, _ = f.photo(self.album)
        model = '<i>Lens & Camera</i>'
        value = ('a:2:{s:4:"IFD0";a:1:{s:5:"Model";s:%d:"%s";}'
                 's:4:"EXIF";a:3:{s:15:"ISOSpeedRatings";a:2:{i:0;i:640;i:1;i:320;}'
                 's:7:"FNumber";N;s:11:"FocalLength";d:NAN;}}' % (len(model), model))
        f.sql('UPDATE g_gallery_images SET image_has_exif=3,image_exif_data=? WHERE image_id=?', value, key)
        page = f.visit(f'app.php/gallery/image/{key}')
        block = page.get_element_by_id('exif_data_fieldset')
        self.assertIn(model, block.text_content())
        self.assertFalse(block.xpath('.//i'))
        self.assertIn('640', block.text_content())
        self.assertEqual(f.value('SELECT image_exif_data FROM g_gallery_images'), value)

    def test_disallowed_tags_do_not_create_empty_cache_and_cp1252_model_is_displayed(self):
        f = self.f
        for model in (None, 'Cámara €'):
            with self.subTest(model=model):
                key, path = f.photo(self.album, 'Lens' + str(bool(model)))
                tags = Image.Exif()
                tags[34665] = {40962: 480}  # PixelXDimension is outside the display allowlist.
                if model:
                    tags[272] = b'Camara X'
                buf = BytesIO()
                Image.new('RGB', (480, 320), 'green').save(buf, 'JPEG', exif=tags)
                path.write_bytes(buf.getvalue().replace(b'Camara X', model.encode('cp1252') if model else b''))
                f.sql("UPDATE g_gallery_images SET image_has_exif=2,image_exif_data='' WHERE image_id=?", key)
                page = f.visit(f'app.php/gallery/image/{key}')
                self.assertEqual(f.status, 200)
                state, data = f.sql('SELECT image_has_exif,image_exif_data FROM g_gallery_images WHERE image_id=?', key).fetchone()
                if model:
                    self.assertEqual(state, 3)
                    self.assertEqual(json.loads(data)['IFD0']['Model'], model)
                    self.assertIn(model, page.get_element_by_id('exif_data_fieldset').text_content())
                else:
                    self.assertFalse(page.xpath('//*[@id="exif_data_fieldset"]'))
                    self.assertEqual((state, data), (0, ''))

    def test_damaged_exif_cache_without_tags_preserves_raw_data(self):
        f = self.f
        key, _ = f.photo(self.album)
        damaged = '{"IFD0":'
        f.sql('UPDATE g_gallery_images SET image_has_exif=3,image_exif_data=? WHERE image_id=?', damaged, key)
        for visit in (1, 2):
            with self.subTest(visit=visit):
                page = f.visit(f'app.php/gallery/image/{key}')
                self.assertEqual(f.status, 200)
                self.assertFalse(page.xpath('//*[@id="exif_data_fieldset"]'))
                row = f.sql('SELECT image_has_exif,image_exif_data FROM g_gallery_images WHERE image_id=?', key)
                self.assertEqual(row.fetchone(), (0, damaged))
