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
 * Wrong-verdict reports and the withdrawal of consent (the plugins' shared rules R1-R7 of
 * client-php's `docs/plugin-behaviour.md`): what the extension must keep of a verdict to
 * report it later (the verdict's `wersja`, the profile it was assessed on, the label a
 * moderator last decided), the durable queue of reports (`minos_reports`) and the durable
 * queue of withdrawals (`minos_withdrawals`), and the consent setting - OFF, and left off by
 * an upgrade: only a person switches it on.
 */
class report_queue extends \phpbb\db\migration\migration
{
	/**
	 * {@inheritdoc}
	 */
	public function effectively_installed()
	{
		return $this->db_tools->sql_table_exists($this->table_prefix . 'minos_reports');
	}

	/**
	 * {@inheritdoc}
	 */
	public static function depends_on()
	{
		return array('\minos\moderation\migrations\support_signal');
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_schema()
	{
		return array(
			'add_columns' => array(
				$this->table_prefix . 'minos_pending' => array(
					'wersja'       => array('VCHAR:16', ''),
					'sent_profile' => array('VCHAR:40', ''),
					'decided'      => array('VCHAR:16', ''),
				),
			),
			'add_tables' => array(
				$this->table_prefix . 'minos_reports' => array(
					'COLUMNS' => array(
						'report_id'     => array('UINT', null, 'auto_increment'),
						'post_id'       => array('ULINT', 0),
						'item_id'       => array('VCHAR:64', ''),
						'wersja'        => array('VCHAR:16', ''),
						'from_label'    => array('VCHAR:16', ''),
						'from_category' => array('VCHAR:40', ''),
						'to_label'      => array('VCHAR:16', ''),
						'profile'       => array('VCHAR:40', ''),
						'assessed_text' => array('MTEXT_UNI', ''),
						'text_md5'      => array('VCHAR:32', ''),
						'text_sent'     => array('BOOL', 0),
						'key_fp'        => array('VCHAR:64', ''),
						'text_at'       => array('TIMESTAMP', 0),
						'status'        => array('VCHAR:12', ''),
						'outcome'       => array('VCHAR:16', ''),
						'error_code'    => array('VCHAR:40', ''),
						'attempts'      => array('USINT', 0),
						'created_at'    => array('TIMESTAMP', 0),
						'started_at'    => array('TIMESTAMP', 0),
						'retry_at'      => array('TIMESTAMP', 0),
						'handled_at'    => array('TIMESTAMP', 0),
					),
					'PRIMARY_KEY' => 'report_id',
					'KEYS'        => array(
						'status_retry' => array('INDEX', array('status', 'retry_at')),
						'created_at'   => array('INDEX', array('created_at')),
					),
				),
				$this->table_prefix . 'minos_withdrawals' => array(
					'COLUMNS' => array(
						'withdrawal_id' => array('UINT', null, 'auto_increment'),
						'scope'         => array('VCHAR:8', ''),
						'item_id'       => array('VCHAR:64', ''),
						'key_fp'        => array('VCHAR:64', ''),
						'status'        => array('VCHAR:12', ''),
						'error_code'    => array('VCHAR:40', ''),
						'http_status'   => array('USINT', 0),
						'refused_at'    => array('TIMESTAMP', 0),
						'had_text'      => array('BOOL', 1),
						'attempts'      => array('USINT', 0),
						'created_at'    => array('TIMESTAMP', 0),
						'retry_at'      => array('TIMESTAMP', 0),
						'handled_at'    => array('TIMESTAMP', 0),
					),
					'PRIMARY_KEY' => 'withdrawal_id',
					'KEYS'        => array(
						'status_retry' => array('INDEX', array('status', 'retry_at')),
					),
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
				$this->table_prefix . 'minos_pending' => array('wersja', 'sent_profile', 'decided'),
			),
			'drop_tables' => array(
				$this->table_prefix . 'minos_reports',
				$this->table_prefix . 'minos_withdrawals',
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_data()
	{
		return array(
			// Off, on a fresh install and on an upgrade alike (shared rule R3).
			array('config.add', array(settings::CONSENT, 0)),
			// When the review last refused a consented text for good (0 for never).
			array('config.add', array(settings::TEXT_LOST, 0, true)),
		);
	}
}
