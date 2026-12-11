<?php
/**
 * Discord Notifications extension for the phpBB Forum Software package.
 *
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace mober\discordnotifications\migrations;

/**
 * Adds the notification type for reactions from the cBB Reactions extension. It starts disabled, so boards that
 * have that extension installed do not suddenly get a message for every reaction after updating.
 */
class add_reaction_notification extends \phpbb\db\migration\migration
{
	public function effectively_installed()
	{
		return isset($this->config['discord_notification_type_post_reaction']);
	}

	static public function depends_on()
	{
		return ['\mober\discordnotifications\migrations\clear_category_mappings'];
	}

	public function update_data()
	{
		return [
			['config.add', ['discord_notification_type_post_reaction', 0]],
		];
	}
}
