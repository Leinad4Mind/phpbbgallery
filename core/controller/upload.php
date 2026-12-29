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

namespace phpbbgallery\core\controller;

use Symfony\Component\DependencyInjection\ContainerInterface;

class upload
{
	/** @var \phpbb\request\request  */
	protected $request;

	/** @var \phpbb\db\driver\driver_interface  */
	protected $db;

	/* @var \phpbb\user */
	protected $user;

	/** @var \phpbb\language\language  */
	protected $language;

	/** @var \phpbb\template\template  */
	protected $template;

	/** @var \phpbb\config\config  */
	protected $config;

	/** @var ContainerInterface  */
	protected $phpbb_container;

	/* @var \phpbbgallery\core\misc */
	protected $misc;

	/** @var \phpbbgallery\core\auth\auth  */
	protected $auth;

	/* @var \phpbbgallery\core\album\album */
	protected $album;

	/* @var \phpbbgallery\core\album\album */
	protected $display;

	/** @var \phpbb\controller\helper  */
	protected $helper;

	/** @var \phpbbgallery\core\config  */
	protected $gallery_config;

	/** @var \phpbbgallery\core\user  */
	protected $gallery_user;

	/** @var \phpbbgallery\core\image\image  */
	protected $image;

	/** @var \phpbbgallery\core\url  */
	protected $url;

	/** @var \phpbbgallery\core\upload  */
	protected $gallery_upload;

	/** @var \phpbbgallery\core\notification  */
	protected $gallery_notification;

	/** @var \phpbbgallery\core\notification\helper  */
	protected $notification_helper;

	/** @var \phpbbgallery\core\block  */
	protected $block;

	/** @var \phpbbgallery\core\contest */
	protected $contest;

	/** @var   */
	protected $images_table;

	/** @var   */
	protected $phpbb_root_path;

	/**
	 * Constructor
	 *
	 * @param \phpbb\request\request                 $request
	 * @param \phpbb\db\driver\driver_interface      $db
	 * @param \phpbb\user                            $user    User object
	 * @param \phpbb\language\language               $language
	 * @param \phpbb\template\template               $template
	 * @param \phpbb\config\config                   $config
	 * @param Container|ContainerInterface           $phpbb_container
	 * @param \phpbbgallery\core\album\album         $album   Album class
	 * @param \phpbbgallery\core\misc                $misc    Misc class
	 * @param \phpbbgallery\core\auth\auth           $auth
	 * @param \phpbbgallery\core\album\display       $display Display class
	 * @param \phpbb\controller\helper               $helper
	 * @param \phpbbgallery\core\config              $gallery_config
	 * @param \phpbbgallery\core\user                $gallery_user
	 * @param \phpbbgallery\core\image\image         $image
	 * @param \phpbbgallery\core\notification        $gallery_notification
	 * @param \phpbbgallery\core\notification\helper $notification_helper
	 * @param \phpbbgallery\core\url                 $url
	 * @param \phpbbgallery\core\upload              $gallery_upload
	 * @param \phpbbgallery\core\block               $block
	 * @param                                        $images_table
	 * @param                                        $phpbb_root_path
	 */

