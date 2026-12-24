<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\service;

/**
 * Reads the settings as the database holds them NOW. phpBB loads its configuration once, when a
 * request or a cron run starts (the plain settings even from a cache file), and a cron run may
 * last minutes: a text must not leave on a consent, a switch or a key another request has
 * changed since (the plugins' shared rules R3, R6, R7).
 */
class settings_reader
{
	/** The `config` rows the reports, the withdrawals and the key field's lock depend on. */
	const NAMES = array(settings::ENABLED, settings::GATEWAY_URL, settings::PROFILE, settings::CONSENT, settings::LEAVING, settings::KEY_REFUSED);

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var \phpbb\config\db_text */
	protected $config_text;

	/** @var string */
	protected $config_table;

	/**
	 * @param \phpbb\db\driver\driver_interface $db           The database.
	 * @param \phpbb\config\db_text             $config_text  phpBB's large-value configuration
	 *     (every `get()` of it is a query).
	 * @param string                            $config_table phpBB's `config` table.
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, \phpbb\config\db_text $config_text, $config_table)
	{
		$this->db = $db;
		$this->config_text = $config_text;
		$this->config_table = $config_table;
	}

	/**
	 * The settings now: to read only ({@see NAMES}, the key and the webhook secret), a change
	 * made on them is not stored.
	 *
	 * @return settings
	 */
	public function read()
	{
		$values = array();
		$result = $this->db->sql_query('SELECT config_name, config_value FROM ' . $this->config_table . '
			WHERE ' . $this->db->sql_in_set('config_name', self::NAMES));
		while ($row = $this->db->sql_fetchrow($result))
		{
			$values[$row['config_name']] = $row['config_value'];
		}
		$this->db->sql_freeresult($result);
		return new settings(new \phpbb\config\config($values), $this->config_text);
	}
}
