<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\migrations;

use minos\moderation\service\report_store;
use minos\moderation\service\settings;

/**
 * When the key of an open withdrawal was found not to be the forum's any more (`key_gone_at`, 0
 * while it is): such a withdrawal ends 30 days later (the plugins' shared rule R6). And the mark
 * that one ended unconfirmed, for the ACP. A withdrawal that waits for an earlier key already is
 * dated by the first cron run after the update. And when the gateway first said that it does not
 * know the forum's key (`settings::KEY_REFUSED`). Times and a fingerprint, never content.
 */
class replaced_keys extends \phpbb\db\migration\migration
{
	/**
	 * {@inheritdoc}
	 */
	public function effectively_installed()
	{
		return $this->db_tools->sql_column_exists($this->table_prefix . 'minos_withdrawals', 'key_gone_at')
			&& isset($this->config[settings::WITHDRAWAL_ENDED]) && isset($this->config[settings::KEY_REFUSED]);
	}

	/**
	 * {@inheritdoc}
	 */
	public static function depends_on()
	{
		return array('\minos\moderation\migrations\relayed_texts');
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_schema()
	{
		return array(
			'add_columns' => array(
				$this->table_prefix . 'minos_withdrawals' => array(
					'key_gone_at' => array('TIMESTAMP', 0),
				),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function revert_schema()
	{
		return array(
			'drop_columns' => array(
				$this->table_prefix . 'minos_withdrawals' => array('key_gone_at'),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_data()
	{
		return array(
			array('config.add', array(settings::WITHDRAWAL_ENDED, 0, true)),
			array('config.add', array(settings::KEY_REFUSED, '', true)),
			array('custom', array(array($this, 'carry_refusal'))),
		);
	}

	/**
	 * Carries over the refusal the forum's key has when the update comes: a withdrawal of
	 * everything answered last that the gateway does not know it. Running this again changes
	 * nothing.
	 *
	 * @return void
	 */
	public function carry_refusal()
	{
		if ((string) $this->config[settings::KEY_REFUSED] !== '')
		{
			return;
		}
		$key = $this->value('SELECT config_value AS found FROM ' . $this->table_prefix . "config_text WHERE config_name = '" . settings::API_KEY . "'");
		if ($key === '')
		{
			return;
		}
		$fingerprint = hash('sha256', $key);
		$at = (int) $this->value('SELECT MIN(refused_at) AS found FROM ' . $this->table_prefix . "minos_withdrawals
			WHERE scope = '" . report_store::ALL . "' AND status = '" . report_store::QUEUED . "' AND key_fp = '" . $fingerprint . "'
				AND http_status = 401 AND error_code = '" . report_store::REVOKED . "' AND refused_at > 0");
		if ($at > 0)
		{
			$this->config->set(settings::KEY_REFUSED, $fingerprint . ' ' . $at, false);
		}
	}

	/**
	 * @param string $sql A query of one value, `found`.
	 * @return string '' for none.
	 */
	protected function value($sql)
	{
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? (string) $row['found'] : '';
	}
}