	public function __construct(\phpbb\request\request $request, \phpbb\db\driver\driver_interface $db, \phpbb\user $user,
		\phpbb\language\language $language, \phpbb\template\template $template, \phpbb\config\config $config, ContainerInterface $phpbb_container,
		\phpbbgallery\core\album\album $album, \phpbbgallery\core\misc $misc, \phpbbgallery\core\auth\auth $auth, \phpbbgallery\core\album\display $display,
		\phpbb\controller\helper $helper, \phpbbgallery\core\config $gallery_config, \phpbbgallery\core\user $gallery_user,
		\phpbbgallery\core\image\image $image, \phpbbgallery\core\notification $gallery_notification,
		\phpbbgallery\core\notification\helper $notification_helper, \phpbbgallery\core\url $url,
		\phpbbgallery\core\upload $gallery_upload, \phpbbgallery\core\block $block, \phpbbgallery\core\contest $contest,
		$images_table, $phpbb_root_path)
	{
		$this->request = $request;
		$this->db = $db;
		$this->user = $user;
		$this->language = $language;
		$this->template = $template;
		$this->config = $config;
		$this->phpbb_container = $phpbb_container;
		$this->album = $album;
		$this->misc = $misc;
		$this->auth = $auth;
		$this->display = $display;
		$this->helper = $helper;
		$this->gallery_config = $gallery_config;
		$this->gallery_user = $gallery_user;
		$this->image = $image;
		$this->url = $url;
		$this->gallery_upload = $gallery_upload;
		$this->gallery_notification = $gallery_notification;
		$this->notification_helper = $notification_helper;
		$this->block = $block;
		$this->contest = $contest;
		$this->images_table = $images_table;
		$this->phpbb_root_path = $phpbb_root_path;
	}

