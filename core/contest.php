<?php
/**
 * phpBB Gallery - Core Extension
 *
 * @package   phpbbgallery/core
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

/**
* @ignore
*/

namespace phpbbgallery\core;

class contest
{
	/**
	 * @var \phpbb\db\driver\driver_interface
	 */
	private $db;

	/**
	 * @var \phpbbgallery\core\config
	 */
	private $gallery_config;

	/**
	 * @var string
	 */
	private $images_table;

	/**
	 * @var string
	 */
	private $contest_table;

	const NUM_IMAGES = 3;

	/**
	* There are different modes to calculate who won the contest.
	* This value should be one of the constant-names below.
	*/
	static public $mode = self::MODE_AVERAGE;

	/**
	* The image with the highest average wins.
	*/
	const MODE_AVERAGE = 1;
	/**
	* The image with the highest number of total points wins.
	*/
	const MODE_SUM = 2;

	public function __construct(\phpbb\db\driver\driver_interface $db,
								\phpbbgallery\core\config $gallery_config,
								$images_table, $contests_table)
	{
		$this->db = $db;
		$this->gallery_config = $gallery_config;
		$this->images_table = $images_table;
		$this->contest_table = $contests_table;
	}

	/**
	* Get the contest row from the table
	*
	* @param	int		$id				ID of the contest or album, depending on second parameter
	* @param	string	$mode			contest or album ID to get the contest.
	* @param	bool	$throw_error	Shall we throw an error if the contest was not found?
	*
	* @return	mixed	Either the array or boolean false if contest does not exist
	*/
	public function get_contest($id, $mode = 'contest', $throw_error = true)
	{
		$sql = 'SELECT *
			FROM ' . $this->contest_table . '
			WHERE ' . (($mode === 'album') ? 'contest_album_id' : 'contest_id') . ' = ' . (int) $id;
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row && $throw_error)
		{
			trigger_error('NO_CONTEST', E_USER_ERROR);
		}

		return (!$row) ? false : $row;
	}

	private function get_tabulation()
	{
		switch (self::$mode)
		{
			case self::MODE_AVERAGE:
				return 'image_rate_avg DESC, image_rate_points DESC, image_id ASC';
			case self::MODE_SUM:
				return 'image_rate_points DESC, image_rate_avg DESC, image_id ASC';
		}
	}

	public function is_step($mode, $album_data)
	{
		switch ($mode)
		{
			case 'upload':
				return (!$album_data['contest_id'] || ((($album_data['contest_start']) < time()) &&
					(time() < ($album_data['contest_start'] + $album_data['contest_rating']))));
			case 'rate':
				return (!$album_data['contest_id'] || ((($album_data['contest_start'] + $album_data['contest_rating']) < time()) &&
					(time() < ($album_data['contest_start'] + $album_data['contest_end']))));
			case 'comment':
				return (!$album_data['contest_id'] || (time() > ($album_data['contest_start'] + $album_data['contest_end'])));
		}
	}

	public function end($album_id, $contest_id, $end_time)
	{
		$this->update_results($album_id, $contest_id, $end_time);
		$this->resync_ended_count();
	}

	/** Recount after closing, reopening or removing a contest. */
	public function resync_ended_count()
	{
		$sql = 'SELECT COUNT(*) AS ended
			FROM ' . $this->contest_table . '
			WHERE contest_marked = ' . (int) block::NO_CONTEST;
		$result = $this->db->sql_query($sql);
		$count = (int) $this->db->sql_fetchfield('ended');
		$this->db->sql_freeresult($result);
		$this->gallery_config->set('contests_ended', $count);
	}

	public function resync_albums($album_ids)
	{
		foreach (array_unique(array_map('intval', (array) $album_ids)) as $album_id)
		{
			$this->resync($album_id);
		}
	}

	public function resync($album_id)
	{
		$contest = $this->get_contest($album_id, 'album', false);
		if (!$contest)
		{
			return;
		}

		$end_time = $contest['contest_marked'] ? null : $contest['contest_start'] + $contest['contest_end'];
		$this->update_results($album_id, $contest['contest_id'], $end_time);
	}

	/**
	 * Reset obsolete places before awarding new ones. Entries in an active
	 * contest (no end time supplied) stay anonymous and have no podium.
	 */
	private function update_results($album_id, $contest_id, $end_time)
	{
		$marked = ($end_time === null) ? block::IN_CONTEST : block::NO_CONTEST;
		$sql = 'UPDATE ' . $this->images_table . '
			SET image_contest = ' . (int) $marked . ',
				image_contest_rank = 0,
				image_contest_end = 0
			WHERE image_album_id = ' . (int) $album_id;
		$this->db->sql_query($sql);

		$winners = array();
		if (!$marked)
		{
			$sql = 'SELECT image_id
				FROM ' . $this->images_table . '
				WHERE image_album_id = ' . (int) $album_id . '
					AND image_status = ' . (int) block::STATUS_APPROVED . '
				ORDER BY ' . $this->get_tabulation();
			$result = $this->db->sql_query_limit($sql, self::NUM_IMAGES);
			while ($row = $this->db->sql_fetchrow($result))
			{
				$winners[] = (int) $row['image_id'];
			}
			$this->db->sql_freeresult($result);
		}

		$sql = 'UPDATE ' . $this->contest_table . '
			SET ' . $this->db->sql_build_array('UPDATE', array(
				'contest_marked'	=> $marked,
				'contest_first'		=> $winners[0] ?? 0,
				'contest_second'	=> $winners[1] ?? 0,
				'contest_third'		=> $winners[2] ?? 0,
			)) . '
			WHERE contest_id = ' . (int) $contest_id;
		$this->db->sql_query($sql);

		foreach ($winners as $index => $image_id)
		{
			$sql = 'UPDATE ' . $this->images_table . '
				SET image_contest_end = ' . (int) $end_time . ',
					image_contest_rank = ' . ($index + 1) . '
				WHERE image_id = ' . (int) $image_id;
			$this->db->sql_query($sql);
		}
	}
}
