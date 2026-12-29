<?php
/**
 * phpBB Gallery - Core Extension
 *
 * @package   phpbbgallery/core
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\core\migrations;

use phpbb\db\migration\migration;

/**
 * Earlier versions could subtract a locked image even though it remained visible.
 * Rebuild the totals once instead of adding locked images that may already count.
 */
class recount_visible_images extends migration
{
	static public function depends_on()
	{
		return array('\phpbbgallery\core\migrations\remove_rows_of_deleted_images');
	}

	public function update_schema()
	{
		// phpBB skips existing indexes. Restore the original 1.2.0 author index
		// on older installations that lost it, before counting images per user.
		return array(
			'add_index' => array(
				$this->table_prefix . 'gallery_images' => array(
					'uid' => array('image_user_id'),
				),
			),
		);
	}

	public function revert_schema()
	{
		// The uid index belongs to release_1_2_0_db_create.
		return array();
	}

	public function update_data()
	{
		return array(
			array('custom', array(array($this, 'recount'))),
		);
	}

	public function recount()
	{
		$images = $this->table_prefix . 'gallery_images';
		$users = $this->table_prefix . 'gallery_users';
		// In the existing schema, 1 = approved and 2 = locked.
		$visible = 'image_status IN (1, 2)';

		$sql = "UPDATE $users
			SET user_images = (SELECT COUNT(*) FROM $images
				WHERE image_user_id = $users.user_id AND $visible)";
		$this->db->sql_query($sql);

		// Some existing authors have no Gallery settings yet. Skip deleted accounts.
		$sql = "INSERT INTO $users (user_id, user_images, user_permissions)
			SELECT i.image_user_id, COUNT(*), ''
			FROM $images i
			JOIN " . $this->table_prefix . "users u ON u.user_id = i.image_user_id
			LEFT JOIN $users g ON g.user_id = i.image_user_id
			WHERE g.user_id IS NULL AND $visible
			GROUP BY i.image_user_id";
		$this->db->sql_query($sql);

		$sql = "SELECT COUNT(*) AS num_images, SUM(image_comments) AS num_comments
			FROM $images WHERE $visible";
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$this->config->set('phpbb_gallery_num_images', (int) $row['num_images']);
		$this->config->set('phpbb_gallery_num_comments', (int) $row['num_comments']);

		// A reader rebuilding the shared cache before a moderation transaction
		// commits can otherwise retain the old totals. set() does not change
		// is_dynamic on existing entries, so update both flags explicitly.
		$sql = 'UPDATE ' . $this->table_prefix . 'config
			SET is_dynamic = 1
			WHERE ' . $this->db->sql_in_set('config_name', array('phpbb_gallery_num_images', 'phpbb_gallery_num_comments'));
		$this->db->sql_query($sql);
	}
}