	public function main($album_id)
	{
		$this->language->add_lang(array('gallery'), 'phpbbgallery/core');
		$album_data = $this->album->get_info($album_id);
		$this->display->generate_navigation($album_data);
		add_form_key('gallery');
		$album_backlink = $this->helper->route('phpbbgallery_core_album', array('album_id'	=> $album_id));
		$album_loginlink = 'ucp.php?mode=login';
		$error = '';
		//Let's get authorisation
		$this->auth->load_user_permissions($this->user->data['user_id']);
		if (!$this->auth->acl_check('i_upload', $album_id, $album_data['album_user_id']) || ($album_data['album_status'] == $this->block->get_album_status_locked()))
		{
			$this->misc->not_authorised($album_backlink, $album_loginlink, 'LOGIN_EXPLAIN_UPLOAD');
		}
		if ($album_data['album_type'] == (int) \phpbbgallery\core\block::TYPE_CONTEST)
		{
			$contest = $this->contest->get_contest($album_id, 'album');
			if (!$this->contest->is_step('upload', $contest))
			{
				$this->misc->not_authorised($album_backlink, $album_loginlink, 'LOGIN_EXPLAIN_UPLOAD');
			}
		}
		$page_title = $this->language->lang('UPLOAD_TO_ALBUM', $album_data['album_name']);

		// Before all
		if (!$this->check_fs())
		{
			trigger_error('NO_WRITE_ACCESS');
		}
		$submit = $this->request->variable('submit', false);
		$mode = $this->request->variable('mode', 'upload');
		// The second step is only reached by submitting the first one, or its own form.
		if ($mode !== 'upload_edit' || !$submit)
		{
			$mode = 'upload';
		}

		// The global switch hides comments without changing each photo's preference.
		$member_control = (bool) $this->gallery_config->get('comment_user_control');
		$can_choose_comments = $member_control && $this->gallery_config->get('allow_comments');
		$default_comments = !$member_control || $this->gallery_user->get_data('user_allow_comments');

		// So let's see if we have AJAX and use jQuery shit.
		// We are going to use ajax upload only for registered users.
		// Anons should suffer.
		if ($this->request->is_ajax() && $this->user->data['is_registered'])
		{
			if (!check_form_key('gallery'))
			{
				trigger_error('FORM_INVALID');
			}
			$upload_files_limit = $this->remaining_slots($album_id, $album_data);
			$process = $this->gallery_upload;
			$process->set_up($album_id, $upload_files_limit);
			$process->set_username($this->user->data['username']);
			$process->set_allow_comments($default_comments);
			$process->upload_file(1);
			if (empty($process->images))
			{
				return new \Symfony\Component\HttpFoundation\JsonResponse(array(
					'files'	=> array(
						array(
							'error'	=> $process->errors ? implode(',', $process->errors) : $this->language->lang('UPLOAD_NO_FILE')
						)
					)
				));
			}
			$checks = $process->generate_hidden_fields();
			$process->get_images($checks);
			$image_names = array();
			foreach ($process->images as $ID)
			{
				// SQL may return the drafts in a different order from the upload.
				$image_names[$process->array_id2row[$ID]] = $process->image_data[$ID]['image_name'];
			}
			$process->set_names($image_names);

			$approved = $this->auth->acl_check('i_approve', $album_id, $album_data['album_user_id']);
			$saved = $this->finish_upload($album_id, $approved, $album_data['album_contest']);

			// Quick uploads have no second form. Clean up only unclaimed files from this request.
			$failed = array_diff($process->images, $saved);
			if (!empty($failed) && !$this->image->delete_orphans($failed))
			{
				$process->new_error($this->language->lang('NO_WRITE_ACCESS'));
			}
			$photos = array();
			foreach ($saved as $ID)
			{
				$photos[$ID] = array(
					'url' => $this->helper->route('phpbbgallery_core_image', array('image_id' => $ID)),
					'thumbnail'	=> $this->helper->route('phpbbgallery_core_image_file_mini', array('image_id' => $ID)),
					'name'	=> $process->image_data[$ID]['image_name'],
					//	'type'	=> $process->image_data[$process->images[0]]['image_name'],
					'size'	=> $process->image_data[$ID]['filesize_upload'],
					//	'delete_url'	=> '',
					//	'delete_type'	=> ''
				);
			}
			return new \Symfony\Component\HttpFoundation\JsonResponse(array(
				'files'	=> $process->quick_results($photos)
			));

		}
		if ($mode == 'upload')
		{
			$upload_files_limit = $this->remaining_slots($album_id, $album_data);
			if ($this->misc->display_captcha('upload'))
			{
				$captcha = $this->phpbb_container->get('captcha.factory')->get_instance($this->config['captcha_plugin']);
				$captcha->init(CONFIRM_POST);
				$s_captcha_hidden_fields = '';
				$this->template->assign_vars(array(
					'S_CONFIRM_CODE'		=> true,
					'CAPTCHA_TEMPLATE'		=> $captcha->get_template(),
				));

			}

			$process = $this->gallery_upload;
			$process->set_up($album_id, $upload_files_limit);
			if ($submit)
			{
				if (!check_form_key('gallery'))
				{
					trigger_error('FORM_INVALID');
				}
				//$process->set_rotating($this->request->variable('rotate', array(0)));
				$process->set_allow_comments($can_choose_comments ? $this->request->variable('allow_comments', false) : $default_comments);

				if ($this->misc->display_captcha('upload'))
				{
					$captcha_error = $captcha->validate();
					if ($captcha_error !== false)
					{
						$process->new_error($captcha_error);
					}
				}

				if (!$this->user->data['is_registered'])
				{
					$username = $this->request->variable('username', $this->user->data['username'], true);
					if (!function_exists('validate_username'))
					{
						$this->url->_include(array('functions_user'), 'phpbb');
					}
					if ($result = validate_username($username))
					{
						$this->language->add_lang('ucp');
						$process->new_error($this->language->lang($result . '_USERNAME'));
					}
					else
					{
						$process->set_username($username);
					}
				}

				if (empty($process->errors))
				{
					$files = $this->request->variable('files', array('name'=> array('' => ''), 'type' => array('' => ''), 'tmp_name' => array('' => ''), 'error' =>  array('' => ''), 'size' => array('' => '')), true, \phpbb\request\request_interface::FILES);
					$count = count(array_filter($files['name'], 'strlen'));
					if ($count <= $upload_files_limit)
					{
						$process->upload_file($count);
					}
					else
					{
						$process->quota_error();
					}
				}

				// When every file was refused, stay on the first step so the form keeps its file fields.
				if (!$process->uploaded_files)
				{
					if (empty($process->errors))
					{
						$process->new_error($this->language->lang('UPLOAD_NO_FILE'));
					}
				}
				else
				{
					$mode = 'upload_edit';
					// Remove submit, so we get the first screen of step 2.
					$submit = false;
				}

				$error = implode('<br />', $process->errors);

				/*if (phpbb_gallery_misc::display_captcha('upload'))
				{
					$captcha->reset();
				}*/
			}

			if ($mode == 'upload')
			{
				// The browser can submit only as many file inputs as PHP accepts.
				// Keep the full allowance for images inside a single ZIP.
				$input_limit = min($upload_files_limit, (int) $this->phpbb_container->get('php_ini')->getNumeric('max_file_uploads'));
				$this->template->assign_vars(array(
					'ERROR'					=> $error,
					'S_MAX_FILESIZE'		=> get_formatted_filesize($this->gallery_config->get('max_filesize')),
					'S_MAX_WIDTH'			=> $this->gallery_config->get('max_width'),
					'S_MAX_HEIGHT'			=> $this->gallery_config->get('max_height'),
					'S_ALLOWED_FILETYPES'	=> implode(', ', $process->get_allowed_types(true)),
					'S_ALBUM_ACTION'		=>  $this->helper->route('phpbbgallery_core_album_upload', array('album_id' => $album_id)),
					'S_UPLOAD'				=> true,
					'GALLERY_UPLOAD_USERNAME' => $username ?? '',
					'S_ALLOW_ROTATE'		=> ($this->gallery_config->get('allow_rotate') && function_exists('imagerotate')),
					'S_UPLOAD_LIMIT'		=> $input_limit,
					'S_COMMENTS_ENABLED'	=> $can_choose_comments,
					'S_ALLOW_COMMENTS'		=> $default_comments,
					'L_ALLOW_COMMENTS'		=> $this->language->lang('ALLOW_COMMENTS_ARY', $input_limit),
				));

				// The quick upload will work only for registered users!
				// So fuck you bots and anons
				if ($this->user->data['is_registered'])
				{
					$filetypes = array();
					foreach ($process->get_allowed_types(true) as $VAR)
					{
						if ($VAR == 'jpg')
						{
							$filetypes[] = 'jpe?g';
						}
						if ($VAR == 'zip')
						{
							continue;
						}
						else
						{
							$filetypes[] = $VAR;
						}
					}
					$this->template->assign_vars(array(
						'S_GALLERY_QUICK_UPLOAD'	=> true,
						'S_QUICK_MAX_FILESIZE'	=> $this->gallery_config->get('max_filesize'),
						'S_QUICK_FILE_TYPES' => '/(\.|\/)(' . implode('|', $filetypes) . ')$/i',
					));
				}
				/*if (phpbb_gallery_misc::display_captcha('upload'))
				{
					if (!$submit || !$captcha->is_solved())
					{
						$template->assign_vars(array(
							'S_CONFIRM_CODE'			=> true,
							'CAPTCHA_TEMPLATE'			=> $captcha->get_template(),
						));
					}
					$template->assign_vars(array(
						'S_CAPTCHA_HIDDEN_FIELDS'	=> $s_captcha_hidden_fields,
					));
				}*/
			}
		}
		if ($mode == 'upload_edit')
		{
			if ($submit)
			{
				$upload_files_limit = $this->remaining_slots($album_id, $album_data, true);
				$description_array = $this->request->variable('message', array(''), true);
				foreach ($description_array as $var)
				{
					if (utf8_strlen($var) > $this->gallery_config->get('description_length'))
					{
						trigger_error($this->language->lang('DESC_TOO_LONG'));
					}
				}

				$upload_ids = $this->request->variable('upload_ids', array(''));

				$process = $this->gallery_upload;
				$process->set_up($album_id, $upload_files_limit);
				$process->set_rotating($this->request->variable('rotate', array(0)));
				$process->get_images($upload_ids);
				if (empty($process->images))
				{
					// Nothing to finish: no message and no notification about an upload that did not happen.
					trigger_error($this->language->lang('UPLOAD_NO_FILE') . '<br /><br />' . sprintf($this->language->lang('CLICK_RETURN_ALBUM'), '<a href="' . $album_backlink . '">', '</a>'));
				}
				$image_names = $this->request->variable('image_name', array(''), true);
				$process->set_names($image_names);
				$process->set_descriptions($description_array);
				$process->set_image_num($this->request->variable('image_num', 0));
				$process->use_same_name($this->request->variable('same_name', false));

				$approved = $this->auth->acl_check('i_approve', $album_id, $album_data['album_user_id']);
				$saved = $this->finish_upload($album_id, $approved, $album_data['album_contest']);
				$error = implode('<br />', $process->errors);
				$process->images = array_diff($process->images, $saved);
				if (!empty($process->images))
				{
					// A second request may already have published a failed claim.
					// Only offer genuine pending rows, with the submitted form values.
					$submitted = $process->image_data;
					$process->get_images($process->generate_hidden_fields());
					$process->image_data = array_intersect_key($submitted, $process->image_data);
					if (empty($saved) && empty($process->images))
					{
						trigger_error('UPLOAD_NO_FILE');
					}
				}
				if (!empty($saved))
				{
					$key = $approved ? 'ALBUM_UPLOAD_SUCCESSFUL' : 'ALBUM_UPLOAD_NEED_APPROVAL';
					$message = $error ? $this->language->lang($key . '_ERROR', $error) : $this->language->lang($key);
					if (empty($process->images))
					{
						$message .= '<br /><br />' . sprintf($this->language->lang('CLICK_RETURN_ALBUM'), '<a href="' . $album_backlink . '">', '</a>');
						$this->url->meta_refresh($approved ? 3 : 20, $album_backlink);
						trigger_error($message);
					}
					$error = $message;
				}
			}

			$num_images = 0;
			foreach ($process->images as $image_id)
			{
				$data = $process->image_data[$image_id];
				$this->template->assign_block_vars('image', array(
					'U_IMAGE'		=> $this->image->generate_link('thumbnail', 'plugin', $image_id, $data['image_name'], $album_id),
					'IMAGE_NAME'	=> $data['image_name'],
					'IMAGE_DESC'	=> $data['image_desc'],
					'ROTATION'		=> $data['rotation'] ?? 0,
				));
				$num_images++;
			}

			$s_hidden_fields = build_hidden_fields(array(
				'upload_ids'	=> $process->generate_hidden_fields(),
			));

			$s_can_rotate = ($this->gallery_config->get('allow_rotate') && function_exists('imagerotate'));
			$this->template->assign_vars(array(
				'ERROR'				=> $error,
				'S_UPLOAD_EDIT'		=> true,
				'S_ALLOW_ROTATE'	=> $s_can_rotate,
				'S_ALBUM_ACTION'		=>  $this->helper->route('phpbbgallery_core_album_upload', array('album_id' => $album_id)),
				// The first step already validated and stored the guest name. phpBB sets S_USERNAME itself.
				'GALLERY_UPLOAD_USERNAME' => reset($process->image_data)['image_username'] ?? '',
				'NUM_IMAGES'		=> $num_images,
				'COLOUR_ROWSPAN'	=> ($s_can_rotate) ? $num_images * 3 : $num_images * 2,

				'L_DESCRIPTION_LENGTH'	=> $this->language->lang('DESCRIPTION_LENGTH', $this->gallery_config->get('description_length')),
				'S_HIDDEN_FIELDS'	=> $s_hidden_fields,
			));
		}
		return $this->helper->render('gallery/posting_body.html', $page_title);
	}

