"""Render Gallery messages through phpBB without masking missing translations by fallback."""
import json
from pathlib import Path
import tempfile
import unittest

from lab import install, php


class LanguageTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.board = install(Path(directory.name))

    def render(self, module, component, examples):
        result = php(self.board, '-r', """
            define('IN_PHPBB', true);
            $phpbb_root_path = './';
            $phpEx = 'php';
            require 'common.php';
            $language = $phpbb_container->get('language');
            $entries = json_decode($argv[3], true);
            $catalogues = [];
            foreach (glob("ext/phpbbgallery/$argv[1]/language/*/$argv[2].php") as $path) {
                $iso = basename(dirname($path));
                $lang = [];
                require $path;
                $language->set_user_language($iso, true);
                $language->add_lang($argv[2], 'phpbbgallery/' . $argv[1]);
                $catalogues[$iso]['keys'] = array_keys($lang);
                foreach ($entries as $key => $args) {
                    if (!isset($lang[$key]) || $language->lang_raw($key) !== $lang[$key]) {
                        throw new RuntimeException("Missing local message $iso/$key");
                    }
                    $catalogues[$iso]['messages'][$key] = $language->lang_array($key, $args);
                }
            }
            echo json_encode($catalogues);
        """, module, component, json.dumps(examples))
        catalogues = json.loads(result.stdout)
        self.assertTrue({'en', 'bg', 'de', 'fr', 'it', 'ru'}.issubset(catalogues))
        for iso, catalogue in catalogues.items():
            for key, args in examples.items():
                with self.subTest(module=module, language=iso, key=key):
                    message = catalogue['messages'][key]
                    self.assertTrue(message)
                    self.assertNotEqual(message, key)
                    self.assertNotRegex(message, r'%(?:\d+\$)?[sd]')
                    for value in args:
                        self.assertEqual(message.count(str(value)), 1, message)
        return catalogues

    def test_cleanup_catalogues_and_changed_author(self):
        catalogues = self.render('acpcleanup', 'info_acp_gallery_cleanup', {
            'CLEAN_CHANGED': ['Éditor_713'], 'CLEAN_RECOVERY_IMPORT': ['image.jpg', 'recovered-713.jpg'],
            'CLEAN_RECOVERY_SOURCE': ['image.jpg', 'recovered-713.jpg'],
            'CLEAN_COPY_REMAINS': ['partial-713.jpg'],
        })
        for iso, catalogue in catalogues.items():
            with self.subTest(language=iso):
                self.assertCountEqual(catalogue['keys'], catalogues['en']['keys'])

    def test_import_setup_failure_does_not_claim_results_exist(self):
        catalogues = self.render('acpimport', 'info_acp_gallery_import', {
            'IMPORT_SCHEMA_FAILED': [], 'IMPORT_CLEANUP_PENDING': [],
            'IMPORT_CHECKPOINT_REMAINS': ['a12.json'], 'IMPORT_RETRY_CLEANUP': ['a12bc345'],
            'IMPORT_ORIGINAL_REMAINS': ['original.jpg'], 'IMPORT_REJECTED_REMAINS': ['source.jpg', 'copy123.jpg'],
        })
        message = catalogues['ru']['messages']['IMPORT_SCHEMA_FAILED'].lower()
        self.assertIn('импорт', message)
        self.assertNotIn('результат', message)

    def test_gallery_and_moderator_messages(self):
        for component, examples in {
            'gallery': {'PLUGIN_CLASS_MISSING': ['ExamplePlugin'], 'GALLERY_DELETE_FILES_REMAIN': [],
                        'ROTATE_IMAGE_ANGLE': [], 'ROTATE_IMAGE_FUNCTION': [], 'ROTATE_IMAGE_MOVE_SEPARATELY': []},
            'gallery_acp': {'ALBUM_DELETE_FILES_DENIED': [], 'ALBUM_DELETE_FILES_REMAIN': [],
                            'ALBUM_ROLLBACK_UNCONFIRMED': [91573]},
            'info_acp_gallery_logs': {'LOG_ALBUM_FILE_DELETE_FAILED': ['sample.jpg'],
                                      'LOG_GALLERY_MOVED': ['photo-one', 'album-two']},
        }.items():
            catalogues = self.render('core', component, examples)
            self.assertTrue({'es', 'nl'}.issubset(catalogues))
