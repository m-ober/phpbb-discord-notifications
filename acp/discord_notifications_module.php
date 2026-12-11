<?php
/**
 * Discord Notifications extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2018, Tyler Olsen, https://github.com/rootslinux
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace mober\discordnotifications\acp;

/**
 * Discord Notifications ACP module.
 */
class discord_notifications_module
{
	// The minimum number of characters that the user can set for the post preview setting.
	// Note that a zero value is valid and disables previews.
	const MIN_POST_PREVIEW_LENGTH = 10;

	// The maximum number of characters that the user can set for the post preview setting.
	// See: https://discord.com/developers/docs/resources/channel#embed-object-embed-limits
	const MAX_POST_PREVIEW_LENGTH = 1024;

	// The name for the form used for this page
	const PAGE_FORM_NAME = 'acp_mober_discord_notifications';

	/** @var string */
	public $page_title;

	/** @var string */
	public $tpl_name;

	/** @var string */
	public $u_action;

	/** @var \phpbb\cache\driver\driver_interface */
	protected $cache;

	/** @var \phpbb\config\config */
	protected $config;

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var \phpbb\language\language */
	protected $language;

	/** @var \phpbb\log\log */
	protected $log;

	/** @var \phpbb\request\request */
	protected $request;

	/** @var \phpbb\template\template */
	protected $template;

	/** @var \phpbb\user */
	protected $user;

	/** @var bool */
	private  $curl_available;

	public function main($id, $mode)
	{
		global $phpbb_container;

		$this->cache = $phpbb_container->get('cache.driver');
		$this->config = $phpbb_container->get('config');
		$this->db = $phpbb_container->get('dbal.conn');
		$this->language = $phpbb_container->get('language');
		$this->log = $phpbb_container->get('log');
		$this->request = $phpbb_container->get('request');
		$this->template = $phpbb_container->get('template');
		$this->user = $phpbb_container->get('user');
		$this->curl_available = extension_loaded('curl');

		$this->language->add_lang('acp_discord_notifications', 'mober/discordnotifications');
		$this->page_title = $this->language->lang('ACP_DISCORD_NOTIFICATIONS');

		add_form_key(self::PAGE_FORM_NAME);

		switch ($mode)
		{
			case 'webhooks':
				$this->tpl_name = 'acp_discord_notifications_webhooks';
				$action = $this->request->variable('action', '');

				if ($action === 'edit')
				{
					// An unknown alias (for example one deleted in another tab) shows the list again
					if ($this->process_edit_webhook())
					{
						$this->tpl_name = 'acp_discord_notifications_webhook_edit';
						break;
					}
				}
				else if ($this->request->is_set_post('action_send_test_message'))
				{
					$this->process_send_test_message();
				}
				else if ($action === 'delete')
				{
					$this->process_delete_webhook($id, $mode);
				}
				else if ($this->request->is_set_post('submit'))
				{
					$this->process_webhooks_form_submit();
				}

				$this->generate_webhook_section();
				break;

			case 'mapping':
				$this->tpl_name = 'acp_discord_notifications_mapping';

				if ($this->request->is_set_post('submit'))
				{
					$this->process_mapping_form_submit();
				}

				$this->generate_webhook_section();
				$this->generate_forum_section();
				break;

			case 'settings':
			default:
				$this->tpl_name = 'acp_discord_notifications_settings';

				if ($this->request->is_set_post('submit'))
				{
					$this->process_settings_form_submit();
				}
				break;
		}

		// Assign template values so that the page reflects the state of the extension settings
		$this->template->assign_vars([
			'DN_MASTER_ENABLE'				=> $this->config['discord_notifications_enabled'],
			'DN_POST_PREVIEW_LENGTH'		=> $this->config['discord_notifications_post_preview_length'],
			'DN_POST_PREVIEW_DESCRIPTION'	=> sprintf($this->language->lang('DN_POST_PREVIEW_DESCRIPTION'), self::MIN_POST_PREVIEW_LENGTH, self::MAX_POST_PREVIEW_LENGTH),
			'DN_TEST_MESSAGE_TEXT'			=> $this->language->lang('DN_TEST_MESSAGE_TEXT'),
			'DN_CONNECT_TIMEOUT'			=> $this->config['discord_notifications_connect_timeout'],
			'DN_EXEC_TIMEOUT'				=> $this->config['discord_notifications_exec_timeout'],

			'DN_POST_CREATE'				=> $this->config['discord_notification_type_post_create'],
			'DN_POST_UPDATE'				=> $this->config['discord_notification_type_post_update'],
			'DN_POST_DELETE'				=> $this->config['discord_notification_type_post_delete'],
			'DN_POST_LOCK'					=> $this->config['discord_notification_type_post_lock'],
			'DN_POST_UNLOCK'				=> $this->config['discord_notification_type_post_unlock'],
			'DN_POST_APPROVE'				=> $this->config['discord_notification_type_post_approve'],

			'DN_TOPIC_CREATE'				=> $this->config['discord_notification_type_topic_create'],
			'DN_TOPIC_UPDATE'				=> $this->config['discord_notification_type_topic_update'],
			'DN_TOPIC_DELETE'				=> $this->config['discord_notification_type_topic_delete'],
			'DN_TOPIC_LOCK'					=> $this->config['discord_notification_type_topic_lock'],
			'DN_TOPIC_UNLOCK'				=> $this->config['discord_notification_type_topic_unlock'],
			'DN_TOPIC_APPROVE'				=> $this->config['discord_notification_type_topic_approve'],

			'DN_USER_CREATE'				=> $this->config['discord_notification_type_user_create'],
			'DN_USER_DELETE'				=> $this->config['discord_notification_type_user_delete'],

			'DN_DEFAULT_WEBHOOK'			=> $this->config['discord_notification_default_webhook'],

			'DN_CURL_AVAILABLE'				=> $this->curl_available,
			'U_ACTION'						=> $this->u_action,
		]);
	}

