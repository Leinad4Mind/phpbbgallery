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
* @group core_dev
*/
require_once dirname(__FILE__) . '/../../../../includes/functions.php';

class core_rating_test extends core_base
{
	protected $gallery_cache;
	protected $gallery_user;
	protected $gallery_auth;
	protected $gallery_rating;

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

		// Record every formatting argument, including the rating and the vote count.
		$this->language = $this->getMockBuilder('\phpbb\language\language')
			->disableOriginalConstructor()
			->getMock();
		$this->language->method('lang')->willReturnCallback(function ()
		{
			return func_get_args();
		});
		$this->gallery_rating = new \phpbbgallery\core\rating(
			$this->db,
			$this->template,
			$this->user,
			$this->language,
			$this->request,
			$this->gallery_config,
			$this->gallery_auth,
			'phpbb_gallery_images',
			'phpbb_gallery_albums',
			'phpbb_gallery_rates'
		);
	}

	/**
	 * Test rating loader
	 */

	public function test_loader()
	{
		$this->gallery_rating->loader(1);
		$this->assertEquals($this->gallery_rating->image_id, 1);

	}

	/**
	 * Test rating get_image_rating
	 */
	public function test_get_image_rating()
	{
		$this->user->expects($this->once())->method('format_date')->with(1700003600, false, true)->willReturn('end');
		$this->gallery_rating->loader(1, array('image_contest' => 1), array('contest_start' => 1700000000, 'contest_end' => 3600));
		$this->assertSame(array('CONTEST_RATING_HIDDEN'), $this->gallery_rating->get_image_rating(false, false));
		$this->assertSame(array('CONTEST_RESULT_HIDDEN', 'end'), $this->gallery_rating->get_image_rating());

		$this->gallery_rating->loader(1, array('image_contest' => 0, 'image_rate_avg' => 750, 'image_rates' => 2));
		$this->assertSame(array('RATING_STRINGS', 2, 7.5), $this->gallery_rating->get_image_rating());
		$this->assertSame(array('RATING_STRINGS_USER', 2, 7.5, 8), $this->gallery_rating->get_image_rating(8));
	}

	public function test_closing_contest_reveals_result_without_a_personal_vote()
	{
		// Derive the standings from votes, not the precomputed totals in the fixture.
		$this->db->sql_query('UPDATE phpbb_gallery_images SET image_album_id = 5, image_contest = 1, image_status = 1
			WHERE image_id IN (1, 2)');
		$this->db->sql_query('UPDATE phpbb_gallery_rates SET rate_point = 1 WHERE rate_image_id = 1');
		$this->db->sql_query('INSERT INTO phpbb_gallery_rates (rate_image_id, rate_user_id, rate_user_ip, rate_point)
			VALUES (2, 2, \'localhost\', 1)');
		$this->db->sql_query('INSERT INTO phpbb_gallery_rates (rate_image_id, rate_user_id, rate_user_ip, rate_point)
			VALUES (2, 3, \'localhost\', 2)');
		$this->gallery_rating->recalc_image_rating(array(1, 2));
		$contest = new \phpbbgallery\core\contest($this->db, $this->gallery_config, 'phpbb_gallery_images', 'phpbb_gallery_contests');
		$contest->end(5, 1, 1700003600);
		$result = $contest->get_contest(1);
		$this->assertEquals(2, $result['contest_first']);
		$this->assertEquals(1, $result['contest_second']);

		$this->user->expects($this->never())->method('format_date');
		$this->gallery_rating->loader(2);
		$this->assertSame(array('RATING_STRINGS', 2, 1.5), $this->gallery_rating->get_image_rating(0));
		$this->assertSame(array('RATING_STRINGS_USER', 2, 1.5, 1), $this->gallery_rating->get_image_rating(1));
	}

	/*
	 * Provide data for get get_user_rating
	 */
	public function data_get_user_rating()
	{
		return array(
			'anon' => array(
				1,
				-1
			),
			'uid2'	=> array(
				2,
				10
			),
			'uid3'	=> array(
				3,
				9
			),
			'uid4'	=> array(
				4,
				2
			),
		);
	}
	/**
	 * Test rating get_user_rating
	 *
	 * @dataProvider data_get_user_rating
	 */
	public function test_get_user_rating($uid, $test)
	{
		$this->gallery_rating->loader(1);
		$this->gallery_rating->user_rating = array('4' => 2);
		if ($test == -1)
		{
			$this->assertFalse($this->gallery_rating->get_user_rating($uid));
		}
		else
		{
			$this->assertEquals($this->gallery_rating->get_user_rating($uid), $test);
		}
	}

	/*
	 * Provide data for get get_submit_rating
	 */
	public function data_submit_rating()
	{
		return array(
			'norm'	=> array(
				2, // Loader
				3, // User Id
				3, // Score
				'1', //IP
				3 // Expected
			),
			/*'change_req' => array(
				2, // Loader
				3, // User Id
				4, // Score
				'1', //IP
				-1 // Expected
			),*/
			'anon' => array(
				2, // Loader
				1, // User Id
				4, // Score
				'1', //IP
				-1 // Expected
			),
			'image_in_Db_norm_change' => array(
				1, // Loader
				2, // User Id
				3, // Score
				'1', //IP
				-1 // Expected
			),
			'image_in_Db_anon' => array(
				1, // Loader
				1, // User Id
				3, // Score
				'1', //IP
				-1 // Expected
			),
		);
	}

	/**
	 * Test rating submit_rating
	 *
	 * @dataProvider data_submit_rating
	 */
	public function test_submit_rating($loader, $user_id, $score, $ip, $expected)
	{
		$this->gallery_rating->loader($loader);
		if ($expected == -1)
		{
			$this->assertFalse($this->gallery_rating->submit_rating($user_id, $score, $ip));
		}
		else
		{
			$this->gallery_rating->submit_rating($user_id, $score, $ip);
			$this->assertEquals($this->gallery_rating->user_rating[$user_id], $expected);
		}


	}
}