	/** Recheck the remaining album and member allowances on both upload steps. */
	private function remaining_slots($album_id, $album_data, $retry = false)
	{
		$limit = (int) $this->gallery_config->get('num_uploads');
		// Zero disables only the per-upload limit. Album and member quotas still apply.
		if ($limit === 0)
		{
			$limit = PHP_INT_MAX;
		}
		$album_limit = (int) $this->gallery_config->get('album_images');
		if ($album_limit >= 0)
		{
			if (!$retry && $album_data['album_images_real'] >= $album_limit)
			{
				trigger_error('ALBUM_REACHED_QUOTA');
			}
			$limit = min($limit, $album_limit - $album_data['album_images_real']);
		}
		if (!$this->auth->acl_check('i_unlimited', $album_id, $album_data['album_user_id']))
		{
			$sql = 'SELECT COUNT(image_id) count
				FROM ' . $this->images_table . '
				WHERE image_user_id = ' . (int) $this->user->data['user_id'] . '
					AND image_status <> ' . (int) $this->block->get_image_status_orphan() . '
					AND image_album_id = ' . (int) $album_id;
			$result = $this->db->sql_query($sql);
			$own_images = (int) $this->db->sql_fetchfield('count');
			$this->db->sql_freeresult($result);
			$member_limit = (int) $this->auth->acl_check('i_count', $album_id, $album_data['album_user_id']);
			if (!$retry && $own_images >= $member_limit)
			{
				trigger_error($this->language->lang('USER_REACHED_QUOTA', $member_limit));
			}
			$limit = min($limit, $member_limit - $own_images);
		}
		if (!$retry && $limit <= 0)
		{
			trigger_error('QUOTA_REACHED');
		}
		return max(0, $limit);
	}

