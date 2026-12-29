<?php
/**
 * phpBB Gallery - ACP Import Extension
 *
 * @package   phpbbgallery/acpimport
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\acpimport\acp;

class main_module
{
	public $u_action;
	public $tpl_name;
	public $page_title;

	private $schema_residue;
	private $cancelled_checkpoint;
	private $rejected_copies = array();

	function main($id, $mode)
	{
		global $user, $phpbb_container, $gallery_url, $gallery_config, $gallery_album;

		$gallery_url = $phpbb_container->get('phpbbgallery.core.url');
		$gallery_config = $phpbb_container->get('phpbbgallery.core.config');
		$gallery_album = $phpbb_container->get('phpbbgallery.core.album');
		$gallery_url->_include('functions_display', 'phpbb');

		$user->add_lang_ext('phpbbgallery/core', array('gallery_acp', 'gallery'));
		$this->tpl_name = 'gallery_acpimport';
		add_form_key('acp_gallery');

		$this->page_title = $user->lang['ACP_IMPORT_ALBUMS'];
		$this->import();
	}

	function import()
	{
		global $db, $template, $user, $phpbb_container, $gallery_url, $request, $table_prefix, $gallery_album;

		$import_schema = $request->variable('import_schema', '');
		if ($import_schema !== '')
		{
			$this->process_import($import_schema);
			return;
		}

		$images = $request->variable('images', array(''), true);
		if ($request->is_set_post('submit') || $images)
		{
			if (!check_form_key('acp_gallery'))
			{
				trigger_error('FORM_INVALID', E_USER_WARNING);
			}
			if (!$images)
			{
				trigger_error('NO_FILE_SELECTED', E_USER_WARNING);
			}

			// Only a blank name means the current administrator.
			$username = $request->variable('username', '', true);
			$sql = 'SELECT username, user_colour, user_id
				FROM ' . USERS_TABLE . '
				WHERE ' . ($username === '' ? 'user_id = ' . (int) $user->data['user_id'] :
					"username_clean = '" . $db->sql_escape(utf8_clean_string($username)) . "'");
			$result = $db->sql_query($sql);
			$user_row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			if (!$user_row)
			{
				trigger_error($user->lang('NO_USER') . adm_back_link($this->u_action), E_USER_WARNING);
			}
			// A stale form must not create an album or a batch in an unreadable folder.
			$this->open_import_directory();
			if (!is_writable($gallery_url->path('import')))
			{
				trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
			}

			$this->check_selection($images);
			$album_id = $request->variable('album_id', 0);
			$creating_album = false;
			if ($request->is_set_post('users_pega'))
			{
				$image_user = clone $phpbb_container->get('phpbbgallery.core.user');
				$image_user->set_user_id($user_row['user_id']);
				$album_id = $image_user->get_data('personal_album_id');
				if (!$album_id)
				{
					// The initial checkpoint can fail even in a writable directory.
					// Commit the new album and its profile only once the file is complete.
					$creating_album = !$db->get_transaction() && $db->sql_transaction('begin');
					if (!$creating_album)
					{
						trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
					}
					$album_id = $gallery_album->generate_personal_album($user_row['username'], $user_row['user_id'], $user_row['user_colour'], $image_user);
				}
			}

			// Where do we put them to?
			$sql = 'SELECT album_id, album_name
				FROM ' . $table_prefix . 'gallery_albums
				WHERE album_id = ' . (int) $album_id;
			$result = $db->sql_query($sql);
			$album_row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			if (!$album_row)
			{
				if ($creating_album)
				{
					$db->sql_transaction('rollback');
				}
				trigger_error('HACKING_ATTEMPT', E_USER_WARNING);
			}

			$import_schema = $this->create_import_schema(array(
				'album_id'		=> (int) $album_row['album_id'],
				'user_id'		=> (int) $user_row['user_id'],
				'start_time'	=> time(),
				'num_offset'	=> $request->variable('image_num', 0),
				'done_images'	=> 0,
				'image_name'	=> $request->variable('image_name', '', true),
				'filename'		=> $request->variable('filename', '') === 'filename',
				'images'		=> array_values(array_unique($images)),
				'errors'		=> array(),
			), null, $created);
			if (!$import_schema || ($creating_album && !$this->commit_personal_album()))
			{
				if ($creating_album && $db->get_transaction())
				{
					$db->sql_transaction('rollback');
				}
				if ($import_schema)
				{
					$this->discard_checkpoint($gallery_url->path('import') . $import_schema . '.json', $created);
				}
				$this->schema_failure();
			}

			meta_refresh(2, $this->u_action . "&amp;import_schema=$import_schema");
			trigger_error('IMPORT_SCHEMA_CREATED');
		}

		$files = $this->import_files();
		$has_files = !empty($files);
		foreach ($this->cleanup_receipts() as $token => $reserved)
		{
			$files = array_diff_key($files, $reserved);
			$template->assign_block_vars('cleanup', array(
				'U_RETRY'	=> $this->u_action . '&amp;import_schema=' . $token,
				'LABEL'		=> $user->lang('IMPORT_RETRY_CLEANUP', substr($token, 0, 8)),
			));
		}
		foreach ($files as $key => $file)
		{
			$template->assign_block_vars('imagerow', array(
				'FILE_KEY'	=> $key,
				'FILE_NAME'	=> $file['label'],
			));
		}

		$template->assign_vars(array(
			'S_IMPORT_IMAGES'				=> true,
			'ACP_GALLERY_TITLE'				=> $user->lang['ACP_IMPORT_ALBUMS'],
			'ACP_GALLERY_TITLE_EXPLAIN'		=> $user->lang['ACP_IMPORT_ALBUMS_EXPLAIN'],
			'L_IMPORT_DIR_EMPTY'			=> $has_files ? $user->lang['IMPORT_CLEANUP_PENDING'] : sprintf($user->lang['IMPORT_DIR_EMPTY'], $gallery_url->path('import')),
			'S_ALBUM_IMPORT_ACTION'			=> $this->u_action,
			'S_SELECT_IMPORT' 				=> $gallery_album->get_albumbox(false, 'album_id', false, false, false, (int) \phpbbgallery\core\block::PUBLIC_ALBUM, (int) \phpbbgallery\core\block::TYPE_UPLOAD),
			'U_FIND_USERNAME'				=> $gallery_url->append_sid('phpbb', 'memberlist', 'mode=searchuser&amp;form=acp_gallery&amp;field=username&amp;select_single=true'),
		));
	}

	/** Keep a failed COMMIT recoverable so the caller can discard the checkpoint. */
	private function commit_personal_album()
	{
		global $db;

		$db->sql_return_on_error(true);
		try
		{
			return $db->get_transaction() && @$db->sql_transaction('commit');
		}
		catch (\Exception $e)
		{
			return false;
		}
		finally
		{
			$db->sql_return_on_error(false);
		}
	}

	/** Never treat an offline directory as an empty list of originals. */
	private function open_import_directory()
	{
		global $gallery_url, $user;

		$directory = $gallery_url->path('import');
		if (DIRECTORY_SEPARATOR === '\\' || is_executable($directory))
		{
			try
			{
				return new \FilesystemIterator($directory);
			}
			catch (\UnexpectedValueException $e)
			{
				// Listing the directory can still fail after the search permission check.
			}
		}

		trigger_error($user->lang('IMPORT_DIR_UNAVAILABLE') . adm_back_link($this->u_action), E_USER_WARNING);
	}

	/**
	 * Resolve selections against the actual directory entries. Preserve the bytes of
	 * legacy and decomposed filenames even when phpBB normalises submitted UTF-8.
	 */
	private function import_files($cleanup = false)
	{
		global $gallery_config;

		$files = array();
		foreach ($this->open_import_directory() as $entry)
		{
			$extension = strtolower(rtrim($entry->getExtension()));
			$extension = ($extension === 'jpeg') ? 'jpg' : $extension;
			if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true) || (!$cleanup && !$gallery_config->get('allow_' . $extension)) ||
				$entry->isLink() || !$entry->isFile())
			{
				continue;
			}

			$option = \phpbbgallery\core\file\file::filename_option($entry->getFilename());
			$files[$option['key']] = $option + array('path' => $entry->getPathname(), 'extension' => $extension);
		}
		uksort($files, 'strnatcasecmp');
		return $files;
	}

	/**
	 * Each redirect gets an exclusive, single-use progress file. A short write
	 * must not replace the previous checkpoint or produce a success redirect.
	 */
	private function create_import_schema($batch, $token = null, &$created = null)
	{
		global $gallery_url;

		$token = $token ?: bin2hex(random_bytes(16));
		$path = $gallery_url->path('import') . $token . '.json';
		$data = json_encode($batch);
		if ($data === false || !($fp = @fopen($path, 'xb')))
		{
			return false;
		}

		$written = @fwrite($fp, $data) === strlen($data) && @fflush($fp);
		$created = fstat($fp);
		if (!@fclose($fp) || !$written)
		{
			$this->discard_checkpoint($path, $created);
			return false;
		}
		return $token;
	}

	/** Never truncate a different file which has taken the checkpoint's name. */
	private function discard_checkpoint($path, $created)
	{
		clearstatcache(true, $path);
		$current = @lstat($path);
		if (!$current)
		{
			return;
		}
		if ($created && !is_link($path) && $this->same_file($created, $current))
		{
			if (@unlink($path))
			{
				return;
			}
			// A read-only directory can still contain a writable file.
			$fp = @fopen($path, 'r+b');
			if ($fp !== false)
			{
				if (@flock($fp, LOCK_EX | LOCK_NB, $busy) && $this->same_file($created, fstat($fp)))
				{
					if (@ftruncate($fp, 0))
					{
						$this->schema_residue = basename($path);
						fclose($fp);
						return;
					}
				}
				fclose($fp);
			}
		}
		$this->schema_residue = basename($path);
		$this->cancelled_checkpoint = $created;
	}

	private function same_file($expected, $actual)
	{
		if (!$actual || $expected['ino'] !== $actual['ino'])
		{
			return false;
		}
		// On older Windows builds fstat and lstat can report different devices.
		if (DIRECTORY_SEPARATOR === '\\' && !$expected['ino'])
		{
			return $expected['ctime'] === $actual['ctime'] && $expected['size'] === $actual['size'];
		}
		return $expected['dev'] === $actual['dev'];
	}

	private function schema_failure($record_cancellation = true)
	{
		global $db, $user;

		// Even a complete JSON left behind by a failed flush must never start a batch.
		// Wait for the album rollback before recording the cancellation.
		if ($record_cancellation && $this->cancelled_checkpoint)
		{
			$db->sql_query('INSERT INTO ' . CONFIG_TEXT_TABLE . ' ' . $db->sql_build_array('INSERT', array(
				'config_name'	=> 'phpbbgallery_import_' . basename($this->schema_residue, '.json'),
				'config_value'	=> json_encode(array('cancelled' => $this->cancelled_checkpoint, 'originals' => array())),
			)));
		}

		$message = $user->lang('IMPORT_SCHEMA_FAILED');
		if ($this->schema_residue)
		{
			$message .= '<br />' . $user->lang('IMPORT_CHECKPOINT_REMAINS', $this->schema_residue);
		}
		trigger_error($message . adm_back_link($this->u_action), E_USER_WARNING);
	}

	/** Committed groups retain their receipt until their files have been cleaned up. */
	private function cleanup_receipts()
	{
		global $db;

		$sql = 'SELECT config_name, config_value FROM ' . CONFIG_TEXT_TABLE . '
			WHERE config_name ' . $db->sql_like_expression('phpbbgallery_import_' . $db->get_any_char());
		$result = $db->sql_query($sql);
		$receipts = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$receipt = json_decode($row['config_value'], true);
			if (isset($receipt['originals']) && is_array($receipt['originals']) &&
				preg_match('/^phpbbgallery_import_([a-f0-9]{32})$/D', $row['config_name'], $match))
			{
				$receipts[$match[1]] = $receipt['originals'];
			}
		}
		$db->sql_freeresult($result);
		return $receipts;
	}

	/** Also check stale forms and batches queued before the first import finished. */
	private function check_selection($keys)
	{
		global $user;

		if (empty($keys))
		{
			return;
		}
		$selected = array_flip($keys);
		foreach ($this->cleanup_receipts() as $reserved)
		{
			if (array_intersect_key($reserved, $selected))
			{
				trigger_error($user->lang('IMPORT_CLEANUP_PENDING') . adm_back_link($this->u_action), E_USER_WARNING);
			}
		}
	}

	/** @return resource|null|false Open checkpoint, absent file or invalid/unreadable path. */
	private function open_checkpoint($path)
	{
		if (is_link($path))
		{
			return false;
		}
		if (!file_exists($path))
		{
			return null;
		}
		return is_file($path) ? @fopen($path, 'r+b') : false;
	}

	private function process_import($token)
	{
		global $db, $gallery_url, $user, $phpEx;

		$directory = $gallery_url->path('import');
		$path = $directory . $token . '.json';
		$valid = preg_match('/^[a-f0-9]{32}$/D', $token);
		$legacy = $valid && !is_file($path) && !empty($phpEx) && is_file($directory . $token . '.' . $phpEx);
		$log = $directory . $token . '_errors.' . $phpEx;
		$log_digest = false;
		if ($legacy)
		{
			$path = $directory . $token . '.' . $phpEx;
		}
		// A valid token with no file may still have a receipt if the previous
		// request stopped between removing the checkpoint and deleting its receipt.
		$fp = $valid ? $this->open_checkpoint($path) : false;
		if ($fp === false)
		{
			trigger_error($user->lang('MISSING_IMPORT_SCHEMA', $token . '.json') . adm_back_link($this->u_action), E_USER_WARNING);
		}
		if (is_resource($fp) && !flock($fp, LOCK_EX | LOCK_NB, $busy))
		{
			fclose($fp);
			trigger_error($user->lang($busy ? 'IMPORT_IN_PROGRESS' : 'IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
		}

		// Each group writes a receipt in the same transaction as its rows. A request
		// that stopped after COMMIT can finish cleanup without saving the rows again.
		$receipt_key = 'phpbbgallery_import_' . $token;
		try
		{
			$contents = is_resource($fp) ? stream_get_contents($fp) : '';
			$sql = 'SELECT config_value FROM ' . CONFIG_TEXT_TABLE . "
				WHERE config_name = '$receipt_key'";
			$result = $db->sql_query($sql);
			$row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);

			$pending = $row && preg_match('/^pending:([a-f0-9]{32})$/D', $row['config_value'], $match);
			$receipt = $row && !$pending ? json_decode($row['config_value'], true) : null;
			if (isset($receipt['cancelled']))
			{
				if (is_resource($fp))
				{
					fclose($fp);
					$fp = null;
				}
				$this->discard_checkpoint($path, $receipt['cancelled']);
				if (!$this->schema_residue)
				{
					$db->sql_query('DELETE FROM ' . CONFIG_TEXT_TABLE . " WHERE config_name = '$receipt_key'");
				}
				$this->schema_failure(false);
			}
			$files = $keys = array();
			// New receipts identify every outstanding original independently of
			// the JSON file, even if an administrator changed the allowed formats.
			if (isset($receipt['rejected'], $receipt['originals']) && is_array($receipt['originals']))
			{
				$keys = array_keys($receipt['originals']);
				$files = empty($keys) ? array() : $this->import_files(true);
			}
			else if ($contents !== '')
			{
				$files = $this->import_files();
				if ($legacy && !is_link($log) && is_file($log))
				{
					$log_digest = @hash_file('sha256', $log);
					if ($log_digest === false)
					{
						trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
					}
				}
				$batch = $legacy ? legacy_import::read($contents, $token, $log, $files, $ambiguous) : json_decode($contents, true);
				if (!empty($ambiguous))
				{
					trigger_error($user->lang('IMPORT_AMBIGUOUS_FILENAME', $ambiguous) . adm_back_link($this->u_action), E_USER_WARNING);
				}
				if (!is_writable($directory) || !isset($batch['album_id'], $batch['user_id'], $batch['start_time'], $batch['num_offset'],
					$batch['done_images'], $batch['image_name'], $batch['filename'], $batch['images'], $batch['errors']) ||
					!is_array($batch['images']) || !is_array($batch['errors']))
				{
					trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
				}
				$keys = array_splice($batch['images'], 0, 10);
			}
			else if (!$row || $pending)
			{
				// An absent or truncated checkpoint can never start or reclaim an attempt.
				trigger_error($user->lang('MISSING_IMPORT_SCHEMA', basename($path)) . adm_back_link($this->u_action), E_USER_WARNING);
			}

			if (!$row || $pending)
			{
				$this->check_selection($keys);
				$receipt = $this->import_group($receipt_key, $batch, $keys, $files, $pending ? $match[1] : '', $fp, $log_digest);
				if ($receipt === null)
				{
					trigger_error($user->lang('IMPORT_CHECK_STATUS') . adm_back_link($this->u_action), E_USER_WARNING);
				}
			}
			if (!isset($receipt['originals'], $receipt['errors'], $receipt['next']) ||
				!is_array($receipt['originals']) || !is_array($receipt['errors']) ||
				!is_string($receipt['next']) || ($receipt['next'] !== '' && !preg_match('/^[a-f0-9]{32}$/D', $receipt['next'])))
			{
				$this->schema_failure();
			}

			// Earlier receipts contained only the delta for this group.
			if (!isset($receipt['done_images'], $receipt['remaining']))
			{
				$receipt['done_images'] = ($batch['done_images'] ?? 0) + count($receipt['originals']);
				$receipt['remaining'] = count($batch['images'] ?? array());
				$receipt['errors'] = array_merge($batch['errors'] ?? array(), $receipt['errors']);
			}
			$next = $receipt['next'];
			// Persist only outstanding files. A retry must leave new arrivals at
			// previously cleaned paths alone, even after a partial failure.
			$before = $receipt;
			$warnings = $this->cleanup_group($receipt, $files, $keys);
			if ($before !== $receipt)
			{
				$db->sql_query('UPDATE ' . CONFIG_TEXT_TABLE . " SET config_value = '" . $db->sql_escape(json_encode($receipt)) . "'
					WHERE config_name = '$receipt_key'");
			}
			if (!empty($warnings))
			{
				trigger_error(implode('<br />', $warnings) . adm_back_link($this->u_action), E_USER_WARNING);
			}
			// Invalidate under lock for callers that already opened this checkpoint.
			$invalidated = $contents === '' || @ftruncate($fp, 0);
		}
		finally
		{
			if (is_resource($fp))
			{
				fclose($fp);
			}
		}
		// Windows may refuse to remove an open file. If both operations failed,
		// retain the receipt so even a readable checkpoint cannot repeat this group.
		if (($fp !== null && @unlink($path)) || $invalidated)
		{
			// A retry may have only the receipt. Never remove a replacement or a link.
			$log_digest = $receipt['legacy_log_digest'] ?? $log_digest;
			if ($log_digest !== false && !is_link($log) && is_file($log))
			{
				$current = @hash_file('sha256', $log);
				if ($current === false || ($current === $log_digest && !@unlink($log) && is_file($log)))
				{
					// Preserve the receipt for another cleanup attempt without replaying the import.
					trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
				}
			}
			$sql = 'DELETE FROM ' . CONFIG_TEXT_TABLE . "
				WHERE config_name = '$receipt_key'";
			$db->sql_query($sql);
		}

		$notice = !empty($receipt['resumed_count']) ? $user->lang('IMPORT_RESUMED_COUNT') . '<br />' : '';
		if ($next)
		{
			meta_refresh(1, $this->u_action . "&amp;import_schema=$next");
			trigger_error($notice . $user->lang('IMPORT_DEBUG_MES', $receipt['done_images'], $receipt['remaining']));
		}
		if ($receipt['errors'])
		{
			trigger_error($notice . $user->lang('IMPORT_FINISHED_ERRORS', $receipt['done_images']) . implode('<br />', $receipt['errors']) . adm_back_link($this->u_action), E_USER_WARNING);
		}
		trigger_error($notice . $user->lang('IMPORT_FINISHED', $receipt['done_images']) . adm_back_link($this->u_action));
	}

	private function fingerprint($path)
	{
		clearstatcache(true, $path);
		$stat = @lstat($path);
		if (!$stat || is_link($path) || !is_file($path))
		{
			return false;
		}
		$digest = @hash_file('sha256', $path);
		return $digest === false ? false : array(
			'dev' => $stat['dev'], 'ino' => $stat['ino'], 'ctime' => $stat['ctime'], 'size' => $stat['size'], 'digest' => $digest,
		);
	}

	/** A retry consumes only the verified original, never a later replacement. */
	private function cleanup_group(&$receipt, $files, $keys)
	{
		global $gallery_url, $user;

		$warnings = $originals = $rejected = array();
		foreach ($receipt['originals'] as $key => $original)
		{
			if (!isset($files[$key], $original['stored'], $original['digest']) || !in_array($key, $keys, true))
			{
				continue;
			}
			$path = $files[$key]['path'];
			$stored = $gallery_url->path('upload') . $original['stored'];
			$copy_ok = !is_link($stored) && is_file($stored) &&
				(!isset($original['stored_digest']) || @hash_file('sha256', $stored) === $original['stored_digest']);
			$current = $this->fingerprint($path);
			if ($current && ($current['digest'] !== $original['digest'] ||
				(isset($original['ino']) && !$this->same_file($original, $current))))
			{
				continue;
			}
			if (!$current || !$copy_ok || !@unlink($path))
			{
				$originals[$key] = $original;
				$warnings[] = $user->lang('IMPORT_ORIGINAL_REMAINS', $files[$key]['label']);
			}
		}
		foreach ($receipt['rejected'] ?? array() as $filename => $copy)
		{
			if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|gif|webp)$/D', $filename))
			{
				continue;
			}
			$path = $gallery_url->path('upload') . $filename;
			if (!is_file($path))
			{
				continue;
			}
			$current = $this->fingerprint($path);
			if ($current && $copy['identity'] && ($copy['identity']['digest'] !== $current['digest'] ||
				!$this->same_file($copy['identity'], $current)))
			{
				continue;
			}
			if (!$current || !$copy['identity'] || !@unlink($path))
			{
				$rejected[$filename] = $copy;
				$warnings[] = $user->lang('IMPORT_REJECTED_REMAINS', $copy['name'], $filename);
			}
		}
		if (isset($receipt['rejected']))
		{
			$receipt['originals'] = $originals;
			$receipt['rejected'] = $rejected;
		}
		return $warnings;
	}

	/** Decode a normalisation-safe key for display only, never for a filesystem lookup. */
	private function missing_filename($key)
	{
		if (preg_match('/^(?:[a-f0-9]{2}){1,255}$/D', $key))
		{
			$option = \phpbbgallery\core\file\file::filename_option(hex2bin($key));
			if ($option['key'] === $key)
			{
				return $option['label'];
			}
		}
		return $key;
	}

	private function import_group($receipt_key, $batch, $keys, $files, $previous, $fp, $log_digest)
	{
		global $db, $table_prefix, $user;

		// Record a random attempt before writing the first byte. After a hard stop
		// the next request can reconstruct its temporary names, even mid-resize.
		$attempt = bin2hex(random_bytes(16));
		if (!$this->claim_attempt($receipt_key, $attempt, $previous))
		{
			return null;
		}
		$prepared = $originals = array();
		$saved = false;
		try
		{
			// A second process may already have consumed this open handle.
			if (empty(fstat($fp)['size']))
			{
				return false;
			}
			// The album or the intended author may have disappeared between requests.
			$sql = 'SELECT u.username, u.user_colour, u.user_id
				FROM ' . USERS_TABLE . ' u, ' . $table_prefix . 'gallery_albums a
				WHERE a.album_id = ' . (int) $batch['album_id'] . '
					AND u.user_id = ' . (int) $batch['user_id'];
			$result = $db->sql_query($sql);
			$author = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			if (!$author)
			{
				return false;
			}

			foreach ($keys as $slot => $key)
			{
				if (!isset($files[$key]))
				{
					$batch['errors'][] = $user->lang('FILE_NOT_FOUND', $this->missing_filename($key));
					continue;
				}

				$file = $files[$key];
				$original = $this->fingerprint($file['path']);
				$data = !$original ? $user->lang('IMPORT_FILE_FAILED', $file['name']) : $this->prepare_image($file, $batch, $author, $this->attempt_name($attempt, $slot));
				if (!is_array($data))
				{
					$batch['errors'][] = $data;
					continue;
				}
				$prepared[$key] = $data;
				$originals[$key] = $original + array('stored' => $data['image_filename'], 'stored_digest' => $data['stored_digest']);
				unset($prepared[$key]['stored_digest']);
				$batch['done_images']++;
			}

			// Keep enough information to display the result even if the old
			// checkpoint is gone. Earlier errors travel in the next checkpoint
			// until the final group, when they belong in the receipt instead.
			$next = $batch['images'] ? $this->create_import_schema($batch, $this->attempt_name($attempt, 'next')) : '';
			$receipt = array(
				'rejected'		=> $this->rejected_copies,
				'next'			=> $next,
				'originals'		=> $originals,
				'done_images'	=> $batch['done_images'],
				'resumed_count'	=> !empty($batch['resumed_count']),
				'remaining'		=> count($batch['images']),
				'errors'		=> $next ? array() : $batch['errors'],
			);
			if ($log_digest !== false)
			{
				$receipt['legacy_log_digest'] = $log_digest;
			}
			if ($next === false)
			{
				return false;
			}
			// An exception during COMMIT may also leave the outcome unknown.
			$saved = null;
			$saved = $this->save_images($prepared, $batch, $receipt_key, $receipt, $attempt);
			return $saved ? $receipt : $saved;
		}
		finally
		{
			if ($saved === false && $this->discard_attempt($attempt))
			{
				$sql = 'DELETE FROM ' . CONFIG_TEXT_TABLE . "
					WHERE config_name = '$receipt_key' AND config_value = 'pending:$attempt'";
				$db->sql_query($sql);
			}
		}
	}

	/** One writer owns the receipt slot. Only its owner can promote it to a receipt. */
	private function claim_attempt($key, $attempt, $previous)
	{
		global $db;

		$db->sql_return_on_error(true);
		try
		{
			if ($previous)
			{
				// Keep the previous marker recoverable even if cleanup itself
				// is interrupted. No photo processing runs under this transaction.
				if (!$db->sql_transaction('begin'))
				{
					return false;
				}
				$sql = 'UPDATE ' . CONFIG_TEXT_TABLE . "
					SET config_value = 'pending:$attempt'
					WHERE config_name = '$key' AND config_value = 'pending:$previous'";
				return $db->sql_query($sql) && $db->sql_affectedrows() == 1 &&
					$this->discard_attempt($previous) && $db->sql_transaction('commit');
			}

			$sql = 'INSERT INTO ' . CONFIG_TEXT_TABLE . ' ' . $db->sql_build_array('INSERT', array(
				'config_name'	=> $key,
				'config_value'	=> 'pending:' . $attempt,
			));
			return $db->sql_query($sql) && $db->sql_affectedrows() == 1;
		}
		finally
		{
			if ($previous && $db->get_transaction())
			{
				$db->sql_transaction('rollback');
			}
			$db->sql_return_on_error(false);
		}
	}

	private function attempt_name($attempt, $slot)
	{
		return substr(hash('sha256', $attempt . ':' . $slot), 0, 32);
	}

	/** Only uncommitted attempts are discarded. Never take a path from a progress file. */
	private function discard_attempt($attempt)
	{
		global $gallery_url;

		$paths = array($gallery_url->path('import') . $this->attempt_name($attempt, 'next') . '.json');
		$directory = $gallery_url->path('upload');
		for ($slot = 0; $slot < 10; $slot++)
		{
			$base = $directory . $this->attempt_name($attempt, $slot);
			foreach (array('jpg', 'png', 'gif', 'webp') as $extension)
			{
				$paths[] = $base . '.' . $extension;
			}
		}
		foreach ($paths as $path)
		{
			if (is_file($path) && !@unlink($path))
			{
				return false;
			}
		}
		return true;
	}

	/**
	 * Insert the prepared rows and account for them exactly once.
	 * @return bool|null True on success, false on rollback, null if a retry must check the receipt.
	 */
	private function save_images($prepared, $batch, $receipt_key, $receipt, $attempt)
	{
		global $db, $table_prefix, $phpbb_container, $gallery_config, $gallery_album;

		$db->sql_return_on_error(true);
		$success = false;
		try
		{
			$value = json_encode($receipt);
			if ($value === false || !$db->sql_transaction('begin'))
			{
				return false;
			}
			// Recheck ownership inside the transaction even on filesystems
			// where advisory locks do not exclude another writer.
			$sql = 'DELETE FROM ' . CONFIG_TEXT_TABLE . "
				WHERE config_name = '$receipt_key' AND config_value = 'pending:$attempt'";
			if (!$db->sql_query($sql) || $db->sql_affectedrows() != 1)
			{
				return false;
			}
			$sql = 'INSERT INTO ' . CONFIG_TEXT_TABLE . ' ' . $db->sql_build_array('INSERT', array(
				'config_name'	=> $receipt_key,
				'config_value'	=> $value,
			));
			if (!$db->sql_query($sql) || $db->sql_affectedrows() != 1)
			{
				return false;
			}
			foreach ($prepared as $data)
			{
				$sql = 'INSERT INTO ' . $table_prefix . 'gallery_images ' . $db->sql_build_array('INSERT', $data);
				if (!$db->sql_query($sql) || $db->sql_affectedrows() != 1)
				{
					return false;
				}
			}
			if ($prepared)
			{
				$image_user = clone $phpbb_container->get('phpbbgallery.core.user');
				$image_user->set_user_id($batch['user_id']);
				if (!$image_user->update_images(count($prepared)) || !$db->get_transaction())
				{
					return false;
				}
				$gallery_config->inc('num_images', count($prepared));
				$gallery_album->update_info($batch['album_id']);
			}
			// SQLite can also emit a PHP warning on a failed deferred constraint.
			try
			{
				$success = $db->get_transaction() && @$db->sql_transaction('commit');
			}
			catch (\Exception $e)
			{
				// The driver may throw after the server has already committed.
				return null;
			}
			if (!$success)
			{
				// A lost reply can mean COMMIT succeeded. Only the original
				// pending marker proves that these particular copies are unsaved.
				$sql = 'SELECT config_value FROM ' . CONFIG_TEXT_TABLE . "
					WHERE config_name = '$receipt_key'";
				$result = $db->sql_query($sql);
				if (!$result)
				{
					return null;
				}
				$row = $db->sql_fetchrow($result);
				$db->sql_freeresult($result);
				if (!$row || $row['config_value'] !== 'pending:' . $attempt)
				{
					return null;
				}
			}
			return $success;
		}
		finally
		{
			if (!$success && $db->get_transaction())
			{
				$db->sql_transaction('rollback');
			}
			$db->sql_return_on_error(false);
		}
	}

	/**
	 * Prepare a copy for insertion. Return the row or a localised per-file error.
	 * The source stays untouched until the batch and its counts have committed.
	 */
	private function prepare_image($file, $batch, $author, $basename)
	{
		global $user, $gallery_url, $gallery_config, $phpbb_container, $phpbb_dispatcher;

		$source = $file['path'];
		$name = $file['name'];
		$info = @getimagesize($source);
		if (!$info || empty($info['mime']))
		{
			return $name . ' &ndash; ' . $user->lang('NOT_ALLOWED_FILE_TYPE');
		}
		if ($info['mime'] !== \phpbbgallery\core\file\file::mimetype_by_filename($name))
		{
			return $user->lang('FILETYPE_MIMETYPE_MISMATCH', $name, $info['mime']);
		}

		$image_filename = $basename . '.' . $file['extension'];
		$file_link = $gallery_url->path('upload') . $image_filename;
		$error = $user->lang('IMPORT_FILE_FAILED', $name);
		$keep = false;
		try
		{
			$size = @filesize($source);
			if ($size === false || $size === 0 || !@copy($source, $file_link) || $size !== @filesize($file_link))
			{
				return $error;
			}

			$image_tools = $phpbb_container->get('phpbbgallery.core.file.tool');
			$max_width = $gallery_config->get('max_width');
			$max_height = $gallery_config->get('max_height');
			$image_tools->set_image_options($gallery_config->get('max_filesize'), $max_height, $max_width);
			// This service, including its decoded pixels and resize flag, is shared.
			$image_tools->set_image_data($file_link, '', $size, true);

			$additional_sql_data = array();
			/**
			* Event to trigger before mass update
			*
			* @event phpbbgallery.acpimport.update_image_before
			* @var	array	additional_sql_data		array of additional sql_data
			* @var	string	file_link				String with real file link
			* @since 1.2.0
			*/
			$vars = array('additional_sql_data', 'file_link');
			extract($phpbb_dispatcher->trigger_event('phpbbgallery.acpimport.update_image_before', compact($vars)));

			if ($gallery_config->get('allow_resize') && ($info[0] > $max_width || $info[1] > $max_height) &&
				!$this->resize_image($image_tools, $file_link))
			{
				return $error;
			}
			$file_updated = (bool) $image_tools->resized;

			/**
			* Event to trigger before mass update
			*
			* @event phpbbgallery.acpimport.update_image
			* @var	array	additional_sql_data		array of additional sql_data
			* @var	bool	file_updated			is file resized
			* @since 1.2.0
			*/
			$vars = array('additional_sql_data', 'file_updated');
			extract($phpbb_dispatcher->trigger_event('phpbbgallery.acpimport.update_image', compact($vars)));

			if ($batch['filename'] || $batch['image_name'] === '')
			{
				$title = str_replace('_', ' ', substr($name, 0, strrpos($name, '.')));
			}
			else
			{
				$title = str_replace('{NUM}', $batch['num_offset'] + $batch['done_images'], $batch['image_name']);
			}

			$row = array(
				'image_filename'		=> $image_filename,
				'image_name'			=> $title,
				'image_name_clean'		=> utf8_clean_string($title),
				'image_desc'			=> '',
				'image_desc_uid'		=> '',
				'image_desc_bitfield'	=> '',
				'image_user_id'			=> $author['user_id'],
				'image_username'		=> $author['username'],
				'image_username_clean'	=> utf8_clean_string($author['username']),
				'image_user_colour'		=> $author['user_colour'],
				'image_user_ip'			=> $user->ip,
				'image_time'			=> $batch['start_time'] + $batch['done_images'],
				'image_album_id'		=> $batch['album_id'],
				'image_status'			=> (int) \phpbbgallery\core\block::STATUS_APPROVED,
				'filesize_upload'		=> filesize($file_link),
			);
			$row = array_merge($row, $additional_sql_data);
			// A resized photo has a different digest from its original.
			$row['stored_digest'] = @hash_file('sha256', $file_link);
			if ($row['stored_digest'] === false)
			{
				return $error;
			}
			$keep = true;
			return $row;
		}
		finally
		{
			if (!$keep && is_file($file_link) && !@unlink($file_link))
			{
				$this->rejected_copies[$image_filename] = array(
					'name'		=> $file['name'],
					'identity'	=> $this->fingerprint($file_link),
				);
			}
		}
	}

	/** GD can return false or throw on damaged data, even with a readable header. */
	private function resize_image($tools, $path)
	{
		try
		{
			@$tools->read_image();
			if (!$tools->image)
			{
				return false;
			}
			@$tools->resize_image($tools->max_width, $tools->max_height);
			if (!$tools->resized || !$tools->image || @$tools->write_image($path, -1, true) === false)
			{
				return false;
			}
		}
		catch (\Error $e)
		{
			return false;
		}

		clearstatcache(true, $path);
		$saved = @getimagesize($path);
		return $saved && $saved[0] == $tools->image_size['width'] && $saved[1] == $tools->image_size['height'];
	}
}