	/**
	 * Additional validation compared to `filter_var($url, FILTER_VALIDATE_URL)`:
	 * Scheme must be "http" or "https".
	 *
	 * @param string $url
	 * @return bool
	 */
	private function validate_url($url)
	{
		$info = parse_url($url);
		if ($info === false || !isset($info['scheme'], $info['host'], $info['path']))
		{
			return false;
		}
		$scheme = strtolower($info['scheme']);
		if ($scheme !== 'http' && $scheme !== 'https')
		{
			return false;
		}
		return true;
	}

	/**
	 * Called when the user clicks the "Send Test Message" button on the page. Sends the content in the
	 * Text Message input to Discord.
	 */
	private function process_send_test_message()
	{
		global $table_prefix, $phpbb_container;

		$this->validate_post_request();

		$webhook = $this->request->variable('dn_test_webhook', '', true);
		$test_message = $this->request->variable('dn_test_message', '', true);

		// Check user inputs before attempting to send the message
		if ($test_message == '')
		{
			trigger_error($this->language->lang('DN_TEST_BAD_MESSAGE') . adm_back_link($this->u_action), E_USER_WARNING);
		}
		if ($webhook == '')
		{
			trigger_error($this->language->lang('DN_TEST_BAD_WEBHOOK') . adm_back_link($this->u_action), E_USER_WARNING);
		}

		$sql = "SELECT url FROM {$table_prefix}discord_webhooks WHERE alias = '" . $this->db->sql_escape($webhook) . "'";
		$result = $this->db->sql_query($sql);
		$data = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$notification_service = $phpbb_container->get('mober.discordnotifications.notification_service');
		$result = $notification_service->force_send_discord_notification($data['url'], $test_message);
		if ($result)
		{
			trigger_error($this->language->lang('DN_TEST_SUCCESS') . adm_back_link($this->u_action));
		}
		else
		{
			trigger_error($this->language->lang('DN_TEST_FAILURE') . adm_back_link($this->u_action), E_USER_WARNING);
		}
	}

