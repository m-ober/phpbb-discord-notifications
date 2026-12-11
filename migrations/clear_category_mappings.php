<?php
/**
 * Discord Notifications extension for the phpBB Forum Software package.
 *
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace mober\discordnotifications\migrations;

/**
 * Before categories could have a webhook of their own, the value stored for a category was ignored.
 * A category that was converted from a forum may still hold that forum's webhook, which would now
 * apply to every forum inside the category. Clear these values so no category overrides anything
 * until the admin sets a webhook for it.
 */
class clear_category_mappings extends \phpbb\db\migration\migration
{
	static public function depends_on()
	{
		return ['\mober\discordnotifications\migrations\v309\update_version'];
	}

	public function update_data()
	{
		return [
			['custom', [[$this, 'clear_category_mappings']]],
		];
	}

	public function clear_category_mappings()
	{
		$sql = 'UPDATE ' . $this->table_prefix . "forums
			SET discord_notifications = ''
			WHERE forum_type = " . FORUM_CAT;
		$this->db->sql_query($sql);
	}
}
