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

use minos\moderation\service\report_sender;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;

/**
 * The record that a text left the forum under a key (`minos_relayed`), which outlives the report
 * that carried it: only a confirmed withdrawal of everything for the key ends it (the plugins'
 * shared rules R6, R7). And the mark that the extension is being disabled ({@see settings::LEAVING}).
 *
 * An installation of version 0.2.0 kept that on its reports only: the record is filled from them,
 * and from the withdrawals still open, once.
 */
class relayed_texts extends \phpbb\db\migration\migration
{
	/** The longest a cron run lasts, in seconds: phpBB gives its lock to another one after an hour. */
	const RUN_S = 3600;

	/**
	 * {@inheritdoc}
	 */
	public function effectively_installed()
	{
		return $this->db_tools->sql_table_exists($this->table_prefix . 'minos_relayed') && isset($this->config[settings::LEAVING]);
	}

	/**
	 * {@inheritdoc}
	 */
	public static function depends_on()
	{
		return array('\minos\moderation\migrations\report_queue');
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_schema()
	{
		return array(
			'add_tables' => array(
				$this->table_prefix . 'minos_relayed' => array(
					'COLUMNS' => array(
						'relay_id'   => array('UINT', null, 'auto_increment'),
						'key_fp'     => array('VCHAR:64', ''),
						'report_id'  => array('UINT', 0),
						'relayed_at' => array('TIMESTAMP', 0),
					),
					'PRIMARY_KEY' => 'relay_id',
					'KEYS'        => array(
						'key_fp'    => array('INDEX', array('key_fp')),
						'report_id' => array('INDEX', array('report_id')),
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
			'drop_tables' => array(
				$this->table_prefix . 'minos_relayed',
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_data()
	{
		return array(
			array('custom', array(array($this, 'record_earlier_texts'))),
			array('config.add', array(settings::LEAVING, 0, true)),
		);
	}

	/**
	 * Records the keys texts left under before this version. A key that has a record is left as
	 * it is, so running this again changes nothing.
	 *
	 * - A report that carried a text counts, unless its one request was refused by the gateway
	 *   itself, or its text was not taken: version 0.2.0 counted those too, and the key could not
	 *   be changed.
	 * - Nothing counts that a withdrawal of everything, confirmed for the key, came after. Version
	 *   0.2.0 dated a text by the beginning of its cron run, not by the moment it left, which may
	 *   be after a withdrawal queued during that run: only one queued a whole run later covers it.
	 *   A text counted (`sent`) at its first request is the exception, 0.2.0 withdrew it by itself
	 *   when a withdrawal had come first. One too many is asked for rather than one too few.
	 * - A withdrawal still open counts by itself: the report it is about may be forgotten already.
	 *
	 * @return void
	 */
	public function record_earlier_texts()
	{
		$reports = $this->table_prefix . 'minos_reports';
		$withdrawals = $this->table_prefix . 'minos_withdrawals';
		$relayed = $this->table_prefix . 'minos_relayed';

		$confirmed = $this->times('SELECT key_fp, MAX(created_at) AS at FROM ' . $withdrawals . "
			WHERE scope = '" . report_store::ALL . "' AND status = '" . report_store::DONE . "' GROUP BY key_fp");
		$found = array();
		$result = $this->db->sql_query('SELECT key_fp, text_at, status, outcome, error_code, attempts FROM ' . $reports . "
			WHERE key_fp <> '' AND text_at > 0");
		while ($row = $this->db->sql_fetchrow($result))
		{
			$fp = (string) $row['key_fp'];
			$code = (string) $row['error_code'];
			$refused = $row['status'] === report_store::REFUSED && $code !== 'redirect' && strncmp($code, 'http_', 5) !== 0;
			if ((int) $row['attempts'] === 1 && ($refused || in_array($row['outcome'], report_sender::NOT_RELAYED, true)))
			{
				continue;
			}
			$first = (int) $row['attempts'] === 1 && $row['status'] === report_store::SENT;
			if (!isset($confirmed[$fp]) || (int) $row['text_at'] + ($first ? 0 : self::RUN_S) > $confirmed[$fp])
			{
				$found[$fp] = max(isset($found[$fp]) ? $found[$fp] : 0, (int) $row['text_at']);
			}
		}
		$this->db->sql_freeresult($result);
		$open = $this->times('SELECT key_fp, MIN(created_at) AS at FROM ' . $withdrawals . "
			WHERE status = '" . report_store::QUEUED . "' AND key_fp <> '' GROUP BY key_fp");
		foreach ($open as $fp => $at)
		{
			$found[$fp] = max(isset($found[$fp]) ? $found[$fp] : 0, $at);
		}

		$known = $this->times('SELECT key_fp, MAX(relayed_at) AS at FROM ' . $relayed . ' GROUP BY key_fp');
		foreach (array_diff_key($found, $known) as $fp => $at)
		{
			$this->db->sql_query('INSERT INTO ' . $relayed . ' ' . $this->db->sql_build_array('INSERT', array(
				'key_fp'     => (string) $fp,
				'report_id'  => 0,
				'relayed_at' => (int) $at,
			)));
		}
	}

	/**
	 * @param string $sql A query of `key_fp` and `at`.
	 * @return array<string,int>
	 */
	protected function times($sql)
	{
		$times = array();
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$times[(string) $row['key_fp']] = (int) $row['at'];
		}
		$this->db->sql_freeresult($result);
		return $times;
	}
}