	/**
	 * Deletes a webhook after the user confirmed it, and removes it from all forum mappings.
	 *
	 * @param string $id   The module ID, needed to return to this module from the confirmation page
	 * @param string $mode The module mode, needed to return to this module from the confirmation page
	 */
	private function process_delete_webhook($id, $mode)
	{
		global $table_prefix;

		$alias = $this->request->variable('alias', '', true);
		if ($this->get_webhook_url($alias) === false)
		{
			return;
		}

		if (confirm_box(true))
		{
			$sql = "DELETE FROM {$table_prefix}discord_webhooks WHERE alias = '" . $this->db->sql_escape($alias) . "'";
			$this->db->sql_query($sql);

			$sql = "UPDATE " . FORUMS_TABLE . " SET discord_notifications = '' WHERE discord_notifications = '" . $this->db->sql_escape($alias) . "'";
			$this->db->sql_query($sql);

			if ($this->config['discord_notification_default_webhook'] === $alias)
			{
				$this->config->set('discord_notification_default_webhook', '');
			}

			$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'ACP_DISCORD_NOTIFICATIONS_LOG_UPDATE');
			$this->cache->destroy('mober_discord_notifications');

			if ($this->request->is_ajax())
			{
				$json_response = new \phpbb\json_response;
				$json_response->send([
					'MESSAGE_TITLE'	=> $this->language->lang('INFORMATION'),
					'MESSAGE_TEXT'	=> $this->language->lang('DN_SETTINGS_SAVED'),
					'REFRESH_DATA'	=> ['time' => 3],
				]);
			}
			trigger_error($this->language->lang('DN_SETTINGS_SAVED') . adm_back_link($this->u_action));
		}
		else
		{
			// Returns without doing anything when the user cancelled, so the list is shown again
			confirm_box(false, $this->language->lang('CONFIRM_OPERATION'), build_hidden_fields([
				'i'			=> $id,
				'mode'		=> $mode,
				'action'	=> 'delete',
				'alias'		=> $alias,
			]));
		}
	}

	/**
	 * Shows the page for editing the alias and URL of a webhook, and saves them when that page is submitted.
	 * Renaming also moves all forum mappings and the global events setting over to the new alias.
	 *
	 * @return bool false if there is no webhook with the requested alias
	 */
	private function process_edit_webhook()
	{
		global $table_prefix;

		$alias = $this->request->variable('alias', '', true);
		$url = $this->get_webhook_url($alias);
		if ($url === false)
		{
			return false;
		}
		$u_edit = $this->u_action . '&amp;action=edit&amp;alias=' . urlencode(htmlspecialchars_decode($alias, ENT_COMPAT));

		if ($this->request->is_set_post('submit'))
		{
			$this->validate_post_request();

			$url = $this->request->variable('dn_webhook_url', '');
			if (!$this->validate_url($url))
			{
				trigger_error($this->language->lang('DN_WEBHOOK_URL_INVALID') . adm_back_link($u_edit), E_USER_WARNING);
			}

			// An empty alias can only be sent by bypassing the required field: keep the current one
			$new_alias = $this->request->variable('dn_webhook_alias', '', true);
			if ($new_alias === '')
			{
				$new_alias = $alias;
			}

			// The alias is the primary key. Excluding the current alias allows changing only its case on
			// databases that compare case-insensitively.
			if ($new_alias !== $alias)
			{
				$sql = "SELECT alias FROM {$table_prefix}discord_webhooks
					WHERE alias = '" . $this->db->sql_escape($new_alias) . "'
						AND alias <> '" . $this->db->sql_escape($alias) . "'";
				$result = $this->db->sql_query_limit($sql, 1);
				$alias_exists = $this->db->sql_fetchrow($result) !== false;
				$this->db->sql_freeresult($result);
				if ($alias_exists)
				{
					trigger_error($this->language->lang('DN_WEBHOOK_ALIAS_EXISTS', $new_alias) . adm_back_link($u_edit), E_USER_WARNING);
				}
			}

			$this->db->sql_transaction('begin');

			$sql = "UPDATE {$table_prefix}discord_webhooks
				SET alias = '" . $this->db->sql_escape($new_alias) . "', url = '" . $this->db->sql_escape($url) . "'
				WHERE alias = '" . $this->db->sql_escape($alias) . "'";
			$this->db->sql_query($sql);

			if ($new_alias !== $alias)
			{
				$sql = "UPDATE " . FORUMS_TABLE . "
					SET discord_notifications = '" . $this->db->sql_escape($new_alias) . "'
					WHERE discord_notifications = '" . $this->db->sql_escape($alias) . "'";
				$this->db->sql_query($sql);
			}

			$this->db->sql_transaction('commit');

			if ($new_alias !== $alias && $this->config['discord_notification_default_webhook'] === $alias)
			{
				$this->config->set('discord_notification_default_webhook', $new_alias);
			}

			$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'ACP_DISCORD_NOTIFICATIONS_LOG_UPDATE');
			$this->cache->destroy('mober_discord_notifications');

			trigger_error($this->language->lang('DN_SETTINGS_SAVED') . adm_back_link($this->u_action));
		}

		$this->template->assign_vars([
			'DN_WEBHOOK_ALIAS'	=> $alias,
			'DN_WEBHOOK_URL'	=> $url,
			'U_EDIT_ACTION'		=> $u_edit,
			'U_BACK'			=> $this->u_action,
		]);

		return true;
	}

	/**
	 * Returns the URL of a webhook.
	 *
	 * @param string $alias
	 * @return string|false false if there is no webhook with that alias
	 */
	private function get_webhook_url($alias)
	{
		global $table_prefix;

		$sql = "SELECT url FROM {$table_prefix}discord_webhooks WHERE alias = '" . $this->db->sql_escape($alias) . "'";
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $row === false ? false : $row['url'];
	}

	/**
	 * Shortens a webhook URL for display, so the secret token is not shown: keeps only the scheme and host.
	 *
	 * @param string $url A URL that passed validate_url()
	 * @return string
	 */
	private function shorten_webhook_url($url)
	{
		$info = parse_url($url);
		return $info['scheme'] . '://' . $info['host'] . (isset($info['port']) ? ':' . $info['port'] : '') . '/…';
	}

	private function process_settings_form_submit()
	{
		$this->validate_post_request();

		// Get form values for the main settings
		$master_enable = $this->request->variable('dn_master_enable', 0);
		$preview_length = $this->request->variable('dn_post_preview_length', '');

		// Verify that the post preview length is a numeric string, convert to an int and check the valid range
		if (!is_numeric($preview_length))
		{
			trigger_error(
				sprintf(
					$this->language->lang('DN_POST_PREVIEW_INVALID'),
					self::MIN_POST_PREVIEW_LENGTH,
					self::MAX_POST_PREVIEW_LENGTH
				) . adm_back_link($this->u_action),
				E_USER_WARNING
			);
		}
		$preview_length = (int) $preview_length;
		if ($preview_length != 0 && ($preview_length < self::MIN_POST_PREVIEW_LENGTH || $preview_length > self::MAX_POST_PREVIEW_LENGTH))
		{
			trigger_error(
				sprintf(
					$this->language->lang('DN_POST_PREVIEW_INVALID'),
					self::MIN_POST_PREVIEW_LENGTH,
					self::MAX_POST_PREVIEW_LENGTH
				) . adm_back_link($this->u_action),
				E_USER_WARNING
			);
		}

		$connect_timeout = max(1, (int) $this->request->variable('dn_connect_to', 0));
		$exec_timeout = max(1, (int) $this->request->variable('dn_exec_to', 0));

		$this->config->set('discord_notifications_enabled', $master_enable);
		$this->config->set('discord_notifications_post_preview_length', $preview_length);
		$this->config->set('discord_notifications_connect_timeout', $connect_timeout);
		$this->config->set('discord_notifications_exec_timeout', $exec_timeout);

		// Log the settings change
		$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'ACP_DISCORD_NOTIFICATIONS_LOG_UPDATE');
		// Destroy any cached discord notification data
		$this->cache->destroy('mober_discord_notifications');

		trigger_error($this->language->lang('DN_SETTINGS_SAVED') . adm_back_link($this->u_action));
	}

	private function process_webhooks_form_submit()
	{
		global $table_prefix;

		$this->validate_post_request();

		// Create new entry
		$new_alias = $this->request->variable('dn_webhook_new_alias', '', true);
		$new_url = $this->request->variable('dn_webhook_new_url', '');
		if ($new_alias !== '' && $new_url !== '')
		{
			if (!$this->validate_url($new_url))
			{
				trigger_error($this->language->lang('DN_WEBHOOK_URL_INVALID') . adm_back_link($this->u_action), E_USER_WARNING);
			}

			// The alias is the primary key, so inserting an existing one would fail with an SQL error
			$sql = "SELECT alias FROM {$table_prefix}discord_webhooks WHERE alias = '" . $this->db->sql_escape($new_alias) . "'";
			$result = $this->db->sql_query_limit($sql, 1);
			$alias_exists = $this->db->sql_fetchrow($result) !== false;
			$this->db->sql_freeresult($result);
			if ($alias_exists)
			{
				trigger_error($this->language->lang('DN_WEBHOOK_ALIAS_EXISTS', $new_alias) . adm_back_link($this->u_action), E_USER_WARNING);
			}

			$sql = "INSERT INTO {$table_prefix}discord_webhooks(alias, url) VALUES('" . $this->db->sql_escape($new_alias) . "', '" . $this->db->sql_escape($new_url) . "')";
			$this->db->sql_query($sql);
		}

		// Log the settings change
		$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'ACP_DISCORD_NOTIFICATIONS_LOG_UPDATE');
		// Destroy any cached discord notification data
		$this->cache->destroy('mober_discord_notifications');

		trigger_error($this->language->lang('DN_SETTINGS_SAVED') . adm_back_link($this->u_action));
	}

	private function process_mapping_form_submit()
	{
		$this->validate_post_request();

		// Update configuration per forum
		$forum_configuration = $this->request->variable('dn_forum', [0 => ''], true);
		foreach ($forum_configuration as $id => $value)
		{
			$sql = "UPDATE " . FORUMS_TABLE . " SET discord_notifications = '" . $this->db->sql_escape($value) .
				"' WHERE forum_id = " . (int) $id;
			$this->db->sql_query($sql);
		}

		$this->config->set('discord_notification_type_post_create', $this->request->variable('dn_post_create', 0));
		$this->config->set('discord_notification_type_post_update', $this->request->variable('dn_post_update', 0));
		$this->config->set('discord_notification_type_post_delete', $this->request->variable('dn_post_delete', 0));
		$this->config->set('discord_notification_type_post_lock', $this->request->variable('dn_post_lock', 0));
		$this->config->set('discord_notification_type_post_unlock', $this->request->variable('dn_post_unlock', 0));
		$this->config->set('discord_notification_type_post_approve', $this->request->variable('dn_post_approve', 0));

		$this->config->set('discord_notification_type_topic_create', $this->request->variable('dn_topic_create', 0));
		$this->config->set('discord_notification_type_topic_update', $this->request->variable('dn_topic_update', 0));
		$this->config->set('discord_notification_type_topic_delete', $this->request->variable('dn_topic_delete', 0));
		$this->config->set('discord_notification_type_topic_lock', $this->request->variable('dn_topic_lock', 0));
		$this->config->set('discord_notification_type_topic_unlock', $this->request->variable('dn_topic_unlock', 0));
		$this->config->set('discord_notification_type_topic_approve', $this->request->variable('dn_topic_approve', 0));

		$this->config->set('discord_notification_type_user_create', $this->request->variable('dn_user_create', 0));
		$this->config->set('discord_notification_type_user_delete', $this->request->variable('dn_user_delete', 0));

		$this->config->set('discord_notification_default_webhook', $this->request->variable('dn_webhook_default', '', true));

		// Log the settings change
		$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'ACP_DISCORD_NOTIFICATIONS_LOG_UPDATE');
		// Destroy any cached discord notification data
		$this->cache->destroy('mober_discord_notifications');

		trigger_error($this->language->lang('DN_SETTINGS_SAVED') . adm_back_link($this->u_action));
	}

	private function generate_webhook_section()
	{
		global $table_prefix;

		$sql = "SELECT alias, url FROM {$table_prefix}discord_webhooks ORDER BY alias";
		$result = $this->db->sql_query($sql);

		while ($row = $this->db->sql_fetchrow($result))
		{
			$u_alias = urlencode(htmlspecialchars_decode($row['alias'], ENT_COMPAT));
			$tpl_row = [
				'ALIAS'		=> $row['alias'],
				'URL_SHORT'	=> $this->shorten_webhook_url($row['url']),
				'U_EDIT'	=> $this->u_action . '&amp;action=edit&amp;alias=' . $u_alias,
				'U_DELETE'	=> $this->u_action . '&amp;action=delete&amp;alias=' . $u_alias,
			];
			$this->template->assign_block_vars('webhookrow', $tpl_row);
		}
		$this->db->sql_freeresult($result);
	}

	/**
	 * Generates the section of the ACP page listing all of the categories and forums, in order, with the webhook
	 * that is notified for events in that forum (or, for a category, in every forum below it).
	 */
	private function generate_forum_section()
	{
		global $phpbb_root_path, $phpEx;
		if (!function_exists('get_forum_parents'))
		{
			include($phpbb_root_path . 'includes/functions_display.' . $phpEx);
		}

		$sql = "SELECT forum_id, forum_type, forum_name, left_id, right_id, parent_id, forum_parents, discord_notifications
			FROM " . FORUMS_TABLE . "
			ORDER BY left_id";
		$result = $this->db->sql_query($sql);

		// The chain of forums enclosing the current row, outermost first
		$ancestors = [];

		while ($row = $this->db->sql_fetchrow($result))
		{
			while (!empty($ancestors) && end($ancestors)['right_id'] < $row['left_id'])
			{
				array_pop($ancestors);
			}

			// A webhook mapped to a category overrides the mapping of everything below it,
			// so those inputs are disabled (but keep their value) while the category has one
			$category_ids = [];
			$overridden = false;
			foreach ($ancestors as $ancestor)
			{
				if ($ancestor['forum_type'] == FORUM_CAT)
				{
					$category_ids[] = $ancestor['forum_id'];
					$overridden = $overridden || $ancestor['discord_notifications'] !== '';
				}
			}

			$ancestors[] = [
				'forum_id'				=> (int) $row['forum_id'],
				'forum_type'			=> (int) $row['forum_type'],
				'right_id'				=> (int) $row['right_id'],
				'discord_notifications'	=> $row['discord_notifications'],
			];

			// Other forum types (links) are ignored
			if ($row['forum_type'] != FORUM_CAT && $row['forum_type'] != FORUM_POST)
			{
				continue;
			}

			// The input names are built from the forum IDs, so the submitted form maps each value to its forum
			$tpl_row = [
				'S_IS_CAT'		=> $row['forum_type'] == FORUM_CAT,
				'S_OVERRIDDEN'	=> $overridden,
				'FORUM_NAME'	=> $row['forum_name'],
				'FORUM_ID'		=> $row['forum_id'],
				'ALIAS'			=> $row['discord_notifications'],
				'CATEGORY_IDS'	=> implode(' ', $category_ids),
				'PARENTS'		=> '',
			];
			if ($row['forum_type'] == FORUM_POST)
			{
				$parents = get_forum_parents($row);
				if (is_array($parents))
				{
					foreach ($parents as $parent)
					{
						$tpl_row['PARENTS'] .= $parent[0] . ' &rarr; ';
					}
				}
			}
			$this->template->assign_block_vars('forumrow', $tpl_row);
		}
		$this->db->sql_freeresult($result);
	}

	private function validate_post_request()
	{
		if (!check_form_key(self::PAGE_FORM_NAME))
		{
			trigger_error($this->language->lang('FORM_INVALID') . adm_back_link($this->u_action), E_USER_WARNING);
		}
	}
}
