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

use minos\moderation\service\settings;

/**
 * When the key of an open withdrawal was found not to be the forum's any more (`key_gone_at`, 0
 * while it is): such a withdrawal ends 30 days later (the plugins' shared rule R6). And the mark
 * that one ended unconfirmed, for the ACP. A withdrawal that waits for an earlier key already is
 * dated by the first cron run after the update. Times, never content.
 */
class replaced_keys extends \phpbb\db\migration\migration
{
	/**
	 * {@inheritdoc}
	 */
	public function effectively_installed()
	{
		return $this->db_tools->sql_column_exists($this->table_prefix . 'minos_withdrawals', 'key_gone_at') && isset($this->config[settings::WITHDRAWAL_ENDED]);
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
		);
	}
}
