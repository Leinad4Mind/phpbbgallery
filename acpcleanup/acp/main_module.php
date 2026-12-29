<?php
/**
 * phpBB Gallery - ACP CleanUp Extension
 *
 * @package   phpbbgallery/acpcleanup
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\acpcleanup\acp;

class main_module
{
	public $u_action;
	public $tpl_name;
	public $page_title;

	public function main(string $id, string $mode): void
	{
		global $request, $user;

		$user->add_lang_ext('phpbbgallery/core', array('gallery_acp', 'gallery'));
		$this->tpl_name = 'gallery_cleanup';

		add_form_key('acp_gallery');

		$submit = $request->is_set_post('submit');

		if (($submit || $request->is_set_post('delete') || $request->is_set_post('prune') || $request->is_set_post('check_mode')) && !check_form_key('acp_gallery'))
		{
			trigger_error($user->lang('FORM_INVALID') . adm_back_link($this->u_action), E_USER_WARNING);
		}

		$this->page_title = $user->lang['ACP_GALLERY_CLEANUP'];
		$this->cleanup($submit);
	}

	/**
	 * Cleanup gallery files and database entries
	 *
	 * @param bool $submit Whether to reassign missing authors
	 */
	public function cleanup(bool $submit = false): void
	{
		global $cache, $db, $template, $user, $table_prefix, $phpbb_container, $request;

		$delete = $request->is_set_post('delete');
		$prune = $request->is_set_post('prune');

		$missing_sources = $request->variable('source', array(0));
		$missing_entries = $request->variable('entry', array(''), true);
		$missing_authors = $request->variable('author', array(0), true);
		$missing_comments = $request->variable('comment', array(0), true);
		$missing_personals = $request->variable('personal', array(0), true);
		$personals_bad = $request->variable('personal_bad', array(0), true);
		$prune_pattern = $request->variable('prune_pattern', array('' => ''), true);

		$move_to_import = $request->variable('move_to_import', 0);
		$new_author = $request->variable('new_author', '', true);

		$gallery_album = $phpbb_container->get('phpbbgallery.core.album');
		$core_cleanup = $phpbb_container->get('phpbbgallery.acpcleanup.cleanup');
		$gallery_auth = $phpbb_container->get('phpbbgallery.core.auth');
		$gallery_config = $phpbb_container->get('phpbbgallery.core.config');
		$gallery_url = $phpbb_container->get('phpbbgallery.core.url');

		$acp_import_dir = $gallery_url->path('import');
		$acp_import_installed = is_dir($acp_import_dir) && is_writable($acp_import_dir);
		if ($prune && empty($prune_pattern))
		{
			$album_ids = $request->variable('prune_album_ids', array(0));
			if (!$album_ids)
			{
				trigger_error($user->lang['CLEAN_PRUNE_NO_PATTERN'] . adm_back_link($this->u_action), E_USER_WARNING);
			}
			$prune_pattern['image_album_id'] = implode(',', $album_ids);
			if ($request->is_set_post('prune_username_check'))
			{
				$usernames = $request->variable('prune_usernames', '', true);
				$usernames = explode("\n", $usernames);
				$prune_pattern['image_user_id'] = array();
				if (!empty($usernames))
				{
					if (!function_exists('user_get_id_name'))
					{
						$gallery_url->_include('functions_user', 'phpbb');
					}
					user_get_id_name($user_ids, $usernames);
					$prune_pattern['image_user_id'] = $user_ids;
				}
				if ($request->is_set_post('prune_anonymous'))
				{
					$prune_pattern['image_user_id'][] = ANONYMOUS;
				}
				$prune_pattern['image_user_id'] = implode(',', $prune_pattern['image_user_id']);
			}
			if ($request->is_set_post('prune_time_check'))
			{
				// image_time is unsigned. gmmktime would reinterpret 0030 as 2030.
				$value = $request->variable('prune_time', '');
				$cutoff = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
				if (!$cutoff || $cutoff->format('Y-m-d') !== $value || $cutoff->getTimestamp() < 0)
				{
					trigger_error($user->lang['CLEAN_PRUNE_NO_PATTERN'] . adm_back_link($this->u_action), E_USER_WARNING);
				}
				$prune_pattern['image_time'] = $cutoff->getTimestamp();
			}
			if ($request->is_set_post('prune_comments_check'))
			{
				$prune_pattern['image_comments'] = $request->variable('prune_comments', 0);
			}
			if ($request->is_set_post('prune_ratings_check'))
			{
				$prune_pattern['image_rates'] = $request->variable('prune_ratings', 0);
			}
			if ($request->is_set_post('prune_rating_avg_check'))
			{
				$prune_pattern['image_rate_avg'] = (int) ($request->variable('prune_rating_avg', 0.0) * 100);
			}
		}

		$s_hidden_fields = build_hidden_fields(array(
			'source'		=> $missing_sources,
			'entry'			=> $missing_entries,
			'author'		=> $missing_authors,
			'comment'		=> $missing_comments,
			'personal'		=> $missing_personals,
			'personal_bad'	=> $personals_bad,
			'prune_pattern'	=> $prune_pattern,
			'move_to_import'	=> $move_to_import,
		));

		if ($submit)
		{
			$sql = 'SELECT user_id, username, username_clean, user_colour
				FROM ' . USERS_TABLE . '
				WHERE ' . ($new_author === '' ? 'user_id = ' . (int) ANONYMOUS : "username_clean = '" . $db->sql_escape(utf8_clean_string($new_author)) . "'");
			$result = $db->sql_query($sql);
			$author = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			if (!$author)
			{
				trigger_error($user->lang['CLEAN_USER_NOT_FOUND'] . adm_back_link($this->u_action), E_USER_WARNING);
			}

			if ($author['user_id'] == ANONYMOUS)
			{
				$author['username'] = $user->lang['GUEST'];
				$author['username_clean'] = utf8_clean_string($author['username']);
			}
			if (!$core_cleanup->change_author($author, $missing_authors, $missing_comments))
			{
				trigger_error($user->lang['CLEAN_NO_ACTION'] . adm_back_link($this->u_action), E_USER_WARNING);
			}
			$cache->destroy('sql', $table_prefix . 'gallery_albums');
			$cache->destroy('sql', $table_prefix . 'gallery_comments');
			$cache->destroy('sql', $table_prefix . 'gallery_images');
			trigger_error($user->lang('CLEAN_CHANGED', $author['username']) . adm_back_link($this->u_action));
		}

		if (confirm_box(true))
		{
			$message = array();
			$recovery_warnings = array();
			if ($missing_entries)
			{
				$message[] = $core_cleanup->delete_files($missing_entries, $move_to_import, $recovery_warnings);
			}
			if ($missing_sources)
			{
				$message[] = $core_cleanup->delete_images($missing_sources, $removed);
				// The same photo can appear in both lists. A restored file may
				// still have a missing author, so exclude only actual deletions.
				$missing_authors = array_diff($missing_authors, array_keys($removed));
			}
			if ($missing_authors)
			{
				$message[] = $core_cleanup->delete_author_images($missing_authors);
			}
			if ($missing_comments)
			{
				$message[] = $core_cleanup->delete_author_comments($missing_comments);
			}
			if ($missing_personals || $personals_bad)
			{
				$deleted = $core_cleanup->delete_pegas($personals_bad, $missing_personals);
				if ($deleted)
				{
					$message = array_merge($message, $deleted);
					$phpbb_container->get('phpbbgallery.core.cache')->destroy_albums();
					$gallery_auth->set_user_permissions('all', '');
				}
			}
			if ($prune_pattern)
			{
				$message[] = $core_cleanup->prune($prune_pattern);
			}

			if (empty($message))
			{
				trigger_error($user->lang['CLEAN_NO_ACTION'] . adm_back_link($this->u_action), E_USER_WARNING);
			}

			// Make sure the overall image & comment count is correct...
			$sql = 'SELECT COUNT(image_id) AS num_images, SUM(image_comments) AS num_comments
				FROM ' . $table_prefix . 'gallery_images
				WHERE image_status <> ' . (int) \phpbbgallery\core\block::STATUS_UNAPPROVED . '
					AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN;
			$result = $db->sql_query($sql);
			$row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);

			$gallery_config->set('num_images', $row['num_images']);
			$gallery_config->set('num_comments', (int) $row['num_comments']);

			$cache->destroy('sql', $table_prefix . 'gallery_albums');
			$cache->destroy('sql', $table_prefix . 'gallery_comments');
			$cache->destroy('sql', $table_prefix . 'gallery_images');
			$cache->destroy('sql', $table_prefix . 'gallery_rates');
			$cache->destroy('sql', $table_prefix . 'gallery_reports');
			$cache->destroy('sql', $table_prefix . 'gallery_watch');

			$message_string = '';
			foreach ($message as $lang_key)
			{
				$text = $lang_key === 'SQL_ERROR_OCCURRED' ? $user->lang($lang_key, '', '') : $user->lang[$lang_key];
				$message_string .= (($message_string) ? '<br />' : '') . $text;
			}
			foreach ($recovery_warnings as $warning)
			{
				$message_string .= '<br />' . $warning;
			}

			$failed = array_intersect($message, array('SQL_ERROR_OCCURRED', 'CLEAN_ENTRIES_FAILED', 'CLEAN_SOURCE_UNAVAILABLE', 'CLEAN_SOURCE_CHANGED', 'CLEAN_NO_ACTION', 'CLEAN_PRUNE_NO_PATTERN'));
			trigger_error($message_string . adm_back_link($this->u_action), $failed ? E_USER_WARNING : E_USER_NOTICE);
		}
		else if ($delete || $prune || ($request->is_set_post('cancel')))
		{
			if ($request->is_set_post('cancel'))
			{
				trigger_error($user->lang['CLEAN_GALLERY_ABORT'] . adm_back_link($this->u_action), E_USER_WARNING);
			}
			else
			{
				$clean_gallery_confirm = $user->lang['CONFIRM_CLEAN'];
				if ($missing_sources)
				{
					$clean_gallery_confirm = $user->lang['CONFIRM_CLEAN_SOURCES'] . '<br />' . $clean_gallery_confirm;
				}
				if ($missing_entries)
				{
					$clean_gallery_confirm = $user->lang[$move_to_import ? 'CONFIRM_MOVE_ENTRIES' : 'CONFIRM_CLEAN_ENTRIES'] . '<br />' . $clean_gallery_confirm;
				}
				if ($missing_authors)
				{
					$clean_gallery_confirm = $user->lang['CONFIRM_CLEAN_AUTHORS'] . '<br />' . $clean_gallery_confirm;
				}
				if ($missing_comments)
				{
					$clean_gallery_confirm = $user->lang['CONFIRM_CLEAN_COMMENTS'] . '<br />' . $clean_gallery_confirm;
				}
				if ($personals_bad || $missing_personals)
				{
					$personals_bad_names = $missing_personals_names = array();
					$sql = 'SELECT album_name, album_user_id
						FROM ' . $table_prefix . 'gallery_albums
						WHERE ' . $db->sql_in_set('album_user_id', array_merge($missing_personals, $personals_bad));
					$result = $db->sql_query($sql);
					while ($row = $db->sql_fetchrow($result))
					{
						if (in_array($row['album_user_id'], $personals_bad))
						{
							$personals_bad_names[] = $row['album_name'];
						}
						else
						{
							$missing_personals_names[] = $row['album_name'];
						}
					}
					$db->sql_freeresult($result);
				}
				if ($missing_personals)
				{
					$clean_gallery_confirm = $user->lang('CONFIRM_CLEAN_PERSONALS', implode(', ', $missing_personals_names)) . '<br />' . $clean_gallery_confirm;
				}
				if ($personals_bad)
				{
					$clean_gallery_confirm = $user->lang('CONFIRM_CLEAN_PERSONALS_BAD', implode(', ', $personals_bad_names)) . '<br />' . $clean_gallery_confirm;
				}
				if ($prune && empty($prune_pattern))
				{
					trigger_error($user->lang['CLEAN_PRUNE_NO_PATTERN'] . adm_back_link($this->u_action), E_USER_WARNING);
				}
				else if ($prune && $prune_pattern)
				{
					$clean_gallery_confirm = $user->lang('CONFIRM_PRUNE', $core_cleanup->lang_prune_pattern($prune_pattern)) . '<br />' . $clean_gallery_confirm;
				}
				confirm_box(false, $clean_gallery_confirm, $s_hidden_fields);
			}
		}

		$check_mode = $request->variable('check_mode', '');
		if (in_array($check_mode, array('source', 'entry'), true) && !$core_cleanup->source_available())
		{
			trigger_error($user->lang['CLEAN_SOURCE_UNAVAILABLE'] . adm_back_link($this->u_action), E_USER_WARNING);
		}
		// Old GET links can still preview the scan. Only a form submission
		// with a valid token may persist changes to the missing-file flag.
		$save_scan = $request->is_set_post('check_mode');
		$changed_sources = array();
		// Incomplete uploads are still being edited and cannot be cleaned here.
		$sql_array = array(
			'SELECT'		=> 'i.image_id, i.image_name, i.image_filemissing, i.image_filename, i.image_username, u.user_id',
			'FROM'			=> array($table_prefix . 'gallery_images' => 'i'),
			'WHERE'			=> 'i.image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN,

			'LEFT_JOIN'		=> array(
				array(
					'FROM'		=> array(USERS_TABLE => 'u'),
					'ON'		=> 'u.user_id = i.image_user_id',
				),
			),
		);
		$sql = $db->sql_build_query('SELECT', $sql_array);
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			if ($check_mode === 'source')
			{
				$missing = (int) !file_exists($gallery_url->path('upload') . $row['image_filename']);
				if ($save_scan && $missing != $row['image_filemissing'])
				{
					$changed_sources[$missing][] = (int) $row['image_id'];
				}
				$row['image_filemissing'] = $missing;
			}
			if ($row['image_filemissing'])
			{
				$template->assign_block_vars('sourcerow', array(
					'IMAGE_ID'		=> $row['image_id'],
					'IMAGE_NAME'	=> $row['image_name'],
				));
			}
			if (!$row['user_id'])
			{
				$template->assign_block_vars('authorrow', array(
					'IMAGE_ID'		=> $row['image_id'],
					'AUTHOR_NAME'	=> $row['image_username'],
				));
			}
		}
		$db->sql_freeresult($result);

		foreach ($changed_sources as $missing => $image_ids)
		{
			$sql = 'UPDATE ' . $table_prefix . 'gallery_images
				SET image_filemissing = ' . (int) $missing . '
				WHERE ' . $db->sql_in_set('image_id', $image_ids) . '
					AND image_status <> ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN;
			$db->sql_query($sql);
		}

		if ($check_mode === 'entry')
		{
			foreach ($core_cleanup->unregistered_files() as $key => $file)
			{
				$template->assign_block_vars('entryrow', array(
					'FILE_KEY'	=> $key,
					'FILE_NAME'	=> $file['label'],
				));
			}
		}

		$sql_array = array(
			'SELECT'		=> 'c.comment_id, c.comment_image_id, c.comment_username, u.user_id',
			'FROM'			=> array($table_prefix . 'gallery_comments' => 'c'),

			'LEFT_JOIN'		=> array(
				array(
					'FROM'		=> array(USERS_TABLE => 'u'),
					'ON'		=> 'u.user_id = c.comment_user_id',
				),
			),
		);
		$sql = $db->sql_build_query('SELECT', $sql_array);
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			if (!$row['user_id'])
			{
				$template->assign_block_vars('commentrow', array(
					'COMMENT_ID'	=> $row['comment_id'],
					'IMAGE_ID'		=> $row['comment_image_id'],
					'AUTHOR_NAME'	=> $row['comment_username'],
				));
			}
		}
		$db->sql_freeresult($result);

		$sql_array = array(
			'SELECT'		=> 'a.album_id, a.album_user_id, a.album_name, u.user_id, a.album_images_real',
			'FROM'			=> array($table_prefix . 'gallery_albums' => 'a'),

			'LEFT_JOIN'		=> array(
				array(
					'FROM'		=> array(USERS_TABLE => 'u'),
					'ON'		=> 'u.user_id = a.album_user_id',
				),
			),

			'WHERE'			=> 'a.album_user_id <> ' . (int) \phpbbgallery\core\block::PUBLIC_ALBUM . ' AND a.parent_id = 0',
		);
		$sql = $db->sql_build_query('SELECT', $sql_array);
		$result = $db->sql_query($sql);
		$personalrow = $personal_bad_row = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$album = array(
				'user_id'		=> $row['album_user_id'],
				'album_id'		=> $row['album_id'],
				'album_name'	=> $row['album_name'],
				'images'		=> $row['album_images_real'],
			);
			if (!$row['user_id'])
			{
				$personalrow[$row['album_user_id']] = $album;
			}
			$personal_bad_row[$row['album_user_id']] = $album;
		}
		$db->sql_freeresult($result);

		$sql = 'SELECT ga.album_user_id, ga.album_images_real
			FROM ' . $table_prefix . 'gallery_albums ga
			WHERE ga.album_user_id <> ' . (int) \phpbbgallery\core\block::PUBLIC_ALBUM . '
				AND ga.parent_id <> 0';
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			if (isset($personalrow[$row['album_user_id']]))
			{
				$personalrow[$row['album_user_id']]['images'] = $personalrow[$row['album_user_id']]['images'] + $row['album_images_real'];
			}
			$personal_bad_row[$row['album_user_id']]['images'] = $personal_bad_row[$row['album_user_id']]['images'] + $row['album_images_real'];
		}
		$db->sql_freeresult($result);

		foreach ($personalrow as $key => $row)
		{
			$template->assign_block_vars('personalrow', array(
				'USER_ID'		=> $row['user_id'],
				'ALBUM_ID'		=> $row['album_id'],
				'AUTHOR_NAME'	=> $row['album_name'],
			));
		}
		foreach ($personal_bad_row as $key => $row)
		{
			$template->assign_block_vars('personal_bad_row', array(
				'USER_ID'		=> $row['user_id'],
				'ALBUM_ID'		=> $row['album_id'],
				'AUTHOR_NAME'	=> $row['album_name'],
				'IMAGES'		=> $row['images'],
			));
		}

		$template->assign_vars(array(
			'S_GALLERY_MANAGE_RESTS'		=> true,
			'ACP_GALLERY_TITLE'				=> $user->lang['ACP_GALLERY_CLEANUP'],
			'ACP_GALLERY_TITLE_EXPLAIN'		=> $user->lang['ACP_GALLERY_CLEANUP_EXPLAIN'],
			'ACP_IMPORT_INSTALLED'	=> $acp_import_installed,
			'CHECK_ENTRY'			=> $this->u_action . '&amp;check_mode=entry',

			'U_FIND_USERNAME'		=> $gallery_url->append_sid('phpbb', 'memberlist', 'mode=searchuser&amp;form=acp_gallery&amp;field=prune_usernames'),
			'S_SELECT_ALBUM'		=> $gallery_album->get_albumbox(false, '', false, false, false, (int) \phpbbgallery\core\block::PUBLIC_ALBUM, (int) \phpbbgallery\core\block::TYPE_UPLOAD),

			'S_FOUNDER'				=> ($user->data['user_type'] == USER_FOUNDER) ? true : false,
		));
	}
}
