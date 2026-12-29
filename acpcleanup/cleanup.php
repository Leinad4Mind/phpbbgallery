<?php
/**
 * phpBB Gallery - ACP CleanUp Extension
 *
 * @package   phpbbgallery/acpcleanup
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007 nickvergessen, 2014 satanasov, 2025 Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\acpcleanup;

use phpbbgallery\core\block;

class cleanup
{
	/** @var \phpbb\db\driver\driver_interface  */
	protected $db;

	/** @var \phpbbgallery\core\file\file  */
	protected $tool;

	/** @var \phpbb\user  */
	protected $user;

	/** @var \phpbb\language\language  */
	protected $language;

	/** @var \phpbbgallery\core\url */
	protected $url;

	/** @var \phpbbgallery\core\album\album  */
	protected $album;

	/** @var \phpbbgallery\core\comment  */
	protected $comment;

	/** @var \phpbbgallery\core\image\image */
	protected $image;

	/** @var \phpbbgallery\core\notification */
	protected $notification;

	/** @var \phpbbgallery\core\log  */
	protected $log;

	/** @var \phpbbgallery\core\moderate  */
	protected $moderate;

	/** @var \phpbbgallery\core\user  */
	protected $gallery_user;

	/** @var string */
	protected $albums_table;

	/** @var string */
	protected $images_table;

	/** @var string */
	protected $comments_table;


	/**
	 * cleanup constructor.
	 *
	 * @param \phpbb\db\driver\driver_interface $db
	 * @param \phpbbgallery\core\file\file      $tool
	 * @param \phpbb\user                       $user
	 * @param \phpbb\language\language          $language
	 * @param \phpbbgallery\core\url            $url
	 * @param \phpbbgallery\core\album\album    $album
	 * @param \phpbbgallery\core\comment        $comment
	 * @param \phpbbgallery\core\image\image    $image
	 * @param \phpbbgallery\core\notification   $notification
	 * @param \phpbbgallery\core\log            $log
	 * @param \phpbbgallery\core\moderate       $moderate
	 * @param \phpbbgallery\core\user           $gallery_user
	 * @param string                            $albums_table
	 * @param string                            $images_table
	 * @param string                            $comments_table
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, \phpbbgallery\core\file\file $tool, \phpbb\user $user, \phpbb\language\language $language,
		\phpbbgallery\core\url $url, \phpbbgallery\core\album\album $album, \phpbbgallery\core\comment $comment,
		\phpbbgallery\core\image\image $image, \phpbbgallery\core\notification $notification, \phpbbgallery\core\log $log, \phpbbgallery\core\moderate $moderate,
		\phpbbgallery\core\user $gallery_user, $albums_table, $images_table, $comments_table)
	{
		$this->db = $db;
		$this->tool = $tool;
		$this->user = $user;
		$this->language = $language;
		$this->url = $url;
		$this->album = $album;
		$this->comment = $comment;
		$this->image = $image;
		$this->notification = $notification;
		$this->log = $log;
		$this->moderate = $moderate;
		$this->gallery_user = $gallery_user;
		$this->albums_table = $albums_table;
		$this->images_table = $images_table;
		$this->comments_table = $comments_table;
	}

	/**
	 * A missing or unreadable source directory cannot establish missing photos.
	 */
	public function source_available()
	{
		$directory = $this->url->path('upload');
		return is_dir($directory) && is_readable($directory) && (DIRECTORY_SEPARATOR === '\\' || is_executable($directory));
	}

	/**
	 * List recoverable source files by the exact value submitted by phpBB.
	 * Rebuild this list at confirmation so newly registered files stay put.
	 */
	public function unregistered_files()
	{
		$registered = array();
		$result = $this->db->sql_query('SELECT image_filename FROM ' . $this->images_table);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$registered[$row['image_filename']] = true;
		}
		$this->db->sql_freeresult($result);

		$directory = $this->url->path('upload');
		$files = array();
		foreach (@scandir($directory) ?: array() as $file)
		{
			if (isset($registered[$file]) || !preg_match('/(?<!_wm)\.(?:webp|png|gif|jpe?g)\z/i', rtrim($file))
				|| preg_match('/image_not_exist|not_authorised|no_hotlinking/', $file)
				|| !is_file($directory . $file) || is_link($directory . $file))
			{
				continue;
			}
			$option = \phpbbgallery\core\file\file::filename_option($file);
			$files[$option['key']] = array('file' => $file, 'label' => $option['label']);
		}
		return $files;
	}

	/** Check that the regular file at this path still matches the open handle. */
	private function matches_file($stat, $current)
	{
		if (!$stat || !$current || ($current['mode'] & 0170000) !== 0100000 || $current['ino'] !== $stat['ino'])
		{
			return false;
		}
		// PHP 7.2/7.3 on Windows has no inode and reports different devices
		// for fstat and lstat. Compare creation time and size in that case.
		if (DIRECTORY_SEPARATOR === '\\' && !$stat['ino'])
		{
			return $current['ctime'] === $stat['ctime'] && $current['size'] === $stat['size'];
		}
		return $current['dev'] === $stat['dev'];
	}

	private function matches_source($stat, $source)
	{
		$current = @lstat($source);
		return $this->matches_file($stat, $current) && $current['size'] === $stat['size'] && $current['mtime'] === $stat['mtime'];
	}

	/**
	 * Keep a potentially unique copy without blocking a retry under its old name.
	 * A hard link reserves the new name without overwriting another file. Leave
	 * the import in place if the filesystem cannot make or verify that link.
	 */
	private function keep_recovery_copy($destination, $copy, $complete, array &$aliases)
	{
		$suffix = $complete ? strrchr(rtrim($destination), '.') : '.part';
		$recovery = dirname($destination) . '/recovered-' . bin2hex(random_bytes(16)) . $suffix;
		if (function_exists('link') && @link($destination, $recovery))
		{
			clearstatcache();
			if ($this->matches_file($copy, @lstat($recovery)) && $this->matches_file($copy, @lstat($destination)))
			{
				if (!@unlink($destination))
				{
					$aliases['CLEAN_RECOVERY_IMPORT'] = array(basename($recovery));
				}
			}
		}
	}

	/**
	 * Reserve the import name exclusively and verify the entire copy before
	 * removing a source. Existing files and failed copies are never consumed.
	 */
	private function move_to_import($source, $destination, &$source_changed = false, array &$aliases = array())
	{
		$input = @fopen($source, 'rb');
		if (!$input)
		{
			return false;
		}
		$output = @fopen($destination, 'xb');
		if (!$output)
		{
			fclose($input);
			return false;
		}

		$stat = fstat($input);
		$bytes = @stream_copy_to_stream($input, $output);
		$copy = fstat($output);
		fclose($input);
		$closed = @fclose($output);
		clearstatcache();
		$current = @lstat($destination);
		if (!$this->matches_file($copy, $current))
		{
			return false;
		}
		$complete = $closed && $stat && $bytes === $stat['size'] && $current['size'] === $bytes;
		$changed = !$this->matches_source($stat, $source);
		if ($complete && !$changed)
		{
			// A rewrite within the same second can have the same size and mtime.
			$digest = @hash_file('sha256', $destination);
			$changed = !$digest || $digest !== @hash_file('sha256', $source);
			clearstatcache();
			if (!$changed && $this->matches_file($copy, @lstat($destination)) && $this->matches_source($stat, $source))
			{
				// Claim the entry before removing it. Another writer can replace the
				// original pathname even after the last lstat. Never unlink that name.
				$claimed = dirname($source) . '/recovered-' . bin2hex(random_bytes(16)) . strrchr(rtrim($source), '.');
				if (@rename($source, $claimed))
				{
					clearstatcache();
					if ($this->matches_source($stat, $claimed) && $this->matches_file($copy, @lstat($destination))
						&& $digest === @hash_file('sha256', $claimed) && $digest === @hash_file('sha256', $destination)
						&& @unlink($claimed))
					{
						return true;
					}
					// Restore a late replacement only if the original name is still free.
					// A link cannot overwrite a third writer. Without links, retain the
					// recovery copy and report both directories to the administrator.
					$replacement = @lstat($claimed);
					if ($replacement && ($replacement['mode'] & 0170000) === 0100000 && function_exists('link') && @link($claimed, $source))
					{
						clearstatcache();
						if ($this->matches_file($replacement, @lstat($claimed)) && $this->matches_file($replacement, @lstat($source)))
						{
							if (!@unlink($claimed))
							{
								$aliases['CLEAN_RECOVERY_SOURCE'] = array(basename($claimed));
							}
						}
					}
					$changed = true;
				}
			}
		}

		// Even a failed rename may mean that the source has disappeared.
		clearstatcache();
		if (!$this->matches_file($copy, @lstat($destination)))
		{
			return false;
		}
		if ($changed || !$this->matches_source($stat, $source))
		{
			$source_changed = true;
			$this->keep_recovery_copy($destination, $copy, $complete, $aliases);
		}
		else
		{
			// Undo only our exclusive copy so the same move can be retried.
			if (!@unlink($destination))
			{
				$aliases['CLEAN_COPY_REMAINS'] = array();
			}
		}
		return false;
	}

	public function delete_files($filenames, $move_to_import = false, array &$recovery_warnings = array())
	{
		$files = $this->unregistered_files();
		$deleted = 0;
		$source_changed = false;
		foreach ($filenames as $name)
		{
			if (!isset($files[$name]))
			{
				continue;
			}
			$file = $files[$name]['file'];
			$source = $this->url->path('upload') . $file;
			$aliases = array();
			$removed = $move_to_import ? $this->move_to_import($source, $this->url->path('import') . $file, $source_changed, $aliases) : @unlink($source);
			// A later retry could remove a replacement. Report the names for inspection.
			foreach ($aliases as $key => $extra_names)
			{
				$recovery_warnings[] = $this->language->lang($key, $files[$name]['label'], ...$extra_names);
			}
			if ($removed)
			{
				$this->tool->delete_cache($file);
				$deleted++;
			}
		}
		if ($deleted)
		{
			$this->log->add_log('admin', 'clean_deletefiles', 0, 0, array('LOG_CLEANUP_DELETE_FILES', $deleted));
		}
		if ($deleted !== count($filenames))
		{
			return $source_changed ? 'CLEAN_SOURCE_CHANGED' : 'CLEAN_ENTRIES_FAILED';
		}
		return $move_to_import ? 'CLEAN_ENTRIES_MOVED' : 'CLEAN_ENTRIES_DONE';
	}

	/**
	 * The moderation service validates each image against a single album.
	 * Derive both that album and its filename map from current database rows.
	 * Albums commit separately. Preserve their actual deletions for the admin
	 * log even if the next album or a post-commit file removal fails.
	 */
	private function delete_matching_images($where, &$removed, $missing_only = false, $include_orphans = false)
	{
		$sql = 'SELECT image_id, image_album_id, image_filename, image_status
			FROM ' . $this->images_table . '
			WHERE ' . $where . '
			ORDER BY image_album_id, image_id';
		$result = $this->db->sql_query($sql);
		$albums = $orphans = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$file = $row['image_filename'];
			if ($missing_only && file_exists($this->url->path('upload') . $file))
			{
				continue;
			}
			if ($row['image_status'] == block::STATUS_ORPHAN)
			{
				if ($include_orphans)
				{
					$orphans[(int) $row['image_id']] = $file;
				}
				continue;
			}
			$albums[(int) $row['image_album_id']][(int) $row['image_id']] = $file;
		}
		$this->db->sql_freeresult($result);

		$removed = array();
		foreach ($albums as $album_id => $files)
		{
			$ok = $this->moderate->delete_images(array_keys($files), $files, $album_id, $deleted);
			$removed += $deleted;
			if (!$ok)
			{
				return false;
			}
		}
		// Incomplete uploads are outside moderation. A concurrent publication
		// must never be treated as an unfinished upload.
		if ($orphans)
		{
			if (!$this->image->can_delete_files($orphans))
			{
				return false;
			}
			$ok = $this->image->delete_orphans(array_keys($orphans), $orphans, $deleted);
			$removed += $deleted;
			return $ok;
		}
		return true;
	}

	public function delete_images($image_ids, &$removed = null)
	{
		$removed = array();
		if (!$this->source_available())
		{
			return 'CLEAN_SOURCE_UNAVAILABLE';
		}
		$ok = $this->delete_matching_images($this->db->sql_in_set('image_id', (array) $image_ids, false, true), $removed, true);
		if ($removed)
		{
			$this->log->add_log('admin', 'clean_deleteentries', 0, 0, array('LOG_CLEANUP_DELETE_ENTRIES', count($removed)));
		}
		if (!$ok)
		{
			return 'CLEAN_ENTRIES_FAILED';
		}
		return $removed ? 'CLEAN_SOURCES_DONE' : 'CLEAN_NO_ACTION';
	}

	/**
	 * Change only records still missing an author and refresh affected albums.
	 */
	public function change_author($author, $image_ids, $comment_ids)
	{
		$changed = false;
		if ($image_ids)
		{
			$where = $this->db->sql_in_set('image_id', $image_ids) . '
				AND image_status <> ' . (int) block::STATUS_ORPHAN . '
				AND image_user_id NOT IN (SELECT user_id FROM ' . USERS_TABLE . ')';
			$sql = 'SELECT image_album_id, image_status
				FROM ' . $this->images_table . '
				WHERE ' . $where;
			$result = $this->db->sql_query($sql);
			$albums = array();
			$count = 0;
			while ($row = $this->db->sql_fetchrow($result))
			{
				$albums[(int) $row['image_album_id']] = true;
				if ($row['image_status'] == block::STATUS_APPROVED || $row['image_status'] == block::STATUS_LOCKED)
				{
					$count++;
				}
			}
			$this->db->sql_freeresult($result);

			$sql = 'UPDATE ' . $this->images_table . '
				SET ' . $this->db->sql_build_array('UPDATE', array(
					'image_user_id'			=> (int) $author['user_id'],
					'image_username'		=> $author['username'],
					'image_username_clean'	=> $author['username_clean'],
					'image_user_colour'		=> $author['user_colour'],
				)) . '
				WHERE ' . $where;
			$this->db->sql_query($sql);
			$changed = $this->db->sql_affectedrows() > 0;
			foreach (array_keys($albums) as $album_id)
			{
				$this->album->update_info($album_id);
			}
			if ($count && $changed)
			{
				$member = clone $this->gallery_user;
				$member->set_user_id($author['user_id']);
				$member->update_images($count);
			}
		}

		if ($comment_ids)
		{
			$sql = 'UPDATE ' . $this->comments_table . '
				SET ' . $this->db->sql_build_array('UPDATE', array(
					'comment_user_id'		=> (int) $author['user_id'],
					'comment_username'		=> $author['username'],
					'comment_user_colour'	=> $author['user_colour'],
				)) . '
				WHERE ' . $this->db->sql_in_set('comment_id', $comment_ids) . '
					AND comment_user_id NOT IN (SELECT user_id FROM ' . USERS_TABLE . ')';
			$this->db->sql_query($sql);
			$changed = $changed || $this->db->sql_affectedrows() > 0;
		}
		return $changed;
	}

	public function delete_author_images($image_ids)
	{
		$where = $this->db->sql_in_set('image_id', (array) $image_ids, false, true) . '
			AND image_user_id NOT IN (SELECT user_id FROM ' . USERS_TABLE . ')';
		$ok = $this->delete_matching_images($where, $removed);
		if ($removed)
		{
			$this->log->add_log('admin', 'clean_deletenoauthors', 0, 0, array('LOG_CLEANUP_DELETE_NO_AUTHOR', count($removed)));
		}
		if (!$ok)
		{
			return 'CLEAN_ENTRIES_FAILED';
		}
		return $removed ? 'CLEAN_AUTHORS_DONE' : 'CLEAN_NO_ACTION';
	}

	public function delete_author_comments($comment_ids)
	{
		$sql = 'SELECT comment_id FROM ' . $this->comments_table . '
			WHERE ' . $this->db->sql_in_set('comment_id', (array) $comment_ids, false, true) . '
				AND comment_user_id NOT IN (SELECT user_id FROM ' . USERS_TABLE . ')';
		$result = $this->db->sql_query($sql);
		$ids = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$ids[] = (int) $row['comment_id'];
		}
		$this->db->sql_freeresult($result);
		if (!$ids)
		{
			return 'CLEAN_NO_ACTION';
		}
		$this->comment->delete_comments($ids);
		$this->log->add_log('admin', 'clean_deletecna', 0, 0, array('LOG_CLEANUP_COMMENT_DELETE_NO_AUTHOR', count($ids)));
		return 'CLEAN_COMMENTS_DONE';
	}

	/**
	 * Delete all albums belonging to the selected personal gallery owners.
	 */
	public function delete_pegas($unwanted_pegas, $obsolete_pegas)
	{
		// Photos and albums commit separately. Do not release files or roll
		// back a transaction belonging to a caller.
		if ($this->db->get_transaction())
		{
			return array('CLEAN_ENTRIES_FAILED');
		}
		// Albums selected as ownerless may have regained their owner since the scan.
		$sql = 'SELECT album_id, album_user_id
			FROM ' . $this->albums_table . '
			WHERE album_user_id <> ' . (int) block::PUBLIC_ALBUM . '
				AND (' . $this->db->sql_in_set('album_user_id', $unwanted_pegas, false, true) . '
					OR (' . $this->db->sql_in_set('album_user_id', $obsolete_pegas, false, true) . '
						AND album_user_id NOT IN (SELECT user_id FROM ' . USERS_TABLE . ')))
			ORDER BY album_id';
		$result = $this->db->sql_query($sql);
		$delete_albums = $delete_pegas = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$delete_albums[] = (int) $row['album_id'];
			$delete_pegas[(int) $row['album_user_id']] = (int) $row['album_user_id'];
		}
		$this->db->sql_freeresult($result);
		if (!$delete_albums)
		{
			return array();
		}

		$where = $this->db->sql_in_set('image_album_id', $delete_albums);
		$ok = $this->delete_matching_images($where, $removed, false, true);
		$this->log_deleted_images('clean_personals', $removed);
		if (!$ok)
		{
			return array('CLEAN_ENTRIES_FAILED');
		}
		// Leave the album and its profile intact if a photo was skipped.
		$result = $this->db->sql_query_limit('SELECT image_id FROM ' . $this->images_table . ' WHERE ' . $where, 1);
		$remaining = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		if ($remaining)
		{
			return array('CLEAN_NO_ACTION');
		}
		// Avoid claiming the removal of an album that another request deleted
		// or that the database skipped. Keep partial trees and profiles intact.
		$this->db->sql_return_on_error(true);
		try
		{
			$sql = 'DELETE FROM ' . $this->albums_table . '
				WHERE ' . $this->db->sql_in_set('album_id', $delete_albums);
			if (!$this->db->sql_transaction('begin') || !$this->db->sql_query($sql) ||
				$this->db->sql_affectedrows() != count($delete_albums))
			{
				return array('CLEAN_ENTRIES_FAILED');
			}
			if (!$this->album->resync_personals() || !$this->db->sql_transaction('commit'))
			{
				return array('SQL_ERROR_OCCURRED');
			}
		}
		finally
		{
			if ($this->db->get_transaction())
			{
				$this->db->sql_transaction('rollback');
			}
			$this->db->sql_return_on_error(false);
		}

		foreach ($delete_albums as $album_id)
		{
			$this->log->add_log('admin', 'clean_personals', 0, 0, array('LOG_ALBUM_DEL_ALBUM', '#' . $album_id));
		}
		$this->notification->delete_albums($delete_albums);
		$this->gallery_user->update_users($delete_pegas, array('personal_album_id' => 0));
		$sql = 'UPDATE ' . PROFILE_FIELDS_DATA_TABLE . "
			SET pf_gallery_palbum = ''
			WHERE " . $this->db->sql_in_set('user_id', $delete_pegas);
		$this->db->sql_query($sql);

		$return = array();
		if (array_intersect($obsolete_pegas, $delete_pegas))
		{
			$return[] = 'CLEAN_PERSONALS_DONE';
		}
		if (array_intersect($unwanted_pegas, $delete_pegas))
		{
			$return[] = 'CLEAN_PERSONALS_BAD_DONE';
		}
		return $return;
	}

	public function prune($pattern)
	{
		if (empty($pattern['image_album_id']))
		{
			return 'CLEAN_PRUNE_NO_PATTERN';
		}
		$where = array();
		foreach ($pattern as $field => $value)
		{
			if ($field === 'image_album_id' || $field === 'image_user_id')
			{
				$where[] = $this->db->sql_in_set($field, array_map('intval', explode(',', $value)));
			}
			else if (in_array($field, array('image_time', 'image_comments', 'image_rates', 'image_rate_avg'), true) && is_numeric($value))
			{
				$where[] = $field . ' < ' . (int) $value;
			}
			else
			{
				return 'CLEAN_PRUNE_NO_PATTERN';
			}
		}
		$ok = $this->delete_matching_images(implode(' AND ', $where), $removed);
		$this->log_deleted_images('clean_prune', $removed);
		if (!$ok)
		{
			return 'CLEAN_ENTRIES_FAILED';
		}
		return $removed ? 'CLEAN_PRUNE_DONE' : 'CLEAN_NO_ACTION';
	}

	/** Log confirmed removals even if a later album or file failed. */
	private function log_deleted_images($action, $removed)
	{
		foreach ($removed as $image_id => $filename)
		{
			$this->log->add_log('admin', $action, 0, 0, array('LOG_GALLERY_DELETED', '#' . $image_id));
		}
	}

	public function lang_prune_pattern($pattern)
	{
		if (isset($pattern['image_album_id']))
		{
			$pattern['image_album_id'] = array_map('intval', explode(',', $pattern['image_album_id']));
		}
		if (isset($pattern['image_user_id']))
		{
			$pattern['image_user_id'] = array_map('intval', explode(',', $pattern['image_user_id']));
		}

		$lang_pattern = '';
		foreach ($pattern as $field => $value)
		{
			$field = (strpos($field, 'image_') === 0) ? substr($field, 6) : $field;

			switch ($field)
			{
				case 'album_id':
					$sql = 'SELECT album_name
						FROM ' . $this->albums_table . '
						WHERE ' . $this->db->sql_in_set('album_id', $value) . '
						ORDER BY album_id ASC';
					$result = $this->db->sql_query($sql);
					$value = '';
					while ($row = $this->db->sql_fetchrow($result))
					{
						$value .= (($value) ? ', ' : '') . $row['album_name'];
					}
					$this->db->sql_freeresult($result);
				break;

				case 'user_id':
					$sql = 'SELECT user_id, user_colour, username
						FROM ' . USERS_TABLE . '
						WHERE ' . $this->db->sql_in_set('user_id', $value) . '
						ORDER BY user_id ASC';
					$result = $this->db->sql_query($sql);
					$value = '';
					while ($row = $this->db->sql_fetchrow($result))
					{
						$value .= (($value) ? ', ' : '') . get_username_string('full', $row['user_id'], (($row['user_id'] != ANONYMOUS) ? $row['username'] : $this->language->lang('GUEST')), $row['user_colour']);
					}
					$this->db->sql_freeresult($result);
				break;

				case 'time':
					$value = $this->user->format_date($value, false, true);
				break;

				case 'rate_avg':
					$value = ($value / 100);
				break;
			}
			$lang_pattern .= (($lang_pattern) ? '<br />' : '') . $this->language->lang('PRUNE_PATTERN_' . strtoupper($field), $value);
		}

		return $lang_pattern;
	}
}
