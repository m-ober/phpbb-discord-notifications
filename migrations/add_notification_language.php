<?php
/**
 * Discord Notifications extension for the phpBB Forum Software package.
 *
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace mober\discordnotifications\migrations;

/**
 * Adds the setting for the language of the messages sent to Discord. An empty value keeps the
 * previous behaviour: messages use the language of the user who triggered the event.
 */
class add_notification_language extends \phpbb\db\migration\migration
{
	static public function depends_on()
	{
		return ['\mober\discordnotifications\migrations\v309\update_version'];
	}

	public function effectively_installed()
	{
		return isset($this->config['discord_notifications_language']);
	}

	public function update_data()
	{
		return [
			['config.add', ['discord_notifications_language', '']],
		];
	}
}
