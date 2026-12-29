<?php

/**
*
* PhpBB Gallery extension for the phpBB Forum Software package.
*
* @copyright (c) 2015 Lucifer <https://www.anavaro.com>
* @license GNU General Public License, version 2 (GPL-2.0)
*
*/

namespace phpbbgallery\tests\core;
/**
* @group core
*/
require_once dirname(__FILE__) . '/../../../../includes/functions.php';

class core_image_test extends core_base
{
	protected $gallery_cache;
	protected $gallery_user;
	protected $gallery_auth;
	protected $block;
	protected $album;
	protected $url;
	protected $log;
	protected $notification_helper;
	protected $report;
	protected $file;
	protected $contest;
	protected $image;

	public function setUp() : void
	{
		parent::setUp();

		$this->gallery_cache = new \phpbbgallery\core\cache(
			$this->cache,
			$this->db,
			'phpbb_gallery_albums',
			'phpbb_gallery_images'
		);

		$this->gallery_user = new \phpbbgallery\core\user(
			$this->db,
			$this->dispatcher,
			$this->user,
			$this->user_cpf,
			$this->config,
			$this->auth,
			'phpbb_gallery_users',
			'/',
			'php'
		);

		// Let's build auth class
		$this->gallery_auth = new \phpbbgallery\core\auth\auth(
			$this->gallery_cache,
			$this->db,
			$this->gallery_user,
			$this->user,
			$this->auth,
			'phpbb_gallery_permissions',
			'phpbb_gallery_roles',
			'phpbb_gallery_users',
			'phpbb_gallery_albums'
		);

		$this->gallery_config = new \phpbbgallery\core\config(
			$this->config
		);

		$this->block = new \phpbbgallery\core\block();

		$this->album = new \phpbbgallery\core\album\album(
			$this->db,
			$this->user,
			$this->language,
			$this->user_cpf,
			$this->gallery_auth,
			$this->gallery_cache,
			$this->block,
			$this->gallery_config,
			'phpbb_gallery_albums',
			'phpbb_gallery_images',
			'phpbb_gallery_watch',
			'phpbb_gallery_contests'
		);

		$this->url = new \phpbbgallery\core\url(
			$this->template,
			$this->request,
			$this->config,
			'phpBB/',
			'php'
		);

		$this->log = new \phpbbgallery\core\log(
			$this->db,
			$this->user,
			$this->language,
			$this->user_loader,
			$this->template,
			$this->controller_helper,
			$this->pagination,
			$this->gallery_auth,
			$this->gallery_config,
			'phpbb_gallery_log',
			'phpbb_gallery_images'
		);
		$this->notification_helper = $this->getMockBuilder('\phpbbgallery\core\notification\helper')
			->disableOriginalConstructor()
			->getMock();

		$this->report = new \phpbbgallery\core\report(
			$this->log,
			$this->gallery_auth,
			$this->user,
			$this->language,
			$this->db,
			$this->user_loader,
			$this->album,
			$this->template,
			$this->controller_helper,
			$this->gallery_config,
			$this->pagination,
			$this->notification_helper,
			'phpbb_gallery_images',
			'phpbb_gallery_reports'
		);
		$this->file = new \phpbbgallery\core\file\file(
			$this->request,
			$this->url,
			$this->gallery_config,
			2
		);
		$this->contest = new \phpbbgallery\core\contest(
			$this->db,
			$this->gallery_config,
			'phpbb_gallery_images',
			'phpbb_gallery_contests'
		);
		$this->image = new \phpbbgallery\core\image\image(
			$this->db,
			$this->user,
			$this->language,
			$this->template,
			$this->dispatcher,
			$this->gallery_auth,
			$this->album,
			$this->gallery_config,
			$this->controller_helper,
			$this->url,
			$this->log,
			$this->notification_helper,
			$this->report,
			$this->gallery_cache,
			$this->gallery_user,
			$this->contest,
			$this->file,
			'phpbb_gallery_images'
		);
	}

	/*
	 * Provide data for get user_info
	 */
	public function data_get_new_author_info()
	{
		return array(
			'admin' => array(
				'admin', //request
				array(
					'username'	=> 'admin',
					'user_colour'	=> '',
					'user_id'		=> 2
				)
			),
			'none' => array(
				'blabla', //request
				false
			),
		);
	}

	/**
	 * Test get_new_author_info
	 * @dataProvider data_get_new_author_info
	 **/
	public function test_get_new_author_info($request, $expected)
	{
		$this->assertEquals($expected, $this->image->get_new_author_info($request));
	}


