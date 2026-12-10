<?php

namespace mober\discordnotifications\migrations\v309;

class update_version extends \phpbb\db\migration\migration
{
	static public function depends_on()
	{
		return ['\mober\discordnotifications\migrations\v308\add_version'];
	}

	public function effectively_installed()
	{
		return isset($this->config['discord_notification_version']) &&
			version_compare($this->config['discord_notification_version'], '3.0.9', '>=');
	}

	public function update_data()
	{
		return [
			['config.update', ['discord_notification_version', '3.0.9']],
		];
	}
}
