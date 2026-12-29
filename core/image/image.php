<?php
/**
 * phpBB Gallery - Core Extension
 *
 * @package   phpbbgallery/core
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2014 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\core\image;

class image
{
	/** @var \phpbb\db\driver\driver_interface  */
	protected $db;

	/** @var \phpbb\user  */
	protected $user;

	/** @var \phpbb\language\language  */
	protected $language;

	/** @var \phpbb\template\template  */
	protected $template;

	/** @var \phpbb\event\dispatcher_interface  */
	protected $phpbb_dispatcher;

	/** @var \phpbbgallery\core\auth\auth  */
	protected $gallery_auth;

	/** @var \phpbbgallery\core\album\album  */
	protected $album;

	/** @var \phpbbgallery\core\config  */
	protected $gallery_config;

	/** @var \phpbb\controller\helper  */
	protected $helper;

	/** @var \phpbbgallery\core\url  */
	protected $url;

	/** @var \phpbbgallery\core\log  */
	protected $gallery_log;

	/** @var \phpbbgallery\core\notification\helper  */
	protected $notification_helper;

	/** @var \phpbbgallery\core\cache  */
	protected $gallery_cache;

	/** @var \phpbbgallery\core\report  */
	protected $gallery_report;

	/** @var \phpbbgallery\core\user  */
	protected $gallery_user;

	/** @var \phpbbgallery\core\contest  */
	protected $contest;

	/** @var \phpbbgallery\core\file\file  */
	protected $file;

	/** @var   */
	protected $table_images;

	const IMAGE_SHOW_IP = 128;
	const IMAGE_SHOW_RATINGS = 64;
	const IMAGE_SHOW_USERNAME = 32;
	const IMAGE_SHOW_VIEWS = 16;
	const IMAGE_SHOW_TIME = 8;
	const IMAGE_SHOW_IMAGENAME = 4;
	const IMAGE_SHOW_COMMENTS = 2;
	const IMAGE_SHOW_ALBUM = 1;

	/**
	 * construct
	 *
	 * @param \phpbb\db\driver\driver_interface      $db
	 * @param \phpbb\user                            $user
	 * @param \phpbb\language\language               $language
	 * @param \phpbb\template\template               $template
	 * @param \phpbb\event\dispatcher_interface      $phpbb_dispatcher
	 * @param \phpbbgallery\core\auth\auth           $gallery_auth
	 * @param \phpbbgallery\core\album\album         $album
	 * @param \phpbbgallery\core\config              $gallery_config
	 * @param \phpbb\controller\helper               $helper
	 * @param \phpbbgallery\core\url                 $url
	 * @param \phpbbgallery\core\log                 $gallery_log
	 * @param \phpbbgallery\core\notification\helper $notification_helper
	 * @param \phpbbgallery\core\report              $report
	 * @param \phpbbgallery\core\cache               $gallery_cache
	 * @param \phpbbgallery\core\user                $gallery_user
	 * @param \phpbbgallery\core\contest             $contest
	 * @param \phpbbgallery\core\file\file           $file
	 * @param                                        $table_images
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, \phpbb\user $user, \phpbb\language\language $language,
		\phpbb\template\template $template, \phpbb\event\dispatcher_interface $phpbb_dispatcher, \phpbbgallery\core\auth\auth $gallery_auth,
		\phpbbgallery\core\album\album $album, \phpbbgallery\core\config $gallery_config, \phpbb\controller\helper $helper,
		\phpbbgallery\core\url $url, \phpbbgallery\core\log $gallery_log, \phpbbgallery\core\notification\helper $notification_helper,
		\phpbbgallery\core\report $report, \phpbbgallery\core\cache $gallery_cache, \phpbbgallery\core\user $gallery_user,
		\phpbbgallery\core\contest $contest, \phpbbgallery\core\file\file $file,
		$table_images)
	{
		$this->db = $db;
		$this->user = $user;
		$this->language = $language;
		$this->template = $template;
		$this->phpbb_dispatcher = $phpbb_dispatcher;
		$this->gallery_auth = $gallery_auth;
		$this->album = $album;
		$this->gallery_config = $gallery_config;
		$this->helper = $helper;
		$this->url = $url;
		$this->gallery_log = $gallery_log;
		$this->notification_helper = $notification_helper;
		$this->gallery_cache = $gallery_cache;
		$this->gallery_report = $report;
		$this->gallery_user = $gallery_user;
		$this->contest = $contest;
		$this->file = $file;
		$this->table_images = $table_images;
	}

	public function get_new_author_info($username)
	{
		// Who is the new uploader?
		if (!$username)
		{
			return false;
		}
		$user_id = 0;
		if ($username)
		{
			if (!function_exists('user_get_id_name'))
			{
				$this->url->_include('functions_user', 'phpbb');
			}
			user_get_id_name($user_id, $username);
		}

		if (empty($user_id))
		{
			return false;
		}

		$sql = 'SELECT username, user_colour, user_id
			FROM ' . USERS_TABLE . '
			WHERE user_id = ' . (int) $user_id[0];
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $row;
	}

	public function can_delete_files($filenames)
	{
		return $this->file->can_delete($filenames);
	}

	/** Remove the physical files after commit and return any paths that still need cleanup. */
	public function delete_files($filenames)
	{
		return $this->file->delete($filenames);
	}

	/**
	 * Delete an image completely.
	 *
	 * @param    array $images Array with the image_id(s)
	 * @param    array $filenames Array with filenames for the image_ids. If a filename is missing it's queried from the database.
	 *                                    Format: $image_id => $filename
	 * @param bool $resync_albums
	 * @param    bool $skip_files If set to true, we won't try to delete the source files.
	 * @return bool
	 */
	public function delete_images($images, $filenames = array(), $resync_albums = true, $skip_files = false)
	{
		return $this->remove_images($images, $filenames, $resync_albums, $skip_files);
	}

	/** Do not prune an upload another request has just published. */
	public function delete_orphans($images, $filenames = array(), &$removed = null)
	{
		$scope = ' AND image_status = ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN;
		return $this->remove_images($images, $filenames, false, false, $scope, null, $removed);
	}

	/** Restrict both the removal and its dependent rows to the moderated album. */
	public function delete_moderated_images($images, $filenames, $album_id, callable $delete_related, &$removed = null, $pending_only = false, &$error = null)
	{
		$scope = ' AND image_album_id = ' . (int) $album_id;
		$scope .= $pending_only ? ' AND image_status = ' . (int) \phpbbgallery\core\block::STATUS_UNAPPROVED :
			' AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN;
		$error = 'SQL_ERROR_OCCURRED';
		return $this->remove_images($images, $filenames, true, false, $scope, $delete_related, $removed, $error);
	}

	/** Return true only if this operation changed the driver's error mode. */
	private function enable_error_returns()
	{
		if (!empty($this->db->return_on_error))
		{
			return false;
		}

		$this->db->sql_return_on_error(true);
		return true;
	}

	private function finish_moderation($own_transaction, $changed_error_mode)
	{
		try
		{
			if ($own_transaction && $this->db->get_transaction())
			{
				$this->db->sql_transaction('rollback');
			}
		}
		finally
		{
			if ($changed_error_mode)
			{
				$this->db->sql_return_on_error(false);
			}
		}
	}

	private function remove_images($images, $filenames, $resync_albums, $skip_files, $scope = '', $delete_related = null, &$removed = null, &$error = null)
	{
		$removed = array();
		if (empty($images))
		{
			return true;
		}
		// Nested callers must defer file removal until their own commit.
		if (!$skip_files && $this->db->get_transaction())
		{
			return false;
		}
		if (!$skip_files)
		{
			$filenames += $this->get_filenames(array_diff($images, array_keys($filenames)));
		}

		/**
		* Event delete images
		*
		* @event phpbbgallery.core.image.delete_images
		* @var	array	images			array of the image ids we are deleting
		* @var	array	filenames		array of the image filenames
		* @since 1.2.0
		*/
		$vars = array('images', 'filenames');
		extract($this->phpbb_dispatcher->trigger_event('phpbbgallery.core.image.delete_images', compact($vars)));

		$sql = 'SELECT image_id, image_album_id, image_filename, image_status, image_user_id, image_comments, image_contest_rank
			FROM ' . $this->table_images . '
			WHERE ' . $this->db->sql_in_set('image_id', $images, false, true);
		$result = $this->db->sql_query($sql . $scope . ' ORDER BY image_id');
		if (!$result)
		{
			return false;
		}
		$rows = $this->db->sql_fetchrowset($result);
		$this->db->sql_freeresult($result);

		$own_transaction = !$this->db->get_transaction();
		if (!$own_transaction && count($rows) !== count(array_unique($images)))
		{
			return false;
		}
		if ($own_transaction && !$this->db->sql_transaction('begin'))
		{
			return false;
		}
		$deleted = $counts = $albums = $contests = $targets = array();
		$changed_error_mode = $delete_related && $this->enable_error_returns();
		try
		{
			// Acquire album locks before photo rows, in the same order as
			// publication. A tree deletion already owns its transaction.
			if ($own_transaction && $resync_albums)
			{
				$album_ids = array_unique(array_map('intval', array_column($rows, 'image_album_id')));
				sort($album_ids);
				foreach ($album_ids as $album)
				{
					if (!$this->album->lock_image_count($album))
					{
						return false;
					}
				}
			}

			// A second moderator may have read the same selection. Only the
			// request that removes the observed row owns its files and credits.
			foreach ($rows as $row)
			{
				$id = (int) $row['image_id'];
				$album = (int) $row['image_album_id'];
				$status = (int) $row['image_status'];
				$author = (int) $row['image_user_id'];
				$sql = 'DELETE FROM ' . $this->table_images . '
					WHERE ' . $this->db->sql_build_array('DELETE', array(
						'image_id'			=> $id,
						'image_album_id'	=> $album,
						'image_status'		=> $status,
						'image_user_id'		=> $author,
						'image_comments'	=> (int) $row['image_comments'],
						'image_filename'	=> (string) $row['image_filename'],
					));
				if (!$this->db->sql_query($sql))
				{
					return false;
				}
				if ($this->db->sql_affectedrows() != 1)
				{
					if (!$own_transaction)
					{
						// An enclosing album removal must roll back the whole tree.
						return false;
					}
					continue;
				}

				$deleted[$id] = $row['image_filename'];
				$albums[$album] = $album;
				if ($row['image_contest_rank'])
				{
					$contests[$album] = $album;
				}
				if ($status === \phpbbgallery\core\block::STATUS_UNAPPROVED)
				{
					$targets[$album][$id] = $author;
				}
				else if ($status === \phpbbgallery\core\block::STATUS_APPROVED || $status === \phpbbgallery\core\block::STATUS_LOCKED)
				{
					if (!isset($counts[$author]))
					{
						$counts[$author] = array('image_user_id' => $author, 'images' => 0, 'comments' => 0);
					}
					$counts[$author]['images']++;
					$counts[$author]['comments'] += (int) $row['image_comments'];
				}
			}

			if ($deleted && $delete_related)
			{
				if (!$this->can_delete_files($deleted))
				{
					$error = 'NO_WRITE_ACCESS';
					return false;
				}
				$delete_related(array_keys($deleted));
			}
			if (!$this->db->get_transaction())
			{
				return false;
			}
			ksort($counts);
			$this->apply_counts($counts, false);
			if (!$this->db->get_transaction())
			{
				return false;
			}
			$this->contest->resync_albums(array_values($contests));
			if ($resync_albums)
			{
				foreach ($albums as $album)
				{
					$this->album->update_info($album);
				}
			}
			if (!$this->db->get_transaction() || ($own_transaction && !$this->db->sql_transaction('commit')))
			{
				return false;
			}
		}
		finally
		{
			$this->finish_moderation($own_transaction, $changed_error_mode);
		}

		$removed = $deleted;
		$failed = $deleted && !$skip_files && $this->delete_files($deleted);
		if ($failed)
		{
			$error = 'GALLERY_DELETE_FILES_REMAIN';
		}
		foreach ($targets as $album => $target)
		{
			// Rows are processed by ascending ID. Retain the last ID of each
			// author, even when several authors share the same album.
			$last_by_author = array_flip($target);
			$this->notification_helper->notify('not_approved', array(
				'targets'	=> array_keys($last_by_author),
				'last_by_author' => $last_by_author,
				'album_id'	=> $album,
				'last_image'	=> max(array_keys($target)),
			));
		}

		return !$failed;
	}

	/**
	* Get the real filenames, so we can load/delete/edit the image-file.
	*
	* @param	mixed		$images		Array or integer with the image_id(s)
	* @return	array		Format: $image_id => $filename
	*/
	public function get_filenames($images)
	{
		if (empty($images))
		{
			return array();
		}

		$filenames = array();
		$sql = 'SELECT image_id, image_filename
			FROM ' . $this->table_images . '
			WHERE ' . $this->db->sql_in_set('image_id', $images);
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$filenames[(int) $row['image_id']] = $row['image_filename'];
		}
		$this->db->sql_freeresult($result);

		return $filenames;
	}

	/**
	 * Generate link to image
	 *
	 * @param    string $content what's in the link: image_name, thumbnail, fake_thumbnail, medium or lastimage_icon
	 * @param    string $mode where does the link lead to: highslide, lytebox, lytebox_slide_show, image_page, image, none
	 * @param    int $image_id
	 * @param    string $image_name
	 * @param    int $album_id
	 * @param    bool $is_gif we need to know whether we display a gif, so we can use a better medium-image
	 * @param    bool $count shall the image-link be counted as view? (Set to false from image_page.php to deny double increment)
	 * @param    string $additional_parameters additional parameters for the url, (starting with &amp;)
	 * @param int $next_image
	 * @return mixed
	 */
	public function generate_link($content, $mode, $image_id, $image_name, $album_id, $is_gif = false, $count = true, $additional_parameters = '', $next_image = 0)
	{
		$image_page_url = $this->helper->route('phpbbgallery_core_image', array('image_id' => (int) $image_id));
		//$image_page_url = $phpbb_ext_gallery_url->append_sid('image_page', "album_id=$album_id&amp;image_id=$image_id{$additional_parameters}");
		//$image_url = $phpbb_ext_gallery_url->append_sid('image', "album_id=$album_id&amp;image_id=$image_id{$additional_parameters}" . ((!$count) ? '&amp;view=no_count' : ''));
		$image_url = $this->url->show_image($image_id, 'medium');
		$thumb_url = $this->url->show_image($image_id, 'mini');
		$medium_url = $this->url->show_image($image_id, 'medium');
		//$medium_url = $phpbb_ext_gallery_url->append_sid('image', "mode=medium&amp;album_id=$album_id&amp;image_id=$image_id{$additional_parameters}");
		switch ($content)
		{
			case 'image_name':
				$shorten_image_name = $image_name;
				$content = '<span style="font-weight: bold; display: inline;">' . $shorten_image_name . '</span>';
			break;
			case 'image_name_unbold':
				$shorten_image_name = $image_name;
				$content = $shorten_image_name;
			break;
			case 'thumbnail':
				$content = '<img src="{U_THUMBNAIL}" alt="{IMAGE_NAME}" title="{IMAGE_NAME}" style="max-width: 100%; max-height: 100%"/>';
				$content = str_replace(array('{U_THUMBNAIL}', '{IMAGE_NAME}'), array($thumb_url, $image_name), $content);
			break;
			case 'fake_thumbnail':
				$content = '<img src="{U_THUMBNAIL}" alt="{IMAGE_NAME}" title="{IMAGE_NAME}" style="max-width: {FAKE_THUMB_SIZE}px; max-height: {FAKE_THUMB_SIZE}px;" />';
				$content = str_replace(array('{U_THUMBNAIL}', '{IMAGE_NAME}', '{FAKE_THUMB_SIZE}'), array($thumb_url, $image_name, $this->gallery_config->get('mini_thumbnail_size')), $content);
			break;
			case 'medium':
				$content = '<img src="{U_MEDIUM}" alt="{IMAGE_NAME}" title="{IMAGE_NAME}" class="postimage" />';
				$content = str_replace(array('{U_MEDIUM}', '{IMAGE_NAME}'), array($medium_url, $image_name), $content);
				//cheat for animated/transparent gif
				if ($is_gif)
				{
					$content = '<img src="{U_MEDIUM}" alt="{IMAGE_NAME}" title="{IMAGE_NAME}" style="max-width: {MEDIUM_WIDTH_SIZE}px; max-height: {MEDIUM_HEIGHT_SIZE}px;" />';
					$content = str_replace(array('{U_MEDIUM}', '{IMAGE_NAME}', '{MEDIUM_HEIGHT_SIZE}', '{MEDIUM_WIDTH_SIZE}'), array($image_url, $image_name, $this->gallery_config->get('medium_height'), $this->gallery_config->get('medium_width')), $content);
				}
			break;
			case 'lastimage_icon':
				$content = $this->user->img('icon_topic_latest', 'VIEW_LATEST_IMAGE');
			break;
		}

		$url = $image_page_url;

		switch ($mode)
		{
			case 'image_page':
				$tpl = '<a href="{IMAGE_URL}" title="{IMAGE_NAME}" style="display: inline;">{CONTENT}</a>';
			break;
			case 'image_page_next':
				$tpl = '<a href="{IMAGE_URL}" title="{IMAGE_NAME}" class="right-box right">{CONTENT}</a>';
			break;
			case 'image_page_prev':
				$tpl = '<a href="{IMAGE_URL}" title="{IMAGE_NAME}" class="left-box left">{CONTENT}</a>';
			break;
			case 'image':
				$url = $image_url;
				$tpl = '<a href="{IMAGE_URL}" title="{IMAGE_NAME}">{CONTENT}</a>';
			break;
			case 'none':
				$tpl = '{CONTENT}';
			break;
			case 'next':
				if ($next_image)
				{
					$url = $this->url->append_sid('image_page', "album_id=$album_id&amp;image_id=$next_image{$additional_parameters}");
					$tpl = '<a href="{IMAGE_URL}" title="{IMAGE_NAME}">{CONTENT}</a>';
				}
				else
				{
					$tpl = '{CONTENT}';
				}
			break;
			default:
				$url = $image_url;

				$tpl = '{CONTENT}';

				/**
				* Event generate link
				*
				* @event phpbbgallery.core.image.generate_link
				* @var	string	mode	type of link
				* @var	string	tpl		html to be outputted
				* @since 1.2.0
				*/
				$vars = array('mode', 'tpl');
				extract($this->phpbb_dispatcher->trigger_event('phpbbgallery.core.image.generate_link', compact($vars)));//@todo: Correctly identify the event
			break;
		}

		return str_replace(array('{IMAGE_URL}', '{IMAGE_NAME}', '{CONTENT}'), array($url, $image_name, $content), $tpl);
	}

	/**
	* Handle user- & total image_counter
	*
	* @param	array	$image_id_ary	array with the image_ids which changed their status
	* @param	bool	$add			are we adding or removing the images
	* @param	bool	$readd			Count pending images instead of visible images.
	*/
	public function handle_counter($image_id_ary, $add, $readd = false)
	{
		if (empty($image_id_ary))
		{
			return;
		}

		// Locked photos remain visible. A pending photo first counts on approval or lock.
		$statuses = $readd ? array(\phpbbgallery\core\block::STATUS_UNAPPROVED) :
			array(\phpbbgallery\core\block::STATUS_APPROVED, \phpbbgallery\core\block::STATUS_LOCKED);
		$sql = 'SELECT image_user_id, COUNT(image_id) AS images, SUM(image_comments) AS comments
			FROM ' . $this->table_images . '
			WHERE ' . $this->db->sql_in_set('image_status', $statuses) . '
				AND ' . $this->db->sql_in_set('image_id', (array) $image_id_ary) . '
			GROUP BY image_user_id
			ORDER BY image_user_id';
		$result = $this->db->sql_query($sql);
		$counts = $this->db->sql_fetchrowset($result);
		$this->db->sql_freeresult($result);

		$this->apply_counts($counts, $add);
	}

	/** Apply per-author totals in stable order for both status changes and deletions. */
	private function apply_counts($counts, $add)
	{
		$transaction = $this->db->get_transaction();
		$num_images = $num_comments = 0;
		foreach ($counts as $row)
		{
			$num_images += (int) $row['images'];
			$num_comments += (int) $row['comments'];

			// Keep the shared user service bound to the current session.
			$member = $this->gallery_user;
			if (!$member->is_user($row['image_user_id']))
			{
				$member = clone $this->gallery_user;
				$member->set_user_id($row['image_user_id']);
			}
			if ($add || $member->entry_exists !== false)
			{
				$member->update_images($add ? (int) $row['images'] : -(int) $row['images']);
				// phpBB automatically rolls back the transaction on an insert error.
				if ($transaction && !$this->db->get_transaction())
				{
					return;
				}
			}
		}

		if (!$num_images)
		{
			return;
		}

		if ($add)
		{
			$this->gallery_config->inc('num_images', (int) $num_images);
			if (!$transaction || $this->db->get_transaction())
			{
				$this->gallery_config->inc('num_comments', (int) $num_comments);
			}
		}
		else
		{
			$this->gallery_config->dec('num_images', (int) $num_images);
			if (!$transaction || $this->db->get_transaction())
			{
				$this->gallery_config->dec('num_comments', (int) $num_comments);
			}
		}
	}

	public function get_image_data($image_id)
	{
		if (empty($image_id))
		{
			return;
		}

		$sql = 'SELECT * FROM ' . $this->table_images .' WHERE image_id = ' . (int) $image_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if ($row)
		{
			return $row;
		}
	}

	/**
	 * Return non-orphan image IDs that actually belong to an album.
	 *
	 * @param array|int $image_ids
	 * @param int       $album_id
	 * @return array
	 */
	public function get_image_ids_by_album($image_ids, $album_id)
	{
		return array_keys($this->get_album_image_names($image_ids, $album_id));
	}

	/** Read names and IDs together, without reusing a previous move's cached selection. */
	private function get_album_image_names($image_ids, $album_id)
	{
		$image_ids = array_values(array_unique(array_map('intval', (array) $image_ids)));
		$album_id = (int) $album_id;
		if (empty($image_ids) || !$album_id)
		{
			return array();
		}

		$sql = 'SELECT image_id, image_name
			FROM ' . $this->table_images . '
			WHERE image_album_id = ' . (int) $album_id . '
				AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . '
				AND ' . $this->db->sql_in_set('image_id', $image_ids);
		$result = $this->db->sql_query($sql);
		if (!$result)
		{
			return array();
		}
		// Preserve the requested order and keep empty or numeric titles.
		$names = array_fill_keys($image_ids, null);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$names[(int) $row['image_id']] = (string) $row['image_name'];
		}
		$this->db->sql_freeresult($result);

		return array_filter($names, 'is_string');
	}

	/** Recover a source lost during COMMIT under the same lock as publication and removal. */
	public function recover_upload($album_id, $image_id, callable $restore)
	{
		if (!$this->db->sql_transaction('begin') || !$this->album->lock_image_count($album_id))
		{
			return false;
		}
		$restored = $restore($album_id);
		if ($restored === null || !$this->db->get_transaction())
		{
			// A different request owns the row now. The caller rolls back the lock.
			return false;
		}
		if ($restored)
		{
			return $this->db->sql_transaction('commit');
		}

		// If the disk also refused recovery, return to a draft without sending
		// approval notifications or leaving an inaccessible photo credited.
		$this->handle_counter(array($image_id), false);
		$sql = 'UPDATE ' . $this->table_images . '
			SET image_status = ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . '
			WHERE image_id = ' . (int) $image_id . '
				AND image_album_id = ' . (int) $album_id;
		if (!$this->db->get_transaction() || !$this->db->sql_query($sql) || $this->db->sql_affectedrows() != 1)
		{
			return false;
		}
		$this->album->update_info($album_id);
		if ($this->db->get_transaction())
		{
			$this->db->sql_transaction('commit');
		}
		return false;
	}

	/** Claim a single pending upload and its credit under the album lock. */
	public function publish_upload($album_id, $image_id, $filename, $changes, &$error)
	{
		$slots = $this->album->lock_publication_slots($album_id, true);
		if ($slots === false)
		{
			return false;
		}
		if (!$slots)
		{
			$error = 'QUOTA_REACHED';
			return false;
		}

		// A staged file can disappear while the author edits the details or
		// while this request waits for the album lock. Keep the draft for retry.
		$source = $this->url->path('upload') . $filename;
		clearstatcache(true, $source);
		if (!is_file($source) || !is_readable($source) || !@filesize($source))
		{
			$error = 'INVALID_IMAGE';
			return false;
		}

		$sql = 'UPDATE ' . $this->table_images . '
			SET ' . $this->db->sql_build_array('UPDATE', $changes) . '
			WHERE image_id = ' . (int) $image_id . '
				AND image_album_id = ' . (int) $album_id . '
				AND image_user_id = ' . (int) $this->user->data['user_id'] . '
				AND image_status = ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . "
				AND image_filename = '" . $this->db->sql_escape($filename) . "'";
		if (!$this->db->sql_query($sql))
		{
			return false;
		}
		if ($this->db->sql_affectedrows() != 1)
		{
			$error = 'UPLOAD_NO_FILE';
			return false;
		}

		$this->album->update_info($album_id);
		if (!$this->db->get_transaction())
		{
			return false;
		}
		// Another request may have created the member's Gallery row while we waited.
		$this->gallery_user->load_data();
		if (!$this->db->get_transaction())
		{
			return false;
		}
		$this->handle_counter(array($image_id), true);
		return $this->db->get_transaction();
	}

	/**
	 * Only the request that changes the observed status may update credits or
	 * notify members. Process overlapping selections in the same lock order.
	 *
	 * @return array|false|null Changed rows, false for a full album, null on database failure.
	 */
	private function change_status($image_ids, $album_id, $status)
	{
		$image_ids = array_unique(array_map('intval', (array) $image_ids));
		if (empty($image_ids) || !(int) $album_id)
		{
			return array();
		}

		$pending = \phpbbgallery\core\block::STATUS_UNAPPROVED;
		$changed = $counted = array();
		$own_transaction = !$this->db->get_transaction();
		if ($own_transaction && !$this->db->sql_transaction('begin'))
		{
			return null;
		}
		$changed_error_mode = $own_transaction && $this->enable_error_returns();
		try
		{
			// Another moderator may have changed the same pending photos while
			// this request waited for a slot. Read their status under the lock.
			$slots = $status === $pending ? $this->album->lock_image_count($album_id) :
				$this->album->lock_publication_slots($album_id);
			if ($slots === false)
			{
				return null;
			}
			$sql = 'SELECT image_id, image_status, image_name, image_user_id
				FROM ' . $this->table_images . '
				WHERE image_album_id = ' . (int) $album_id . '
					AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . '
					AND image_status <> ' . (int) $status . '
					AND ' . $this->db->sql_in_set('image_id', $image_ids) . '
				ORDER BY image_id ASC';
			$result = $this->db->sql_query($sql);
			if (!$result)
			{
				return null;
			}
			$rows = $this->db->sql_fetchrowset($result);
			$this->db->sql_freeresult($result);
			if (!$rows)
			{
				return array();
			}

			if ($status !== $pending)
			{
				$required = 0;
				foreach ($rows as $row)
				{
					if ((int) $row['image_status'] === $pending)
					{
						$required++;
					}
				}
				if ($required > $slots)
				{
					return false;
				}
			}
			foreach ($rows as $row)
			{
				$sql = 'UPDATE ' . $this->table_images . '
					SET image_status = ' . (int) $status . '
					WHERE image_id = ' . (int) $row['image_id'] . '
						AND image_album_id = ' . (int) $album_id . '
						AND image_status = ' . (int) $row['image_status'];
				if (!$this->db->sql_query($sql))
				{
					return null;
				}
				if ($this->db->sql_affectedrows() == 1)
				{
					$changed[] = $row;
					if ($status === $pending || (int) $row['image_status'] === $pending)
					{
						$counted[] = (int) $row['image_id'];
					}
				}
			}

			// Count the new status under the same transaction. Approved and locked
			// photos are both visible, so switching between them costs no credits.
			$this->handle_counter($counted, $status !== $pending, $status === $pending);
			if (!$this->db->get_transaction() || ($own_transaction && !$this->db->sql_transaction('commit')))
			{
				return null;
			}
		}
		finally
		{
			$this->finish_moderation($own_transaction, $changed_error_mode);
		}

		if ($changed)
		{
			$this->contest->resync_albums(array($album_id));
		}
		return $changed;
	}

	public function approve_images($image_id_ary, $album_id)
	{
		$rows = $this->change_status($image_id_ary, $album_id, \phpbbgallery\core\block::STATUS_APPROVED);
		if (!is_array($rows))
		{
			return $rows;
		}
		$targets = array();
		foreach ($rows as $row)
		{
			if ((int) $row['image_status'] === \phpbbgallery\core\block::STATUS_UNAPPROVED)
			{
				$this->gallery_log->add_log('moderator', 'approve', $album_id, $row['image_id'], array('LOG_GALLERY_APPROVED', $row['image_name']));
				$targets[] = (int) $row['image_user_id'];
				$last_img = $row['image_id'];
			}
		}
		if ($targets)
		{
			$data = array(
				'targets'	=> array_values(array_unique($targets)),
				'album_id'	=> $album_id,
				'last_image'	=> $last_img,
			);
			$this->notification_helper->notify('approved', $data);
			$this->notification_helper->new_image($data);
		}
		return count($rows);
	}

	public function unapprove_images($image_id_ary, $album_id)
	{
		$rows = $this->change_status($image_id_ary, $album_id, \phpbbgallery\core\block::STATUS_UNAPPROVED);
		if ($rows === null)
		{
			return null;
		}
		foreach ($rows as $row)
		{
			$this->gallery_log->add_log('moderator', 'unapprove', $album_id, $row['image_id'], array('LOG_GALLERY_UNAPPROVED', $row['image_name']));
		}
		return count($rows);
	}

	/**
	 * Move selected images with any accompanying edit in the same statement.
	 * @return bool False when the selection could not be moved in full.
	 */
	public function move_image($image_id_ary, $album_id, $source_album_id, array $changes = array())
	{
		$names = $this->get_album_image_names($image_id_ary, $source_album_id);
		$image_id_ary = array_keys($names);
		if (empty($image_id_ary) || (int) $album_id === (int) $source_album_id)
		{
			return false;
		}

		$target_data = $this->album->get_info($album_id);
		$changes = array(
			'image_album_id' => (int) $album_id,
			'image_contest' => 0,
			'image_contest_rank' => 0,
			'image_contest_end' => 0,
		) + $changes;

		$sql = 'UPDATE ' . $this->table_images . '
			SET ' . $this->db->sql_build_array('UPDATE', $changes) . '
			WHERE image_album_id = ' . (int) $source_album_id . '
				AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . '
				AND ' . $this->db->sql_in_set('image_id', $image_id_ary);
		$own_transaction = !$this->db->get_transaction();
		$changed_error_mode = $this->enable_error_returns();
		try
		{
			if (($own_transaction && !$this->db->sql_transaction('begin')) ||
				!$this->db->sql_query($sql) || $this->db->sql_affectedrows() != count($image_id_ary) ||
				!$this->gallery_report->move_images($image_id_ary, $album_id) ||
				($own_transaction && !$this->db->sql_transaction('commit')))
			{
				return false;
			}
		}
		finally
		{
			$this->finish_moderation($own_transaction, $changed_error_mode);
		}

		$this->contest->resync_albums(array($source_album_id, $album_id));

		foreach ($image_id_ary as $image)
		{
			$this->gallery_log->add_log('moderator', 'move', 0, $image, array('LOG_GALLERY_MOVED', $names[$image], $target_data['album_name']));
		}
		$this->gallery_cache->destroy_images();
		return true;
	}

	/**
	* Lock images
	* @param (array)	$image_id_ary	Array of images we want to lock
	* @param (int)		$album_id		Album id, so we can log the action
	*/
	public function lock_images($image_id_ary, $album_id)
	{
		$rows = $this->change_status($image_id_ary, $album_id, \phpbbgallery\core\block::STATUS_LOCKED);
		if (!is_array($rows))
		{
			return $rows;
		}
		foreach ($rows as $row)
		{
			$this->gallery_log->add_log('moderator', 'lock', $album_id, $row['image_id'], array('LOG_GALLERY_LOCKED', $row['image_name']));
		}
		return count($rows);
	}

	/**
	* Get last image id
	* Return (int) image_id
	**/
	public function get_last_image()
	{
		$this->gallery_auth->load_user_permissions($this->user->data['user_id']);
		$public = $this->album->get_public_albums();
		$sql_order = 'image_id DESC';
		$sql_limit = 1;
		$sql = 'SELECT * 
			FROM ' . $this->table_images . '
			WHERE image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN . '
				AND (
					(
						' . $this->db->sql_in_set('image_album_id', $this->gallery_auth->acl_album_ids('i_view'), false, true) . '
						AND (
							image_status <> ' . (int) \phpbbgallery\core\block::STATUS_UNAPPROVED . '
							OR image_user_id = ' . (!empty($this->user->data['is_registered']) ? (int) $this->user->data['user_id'] : 0) . '
						)
					)
					OR ' . $this->db->sql_in_set('image_album_id', $this->gallery_auth->acl_album_ids('m_status'), false, true) . '
				)
				AND ' . $this->db->sql_in_set('image_album_id', $public, true, true) . '
				AND ' . $this->db->sql_in_set('image_album_id', $this->gallery_auth->get_exclude_zebra(), true, true) . '
			ORDER BY ' . $sql_order;
		$result = $this->db->sql_query_limit($sql, $sql_limit);

		$row = $this->db->sql_fetchrow($result);

		$this->db->sql_freeresult($result);

		return $row;
	}
	public function assign_block($image_block_name, $image_data, $display_option = 0, $thumbnail_link = 'image_page', $imagename_link = 'image_page')
	{
		// Now let's get display options
		$show_ip         = ($display_option & self::IMAGE_SHOW_IP) !== 0;
		$show_ratings    = ($display_option & self::IMAGE_SHOW_RATINGS) !== 0;
		$show_username   = ($display_option & self::IMAGE_SHOW_USERNAME) !== 0;
		$show_views      = ($display_option & self::IMAGE_SHOW_VIEWS) !== 0;
		$show_time       = ($display_option & self::IMAGE_SHOW_TIME) !== 0;
		$show_imagename  = ($display_option & self::IMAGE_SHOW_IMAGENAME) !== 0;
		$show_comments   = ($display_option & self::IMAGE_SHOW_COMMENTS) !== 0;
		$show_album      = ($display_option & self::IMAGE_SHOW_ALBUM) !== 0;

		// Entries of a running contest stay anonymous and unrated, as on the album page.
		$contest_hidden = !empty($image_data['image_contest']) && !$this->gallery_auth->acl_check('m_status', $image_data['image_album_id'], $image_data['album_user_id'] ?? 0)
			&& ($this->user->data['user_id'] != $image_data['image_user_id'] || $image_data['image_user_id'] == ANONYMOUS);

		switch ($thumbnail_link)
		{
			case 'image_page':
				$action = $this->helper->route('phpbbgallery_core_image', array('image_id' => (int) $image_data['image_id']));
				break;
			case 'image':
				$action = $this->helper->route('phpbbgallery_core_image_file_source', array('image_id' => (int) $image_data['image_id']));
				break;
			default:
				$action = false;
				break;
		}

		switch ($imagename_link)
		{
			case 'image_page':
				$action_image = $this->helper->route('phpbbgallery_core_image', array('image_id' => (int) $image_data['image_id']));
				break;
			case 'image':
				$action_image = $this->helper->route('phpbbgallery_core_image_file_source', array('image_id' => (int) $image_data['image_id']));
				break;
			default:
				$action_image = false;
				break;
		}

		$this->template->assign_block_vars($image_block_name, array(
			'IMAGE_ID'		=> $image_data['image_id'],
			'U_IMAGE'		=> $show_imagename ? $action_image : false,
			'UC_IMAGE_NAME'	=> $show_imagename ? $image_data['image_name'] : false,
			'U_ALBUM'	=> $show_album ? $this->helper->route('phpbbgallery_core_album', array('album_id' => (int) $image_data['album_id'])) : false,
			'ALBUM_NAME'	=> $show_album ? $image_data['album_name'] : false,
			'IMAGE_VIEWS'	=> $show_views ? $image_data['image_view_count'] : -1,
			//'UC_THUMBNAIL'	=> 'self::generate_link('thumbnail', $phpbb_ext_gallery->config->get('link_thumbnail'), $image_data['image_id'], $image_data['image_name'], $image_data['image_album_id']),
			'UC_THUMBNAIL'		=> $this->helper->route('phpbbgallery_core_image_file_mini', array('image_id' => (int) $image_data['image_id'])),
			'UC_THUMBNAIL_ACTION'	=> $action,
			'S_UNAPPROVED'	=> ($this->gallery_auth->acl_check('m_status', $image_data['image_album_id'], $image_data['album_user_id']) && ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_UNAPPROVED)) ? true : false,
			'S_LOCKED'		=> ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_LOCKED) ? true : false,
			'S_REPORTED'	=> ($this->gallery_auth->acl_check('m_report', $image_data['image_album_id'], $image_data['album_user_id']) && $image_data['image_reported']) ? true : false,
			'POSTER'		=> $show_username ? ($contest_hidden ? $this->language->lang('CONTEST_USERNAME') : get_username_string('full', $image_data['image_user_id'], $image_data['image_username'], $image_data['image_user_colour'])) : false,
			'TIME'			=> $show_time ? $this->user->format_date($image_data['image_time']) : false,

			'S_RATINGS'		=> ($this->gallery_config->get('allow_rates') == 1 && $show_ratings && !$contest_hidden) ? ($image_data['image_rates'] > 0 ? $image_data['image_rate_avg'] / 100 : $this->language->lang('NOT_RATED')) : false,
			'U_RATINGS'		=> $this->helper->route('phpbbgallery_core_image', array('image_id' => (int) $image_data['image_id'])) . '#rating',
			'L_COMMENTS'	=> ($image_data['image_comments'] == 1) ? $this->language->lang('COMMENT') : $this->language->lang('COMMENTS'),
			'S_COMMENTS'	=> $show_comments ? (($this->gallery_config->get('allow_comments') && $this->gallery_auth->acl_check('c_read', $image_data['image_album_id'], $image_data['album_user_id'])) ? (($image_data['image_comments']) ? $image_data['image_comments'] : $this->language->lang('NO_COMMENTS')) : '') : false,
			'U_COMMENTS'	=> $this->helper->route('phpbbgallery_core_image', array('image_id' => (int) $image_data['image_id'])) . '#comments',
			'U_USER_IP'		=> $show_ip && $this->gallery_auth->acl_check('m_status', $image_data['image_album_id'], $image_data['album_user_id']) ? $image_data['image_user_ip'] : false,

			'S_IMAGE_REPORTED'		=> $image_data['image_reported'],
			'U_IMAGE_REPORTED'		=> '',//($image_data['image_reported']) ? $phpbb_ext_gallery->url->append_sid('mcp', "mode=report_details&amp;album_id={$image_data['image_album_id']}&amp;option_id=" . $image_data['image_reported']) : '',
			'S_STATUS_APPROVED'		=> ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_APPROVED) ? true : false,
			'S_STATUS_UNAPPROVED'	=> ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_UNAPPROVED) ? true : false,
			'S_STATUS_UNAPPROVED_ACTION'	=> ($this->gallery_auth->acl_check('m_status', $image_data['image_album_id'], $image_data['album_user_id']) && $image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_UNAPPROVED) ? $this->helper->route('phpbbgallery_core_moderate_image_approve', array('image_id' => (int) $image_data['image_id'])) : '',
			'S_STATUS_LOCKED'		=> ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_LOCKED) ? true : false,

			'U_REPORT'	=> ($this->gallery_auth->acl_check('m_report', $image_data['image_album_id'], $image_data['album_user_id']) && $image_data['image_reported']) ? '123'/*$this->url->append_sid('mcp', "mode=report_details&amp;album_id={$image_data['image_album_id']}&amp;option_id=" . $image_data['image_reported'])*/ : '',
			'U_STATUS'	=> '',//($this->auth->acl_check('m_status', $image_data['image_album_id'], $album_user_id)) ? $phpbb_ext_gallery->url->append_sid('mcp', "mode=queue_details&amp;album_id={$image_data['image_album_id']}&amp;option_id=" . $image_data['image_id']) : '',
			'L_STATUS'	=> ($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_UNAPPROVED) ? $this->language->lang('APPROVE_IMAGE') : (($image_data['image_status'] == (int) \phpbbgallery\core\block::STATUS_APPROVED) ? $this->language->lang('CHANGE_IMAGE_STATUS') : $this->language->lang('UNLOCK_IMAGE')),
		));
	}
}
