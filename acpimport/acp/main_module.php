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
			));
			if (!$import_schema || ($creating_album && !$this->commit_personal_album()))
			{
				if ($creating_album && $db->get_transaction())
				{
					$db->sql_transaction('rollback');
				}
				if ($import_schema)
				{
					@unlink($gallery_url->path('import') . $import_schema . '.json');
				}
				trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
			}

			meta_refresh(2, $this->u_action . "&amp;import_schema=$import_schema");
			trigger_error('IMPORT_SCHEMA_CREATED');
		}

		foreach ($this->import_files() as $key => $file)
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
			'L_IMPORT_DIR_EMPTY'			=> sprintf($user->lang['IMPORT_DIR_EMPTY'], $gallery_url->path('import')),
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
	private function import_files()
	{
		global $gallery_config;

		$files = array();
		foreach ($this->open_import_directory() as $entry)
		{
			$extension = strtolower(rtrim($entry->getExtension()));
			$extension = ($extension === 'jpeg') ? 'jpg' : $extension;
			if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true) || !$gallery_config->get('allow_' . $extension) ||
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
	private function create_import_schema($batch, $token = null)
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
		if (!@fclose($fp) || !$written)
		{
			@unlink($path);
			return false;
		}
		return $token;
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
		$fp = null;
		if (!$valid || is_link($path) || (file_exists($path) && (!is_file($path) || !($fp = @fopen($path, 'r+b')))))
		{
			trigger_error($user->lang('MISSING_IMPORT_SCHEMA', $token . '.json') . adm_back_link($this->u_action), E_USER_WARNING);
		}
		if ($fp && !flock($fp, LOCK_EX | LOCK_NB, $busy))
		{
			fclose($fp);
			trigger_error($user->lang($busy ? 'IMPORT_IN_PROGRESS' : 'IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
		}

		// Each group writes a receipt in the same transaction as its rows. A request
		// that stopped after COMMIT can finish cleanup without saving the rows again.
		$receipt_key = 'phpbbgallery_import_' . $token;
		try
		{
			$contents = $fp ? stream_get_contents($fp) : '';
			$sql = 'SELECT config_value FROM ' . CONFIG_TEXT_TABLE . "
				WHERE config_name = '$receipt_key'";
			$result = $db->sql_query($sql);
			$row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);

			$pending = $row && preg_match('/^pending:([a-f0-9]{32})$/D', $row['config_value'], $match);
			$files = $keys = array();
			if ($contents !== '')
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
				$receipt = $this->import_group($receipt_key, $batch, $keys, $files, $pending ? $match[1] : '', $fp, $log_digest);
				if ($receipt === null)
				{
					trigger_error($user->lang('IMPORT_CHECK_STATUS') . adm_back_link($this->u_action), E_USER_WARNING);
				}
			}
			else
			{
				$receipt = json_decode($row['config_value'], true);
			}
			if (!isset($receipt['originals'], $receipt['errors'], $receipt['next']) ||
				!is_array($receipt['originals']) || !is_array($receipt['errors']) ||
				!is_string($receipt['next']) || ($receipt['next'] !== '' && !preg_match('/^[a-f0-9]{32}$/D', $receipt['next'])))
			{
				trigger_error($user->lang('IMPORT_SCHEMA_FAILED') . adm_back_link($this->u_action), E_USER_WARNING);
			}

			// Earlier receipts contained only the delta for this group.
			if (!isset($receipt['done_images'], $receipt['remaining']))
			{
				$receipt['done_images'] = ($batch['done_images'] ?? 0) + count($receipt['originals']);
				$receipt['remaining'] = count($batch['images'] ?? array());
				$receipt['errors'] = array_merge($batch['errors'] ?? array(), $receipt['errors']);
			}
			$next = $receipt['next'];
			// A different photo may now occupy the same import path.
			foreach ($receipt['originals'] as $key => $original)
			{
				if (isset($files[$key], $original['stored'], $original['digest']) && in_array($key, $keys, true) &&
					is_file($gallery_url->path('upload') . $original['stored']) &&
					@hash_file('sha256', $files[$key]['path']) === $original['digest'])
				{
					@unlink($files[$key]['path']);
				}
			}
			// Invalidate under lock for callers that already opened this checkpoint.
			$invalidated = $contents === '' || @ftruncate($fp, 0);
		}
		finally
		{
			if ($fp)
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
		$next = '';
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
				$digest = @hash_file('sha256', $file['path']);
				$data = $digest === false ? $user->lang('IMPORT_FILE_FAILED', $file['name']) : $this->prepare_image($file, $batch, $author, $this->attempt_name($attempt, $slot));
				if (!is_array($data))
				{
					$batch['errors'][] = $data;
					continue;
				}
				$prepared[$key] = $data;
				$originals[$key] = array('stored' => $data['image_filename'], 'digest' => $digest);
				$batch['done_images']++;
			}

			// Keep enough information to display the result even if the old
			// checkpoint is gone. Earlier errors travel in the next checkpoint
			// until the final group, when they belong in the receipt instead.
			$next = $batch['images'] ? $this->create_import_schema($batch, $this->attempt_name($attempt, 'next')) : '';
			$receipt = array(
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
			if (!$size || !@copy($source, $file_link) || $size !== @filesize($file_link))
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
			$keep = true;
			return $row;
		}
		finally
		{
			if (!$keep)
			{
				@unlink($file_link);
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