	/**
	 * Finish each image independently. Only completed uploads count or trigger notifications.
	 */
	private function finish_upload($album_id, $approved, $contest)
	{
		$process = $this->gallery_upload;
		$saved = array();
		foreach ($process->images as $image_id)
		{
			if ($process->update_image($image_id, !$approved, $contest))
			{
				$saved[] = $image_id;
			}
			else
			{
				// Preserve the submitted values on the retry form without writing them to the database.
				$process->image_data[$image_id]['image_name'] = $process->get_name();
				$process->image_data[$image_id]['image_desc'] = $process->get_description();
				$angle = $process->get_rotating();
				$process->image_data[$image_id]['rotation'] = in_array($angle, array(90, 180, 270), true) ? $angle : 0;
			}
		}

		if (!$saved)
		{
			return $saved;
		}
		if ($this->gallery_user->get_data('watch_own'))
		{
			$this->gallery_notification->add($saved);
		}

		$data = array(
			'album_id'	=> (int) $album_id,
			'last_image'	=> end($saved),
		);
		if ($approved)
		{
			$data['targets'] = array($this->user->data['user_id']);
			$this->notification_helper->new_image($data);
		}
		else
		{
			$data['uploader'] = $this->user->data['user_id'];
			$this->notification_helper->notify('approval', $data);
		}

		return $saved;
	}

	private function check_fs()
	{

		$phpbbgallery_core_file = $this->phpbb_root_path . 'files/phpbbgallery/core';
		$phpbbgallery_core_file_medium = $this->phpbb_root_path . 'files/phpbbgallery/core/medium';
		$phpbbgallery_core_file_mini = $this->phpbb_root_path . 'files/phpbbgallery/core/mini';
		$phpbbgallery_core_file_source = $this->phpbb_root_path . 'files/phpbbgallery/core/source';

		if (file_exists($phpbbgallery_core_file) && is_writable($phpbbgallery_core_file) && file_exists($phpbbgallery_core_file_source) && is_writable($phpbbgallery_core_file_source) && file_exists($phpbbgallery_core_file_medium) && is_writable($phpbbgallery_core_file_medium) && file_exists($phpbbgallery_core_file_mini) && is_writable($phpbbgallery_core_file_mini))
		{
			return true;
		}
		else
		{
			return false;
		}
	}
}