	public function test_counter_removes_and_restores_both_authors_and_all_comments()
	{
		$this->gallery_config->set('num_images', 2);
		$this->gallery_config->set('num_comments', 8);
		$this->db->sql_query('UPDATE phpbb_gallery_users SET user_images = 1');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 3 WHERE image_id = 1');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 5 WHERE image_id = 3');
		foreach (array(false, true) as $add)
		{
			$this->image->handle_counter(array(1, 3), $add);
			$this->assertEquals($add ? 2 : 0, $this->gallery_config->get('num_images'));
			$this->assertEquals($add ? 8 : 0, $this->gallery_config->get('num_comments'));
			$result = $this->db->sql_query('SELECT user_id, user_images FROM phpbb_gallery_users');
			$rows = $this->db->sql_fetchrowset($result);
			$this->db->sql_freeresult($result);
			$this->assertEquals(array(2 => (int) $add, 52 => (int) $add), array_column($rows, 'user_images', 'user_id'));
		}
	}

	public function test_deletion_counts_visible_photos_and_comments_per_author_once()
	{
		$this->gallery_config->set('num_images', 4);
		$this->gallery_config->set('num_comments', 11);
		$this->db->sql_query('UPDATE phpbb_gallery_users SET user_images = 1');
		$this->db->sql_query('UPDATE phpbb_gallery_users SET user_images = 3 WHERE user_id = 2');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 3 WHERE image_id = 1');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 2 WHERE image_id = 2');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 5, image_status = 2 WHERE image_id = 3');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 3 WHERE image_id = 4');

		$this->image->delete_images(array(1, 1, 2, 3, 4), array(), false, true);
		$this->assertEquals(1, $this->gallery_config->get('num_images'));
		$this->assertEquals(1, $this->gallery_config->get('num_comments'));
		$result = $this->db->sql_query('SELECT user_images FROM phpbb_gallery_users ORDER BY user_id');
		$this->assertEquals(array(1, 0), array_column($this->db->sql_fetchrowset($result), 'user_images'));
		$this->db->sql_freeresult($result);
	}

	public function test_decrement_does_not_create_settings_for_an_unloaded_author()
	{
		$this->gallery_user->set_user_id(53, false);
		$this->assertNull($this->gallery_user->entry_exists);
		$this->gallery_config->set('num_images', 1);
		$this->gallery_config->set('num_comments', 1);
		$this->image->delete_images(array(5), array(), false, true);
		$result = $this->db->sql_query('SELECT user_id FROM phpbb_gallery_users WHERE user_id = 53');
		$this->assertFalse($this->db->sql_fetchrow($result));
		$this->db->sql_freeresult($result);
		$this->assertEquals(0, $this->gallery_config->get('num_images'));
		$this->assertEquals(0, $this->gallery_config->get('num_comments'));
	}

	public function test_upgrade_recounts_comments_only_on_visible_images()
	{
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 0, image_comments = 10');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 1, image_comments = 3 WHERE image_id IN (1, 2)');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 2, image_comments = 2 WHERE image_id = 3');
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 3 WHERE image_id = 4');
		$tools = new \phpbb\db\tools\factory();
		$migration = new \phpbbgallery\core\migrations\recount_visible_images(
			$this->config, $this->db, $tools->get($this->db), './', 'php', 'phpbb_'
		);
		$this->assertSame(array('image_user_id'), $migration->update_schema()['add_index']['phpbb_gallery_images']['uid']);
		// The first author has a stale total, the second has no Gallery settings.
		$this->db->sql_query('UPDATE phpbb_gallery_users SET user_images = 99 WHERE user_id = 2');
		$this->db->sql_query('DELETE FROM phpbb_gallery_users WHERE user_id = 52');
		// A locked photo by a deleted user counts globally without recreating that account.
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 2, image_comments = 4 WHERE image_id = 5');
		for ($run = 0; $run < 2; $run++)
		{
			$migration->recount();
			$this->assertEquals(4, $this->gallery_config->get('num_images'));
			$this->assertEquals(12, $this->gallery_config->get('num_comments'));
			$result = $this->db->sql_query('SELECT user_id, user_images FROM phpbb_gallery_users ORDER BY user_id');
			$rows = $this->db->sql_fetchrowset($result);
			$this->db->sql_freeresult($result);
			$this->assertEquals(array(2 => 2, 52 => 1), array_column($rows, 'user_images', 'user_id'));
		}
	}

	public function test_locking_a_visible_photo_does_not_remove_it_from_public_totals()
	{
		$this->user->data['user_id'] = 2;
		$this->gallery_config->set('num_images', 1);
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_comments = 3 WHERE image_id = 1');
		$this->gallery_config->set('num_comments', 3);
		$this->image->lock_images(array(1), 1);
		$this->image->lock_images(array(1), 1);
		$this->assertEquals(1, $this->gallery_config->get('num_images'));
		$this->assertEquals(3, $this->gallery_config->get('num_comments'));
		$this->image->approve_images(array(1), 1);
		$this->assertEquals(3, $this->gallery_config->get('num_comments'));
		$this->image->unapprove_images(array(1), 1);
		$this->image->unapprove_images(array(1), 1);
		$this->assertEquals(0, $this->gallery_config->get('num_images'));
		$this->assertEquals(0, $this->gallery_config->get('num_comments'));
		$this->image->lock_images(array(1), 1);
		$this->assertEquals(1, $this->gallery_config->get('num_images'));
		$this->assertEquals(3, $this->gallery_config->get('num_comments'));
	}

	public function test_disapproval_notifies_each_distinct_author_in_an_album()
	{
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_status = 0 WHERE image_album_id = 1');
		$this->notification_helper->expects($this->once())->method('notify')
			->with('not_approved', $this->callback(function ($message)
			{
				$users = $message['targets'];
				sort($users);
				return $users === array(2, 52) && (int) $message['album_id'] === 1 &&
					(int) $message['last_image'] === 3 && $message['last_by_author'] === array(2 => 2, 52 => 3);
			}));
		$this->image->delete_images(array(1, 2, 3), array(), false, true);
	}

	public function test_moving_a_contest_photo_clears_its_old_place()
	{
		$this->user->data['user_id'] = 2;
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_contest = 1, image_contest_rank = 3,
			image_contest_end = 42 WHERE image_id = 1');
		$this->image->move_image(array(1), 2, 1);
		$row = $this->image->get_image_data(1);
		$this->assertEquals(2, $row['image_album_id']);
		$this->assertEquals(0, $row['image_contest_rank']);
		$this->assertEquals(0, $row['image_contest']);
		$this->assertEquals(0, $row['image_contest_end']);
	}

	/**
	 * This is data for test_get_filenames
	 */
	public function data_get_filenames()
	{
		return array(
			'all_array' => array(
				array(1, 2, 3, 4, 5, 6), //Request
				array( // Response
					1	=> 'md5hashednamefor1.jpg',
					2	=> 'md5hashednamefor2.jpg',
					3	=> 'md5hashednamefor3.jpg',
					4	=> 'md5hashednamefor4.jpg',
					5	=> 'md5hashednamefor5.jpg',
					6	=> 'md5hashednamefor6.jpg'
				)
			),
			'single_array'	=> array(
				array(1), //Request
				array( // Response
					1	=> 'md5hashednamefor1.jpg'
				)
			),
			'single_int'	=> array(
				1, //Request
				array( // Response
					1	=> 'md5hashednamefor1.jpg'
				)
			),
			'invalid'	=> array(
				array(11), //Request
				array() // Respons
			)
		);
	}

	/**
	 * This tests the get_filenames
	 * @dataProvider data_get_filenames
	 */
	public function test_get_filenames($request, $expected)
	{
		$this->assertEquals($expected, $this->image->get_filenames($request));
	}

	public function test_get_image_ids_by_album_rejects_images_from_other_albums()
	{
		$this->assertSame(array(1, 2), $this->image->get_image_ids_by_album(array(1, 2, 4, 999), 1));
	}

	public function test_lock_images_is_scoped_to_the_checked_album()
	{
		$this->user->data['user_id'] = 2;
		$this->image->lock_images(array(1, 4), 1);

		$sql = 'SELECT image_id, image_status
			FROM phpbb_gallery_images
			WHERE ' . $this->db->sql_in_set('image_id', array(1, 4)) . '
			ORDER BY image_id ASC';
		$result = $this->db->sql_query($sql);
		$statuses = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$statuses[(int) $row['image_id']] = (int) $row['image_status'];
		}
		$this->db->sql_freeresult($result);

		$this->assertSame(\phpbbgallery\core\block::STATUS_LOCKED, $statuses[1]);
		$this->assertSame(\phpbbgallery\core\block::STATUS_APPROVED, $statuses[4]);
	}

	/**
	 * TODO: Add test for generate_link
	 */

	/**
	 * TODO: Add test for get_image_data
	 */

	/**
	 * TODO: Add test for approve_images
	 */

	/**
	 * TODO: Add test for unapprove_images
	 */

	/**
	 * TODO: Add test for move_image
	 */

	/**
	 * TODO: Add test for lock_image
	 */

	/**
	 * TODO: Add test for get_last_image
	 */

	/**
	 * Test for assign_block is done in tests\core\core_search_test
	 */
}
