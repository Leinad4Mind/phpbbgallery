<?php
/**
 * phpBB Gallery - ACP CleanUp Extension
 *
 * @package   phpbbgallery/acpcleanup
 * @author    Leinad4Mind
 * @copyright 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\acpcleanup;

class ext extends \phpbb\extension\base
{
	/**
	 * Check whether or not the extension can be enabled.
	 * Checks dependencies and requirements.
	 *
	 * @return bool
	 */
	public function is_enableable()
	{
		$manager = $this->container->get('ext.manager');
		$user = $this->container->get('user');

		$core_ext = 'phpbbgallery/core';

		// Check if core is installed (enabled or disabled)
		$is_enabled = $manager->is_enabled($core_ext);
		$is_disabled = $manager->is_disabled($core_ext);

		if (!$is_enabled && !$is_disabled)
		{
			// Core not installed at all
			$user->add_lang_ext('phpbbgallery/acpcleanup', 'info_acp_gallery_cleanup');
			trigger_error($user->lang('GALLERY_CORE_NOT_FOUND'), E_USER_WARNING);
			return false;
		}

		if ($is_disabled)
		{
			// Core installed but disabled — enable it automatically
			$manager->enable($core_ext);
		}

		// If here, core is either enabled or just enabled now
		return true;
	}
}
