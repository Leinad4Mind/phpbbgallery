<?php
/**
 * phpBB Gallery - ACP Import Extension
 *
 * @package   phpbbgallery/acpimport
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\acpimport\acp;

/** Read the literal format written by 3.4.3. Never include a file from the import directory. */
class legacy_import
{
	static public function read($contents, $token, $log, $files, &$ambiguous = null)
	{
		$ambiguous = null;
		$lines = explode("\n", str_replace("\r\n", "\n", $contents));
		if (array_splice($lines, 0, 7) !== array('<?php', '', "if (!defined('IN_PHPBB'))", '{', "\texit;", '}', '') ||
			array_splice($lines, -3) !== array(');', '', '?>'))
		{
			return false;
		}

		$batch = array();
		foreach (array('album_id', 'start_time', 'num_offset', 'done_images', 'todo_images') as $field)
		{
			if (!preg_match('/^\$' . $field . ' = (-?[0-9]+);$/D', (string) array_shift($lines), $match))
			{
				return false;
			}
			$batch[$field] = (int) $match[1];
		}

		// Check the legacy filename convention only. New batches always use random tokens.
		if (hash('md5', (string) $batch['start_time']) !== $token ||
			!preg_match('/^\$image_name = \'([^\']*) \';$/D', (string) array_shift($lines), $title) ||
			!preg_match('/^\$filename = (true|false);$/D', (string) array_shift($lines), $filename) ||
			array_shift($lines) !== '$user_data = array(' ||
			!preg_match("/^\t'user_id'\t\t=> ([0-9]+),$/D", (string) array_shift($lines), $author) ||
			!preg_match("/^\t'username'\t\t=> '[^']* ',$/D", (string) array_shift($lines)) ||
			!preg_match("/^\t'user_colour'\t=> '[^']*',$/D", (string) array_shift($lines)) ||
			array_shift($lines) !== ');' || array_shift($lines) !== '$images = array(' ||
			count($lines) !== $batch['todo_images'])
		{
			return false;
		}

		$batch['image_name'] = utf8_htmlspecialchars(htmlspecialchars_decode(str_replace("{{$token}}", "'", $title[1])));
		$batch['filename'] = $filename[1] === 'true';
		$batch['user_id'] = (int) $author[1];
		$batch['images'] = $batch['errors'] = array();
		// 3.4.3 submitted UTF-8 labels for legacy filenames. A label shared
		// by multiple files cannot identify which original to consume.
		$aliases = array();
		foreach ($files as $key => $file)
		{
			// phpBB removed U+FEFF before trimming and normalising form fields.
			// Only the legacy label changes. Keep the exact key for file operations.
			$name = utf8_normalize_nfc(trim(str_replace("\u{FEFF}", '', $file['name'])));
			$aliases[$name] = isset($aliases[$name]) ? false : $key;
		}
		foreach ($lines as $line)
		{
			if (!preg_match("/^\t'([^']+)',$/D", $line, $match))
			{
				return false;
			}
			$name = str_replace("{{$token}}", "'", $match[1]);
			$option = \phpbbgallery\core\file\file::filename_option($name);
			$key = $option['key'];
			if (isset($aliases[$option['name']]))
			{
				$key = $aliases[$option['name']];
				if ($key === false)
				{
					$ambiguous = $option['name'];
					return false;
				}
			}
			$batch['images'][] = $key;
		}
		if (is_link($log))
		{
			return false;
		}
		if (is_file($log))
		{
			if (($errors = @file_get_contents($log)) === false)
			{
				return false;
			}
			// Old done_images included failures. Retain its numbering and time
			// offsets. The mismatch message enclosed the filename in <strong>,
			// so a newline within that name does not start another error.
			$errors = rtrim(str_replace("\r\n", "\n", $errors), "\n");
			$messages = preg_replace('#<strong>.*?</strong>#s', '', $errors);
			$batch['errors'] = $errors === '' ? array() : explode("\n", utf8_htmlspecialchars($errors));
			// A rejected MIME type did not prevent 3.4.3 from attempting a
			// copy. Its next error only names a random destination, so it
			// could belong to that same photo or to a different one. In that
			// case count only confirmed successes since resuming the batch.
			$offset = 0;
			$previous_rejection = false;
			foreach ($errors === '' ? array() : explode("\n", $messages) as $message)
			{
				$copy_error = preg_match('#[/\\\\][a-f0-9]{32}\b#', $message);
				$offset++;
				if (($previous_rejection && $copy_error) || $offset > $batch['done_images'])
				{
					$batch['resumed_count'] = true;
					$offset = $batch['done_images'];
					break;
				}
				$previous_rejection = !$copy_error;
			}
			$batch['done_images'] -= $offset;
			$batch['num_offset'] += $offset;
			$batch['start_time'] += $offset;
		}
		return $batch;
	}
}
