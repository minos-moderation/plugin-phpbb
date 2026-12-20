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
 * The two durable queues of the plugins' shared rules R1-R7: wrong-verdict reports
 * (`minos_reports`) and withdrawals of consent (`minos_withdrawals`).
 *
 * A report is queued once per moderator's decision, in the transaction that records the
 * decision (R5), and is sent by the cron task: `queued` -> `sending` (the request is in
 * flight) -> `sent` (the gateway's `200`, final) or `refused` (a configuration error, never
 * resent). A report that waits holds the text that was assessed only if the consent was on
 * when it was queued; the consent is read again when it is sent (R3). A report is forgotten
 * 30 days after it was queued, whatever its state (A8).
 *
 * A withdrawal is `queued` until the gateway's `200` (`done`); nothing but that ends it (R6).
 * Neither queue is ever emptied by a switch, a restart or a failing row.
 */
class report_store
{
	const QUEUED = 'queued';
	const SENDING = 'sending';
	const SENT = 'sent';
	const REFUSED = 'refused';
	const DONE = 'done';

	/** `scope` of a withdrawal of every report (`wszystkie: true`). */
	const ALL = 'all';

	/** `scope` of a withdrawal of one report (`id`). */
	const ONE = 'id';

	/** Seconds after which a report left `sending` is taken as lost with its request. */
	const STALE_S = 120;

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var string */
	protected $reports;

	/** @var string */
	protected $withdrawals;

	/**
	 * @param \phpbb\db\driver\driver_interface $db          The database.
	 * @param string                            $reports     The reports table's full name.
	 * @param string                            $withdrawals The withdrawals table's full name.
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, $reports, $withdrawals)
	{
		$this->db = $db;
		$this->reports = $reports;
		$this->withdrawals = $withdrawals;
	}

	/**
	 * Queues one report.
	 *
	 * @param array<string,mixed> $report post_id, item_id, wersja ('' for none), from_label,
	 *     from_category ('' for none), to_label, profile, assessed_text ('' for none),
	 *     text_md5.
	 * @param int                 $now    Unix seconds.
	 * @return void
	 */
	public function queue_report(array $report, $now)
	{
		$this->db->sql_query('INSERT INTO ' . $this->reports . ' ' . $this->db->sql_build_array('INSERT', array(
			'post_id'       => (int) $report['post_id'],
			'item_id'       => (string) $report['item_id'],
			'wersja'        => (string) $report['wersja'],
			'from_label'    => (string) $report['from_label'],
			'from_category' => (string) $report['from_category'],
			'to_label'      => (string) $report['to_label'],
			'profile'       => (string) $report['profile'],
			'assessed_text' => (string) $report['assessed_text'],
			'text_md5'      => (string) $report['text_md5'],
			'text_sent'     => 0,
			'status'        => self::QUEUED,
			'outcome'       => '',
			'error_code'    => '',
			'attempts'      => 0,
			'created_at'    => (int) $now,
			'started_at'    => 0,
			'retry_at'      => (int) $now,
			'handled_at'    => 0,
		)));
	}

	/**
	 * Reports to send now: queued and due, or left `sending` by a request that never came
	 * back (the same report is sent again: counted twice is the safer error, R4).
	 *
	 * @param int $now   Unix seconds.
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>> Keyed by report id.
	 */
	public function due_reports($now, $limit)
	{
		return $this->select($this->reports, "(status = '" . self::QUEUED . "' AND retry_at <= " . (int) $now . ")
			OR (status = '" . self::SENDING . "' AND started_at <= " . ((int) $now - self::STALE_S) . ')', 'report_id', 'report_id', $limit);
	}

	/**
	 * One report.
	 *
	 * @param int $id The report.
	 * @return array<string,mixed>|null
	 */
	public function report($id)
	{
		$rows = $this->select($this->reports, 'report_id = ' . (int) $id, 'report_id', 'report_id', 1);
		return $rows ? reset($rows) : null;
	}

	/**
	 * Every report of an item id, newest last (for tests and the ACP's counts).
	 *
	 * @param string $item_id The item id.
	 * @return array<int,array<string,mixed>>
	 */
	public function reports_of($item_id)
	{
		return $this->select($this->reports, "item_id = '" . $this->db->sql_escape((string) $item_id) . "'", 'report_id', 'report_id', 1000);
	}

	/**
	 * A report goes out: the moment is kept, and whether its request carries the text.
	 *
	 * @param int  $id        The report.
	 * @param int  $now       Unix seconds.
	 * @param bool $with_text Whether `tekst` is in the request.
	 * @return void
	 */
	public function mark_sending($id, $now, $with_text)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET status = '" . self::SENDING . "', started_at = " . (int) $now . ',
			text_sent = ' . ($with_text ? 1 : 0) . ', attempts = attempts + 1 WHERE report_id = ' . (int) $id);
	}

	/**
	 * A report the gateway did not count: the same report, later.
	 *
	 * @param int    $id         The report.
	 * @param int    $retry_at   Unix seconds.
	 * @param string $error_code Why (a label, never content).
	 * @return void
	 */
	public function mark_retry($id, $retry_at, $error_code)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET status = '" . self::QUEUED . "', retry_at = " . (int) $retry_at . ",
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "' WHERE report_id = " . (int) $id);
	}

	/**
	 * A report the gateway counted (`200`): final. The text it held goes.
	 *
	 * @param int    $id      The report.
	 * @param string $outcome The `przekazanie` the answer carried.
	 * @param int    $now     Unix seconds.
	 * @return void
	 */
	public function finish_report($id, $outcome, $now)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET status = '" . self::SENT . "', assessed_text = '',
			outcome = '" . $this->db->sql_escape(self::code($outcome)) . "', error_code = '', handled_at = " . (int) $now . '
			WHERE report_id = ' . (int) $id);
	}

	/**
	 * A report the gateway refused as a wrong request: never sent again. The text goes.
	 *
	 * @param int    $id         The report.
	 * @param string $error_code The refusal's code.
	 * @param int    $now        Unix seconds.
	 * @return void
	 */
	public function refuse_report($id, $error_code, $now)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET status = '" . self::REFUSED . "', assessed_text = '',
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "', handled_at = " . (int) $now . '
			WHERE report_id = ' . (int) $id);
	}

	/**
	 * Takes the stored text out of a report that waits (the consent is off now, or the text
	 * is not the one assessed).
	 *
	 * @param int $id The report.
	 * @return void
	 */
	public function clear_text($id)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET assessed_text = '' WHERE report_id = " . (int) $id);
	}

	/**
	 * Queues a withdrawal and deletes the text every report it covers still holds (R6).
	 *
	 * @param string $scope   {@see ALL} or {@see ONE}.
	 * @param string $item_id The item id for {@see ONE}.
	 * @param int    $now     Unix seconds.
	 * @return void
	 */
	public function queue_withdrawal($scope, $item_id, $now)
	{
		$this->db->sql_query('INSERT INTO ' . $this->withdrawals . ' ' . $this->db->sql_build_array('INSERT', array(
			'scope'      => ($scope === self::ONE) ? self::ONE : self::ALL,
			'item_id'    => ($scope === self::ONE) ? (string) $item_id : '',
			'status'     => self::QUEUED,
			'error_code' => '',
			'attempts'   => 0,
			'created_at' => (int) $now,
			'retry_at'   => (int) $now,
			'handled_at' => 0,
		)));
		$this->db->sql_query('UPDATE ' . $this->reports . " SET assessed_text = ''
			WHERE assessed_text <> ''" . (($scope === self::ONE) ? " AND item_id = '" . $this->db->sql_escape((string) $item_id) . "'" : ''));
	}

	/**
	 * Withdrawals to send now.
	 *
	 * @param int $now   Unix seconds.
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>> Keyed by withdrawal id.
	 */
	public function due_withdrawals($now, $limit)
	{
		return $this->select($this->withdrawals, "status = '" . self::QUEUED . "' AND retry_at <= " . (int) $now, 'withdrawal_id', 'withdrawal_id', $limit);
	}

	/**
	 * Every withdrawal still to be confirmed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function open_withdrawals()
	{
		return $this->select($this->withdrawals, "status = '" . self::QUEUED . "'", 'withdrawal_id', 'withdrawal_id', 1000);
	}

	/**
	 * A withdrawal the gateway did not confirm: the same withdrawal, later.
	 *
	 * @param int    $id         The withdrawal.
	 * @param int    $retry_at   Unix seconds.
	 * @param string $error_code Why (a label, never content).
	 * @return void
	 */
	public function mark_withdrawal_retry($id, $retry_at, $error_code)
	{
		$this->db->sql_query('UPDATE ' . $this->withdrawals . ' SET attempts = attempts + 1, retry_at = ' . (int) $retry_at . ",
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "' WHERE withdrawal_id = " . (int) $id);
	}

	/**
	 * A withdrawal the gateway confirmed (`200`): final, whether or not it found anything.
	 *
	 * @param int $id  The withdrawal.
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function finish_withdrawal($id, $now)
	{
		$this->db->sql_query('UPDATE ' . $this->withdrawals . " SET status = '" . self::DONE . "', error_code = '', handled_at = " . (int) $now . '
			WHERE withdrawal_id = ' . (int) $id);
	}

	/**
	 * Whether a report that carries its text is in flight (its request may still arrive at the
	 * gateway): a withdrawal waits for it (R6).
	 *
	 * @param int $now Unix seconds.
	 * @return bool
	 */
	public function text_in_flight($now)
	{
		return $this->count($this->reports, "status = '" . self::SENDING . "' AND text_sent = 1 AND started_at > " . ((int) $now - self::STALE_S)) > 0;
	}

	/**
	 * Whether a withdrawal that covers an item id was queued at or after a moment: a report
	 * whose request left at that moment may have reached the review after it.
	 *
	 * @param string $item_id The item id.
	 * @param int    $since   Unix seconds.
	 * @return bool
	 */
	public function withdrawn_since($item_id, $since)
	{
		return $this->count($this->withdrawals, "(scope = '" . self::ALL . "' OR item_id = '" . $this->db->sql_escape((string) $item_id) . "')
			AND created_at >= " . (int) $since) > 0;
	}

	/**
	 * How many reports wait to be sent, and how many withdrawals to be confirmed.
	 *
	 * @return array{reports:int,withdrawals:int}
	 */
	public function waiting()
	{
		return array(
			'reports'     => $this->count($this->reports, "status IN ('" . self::QUEUED . "', '" . self::SENDING . "')"),
			'withdrawals' => $this->count($this->withdrawals, "status = '" . self::QUEUED . "'"),
		);
	}

	/**
	 * Forgets what is old (A8): every report queued before a moment - one that still holds a
	 * text included, sent or not - and the withdrawals that were confirmed before it. A
	 * withdrawal that is not confirmed yet is never forgotten.
	 *
	 * @param int $cutoff Unix seconds.
	 * @return int Rows deleted.
	 */
	public function prune($cutoff)
	{
		$this->db->sql_query('DELETE FROM ' . $this->reports . ' WHERE created_at < ' . (int) $cutoff);
		$deleted = (int) $this->db->sql_affectedrows();
		$this->db->sql_query('DELETE FROM ' . $this->withdrawals . " WHERE status = '" . self::DONE . "' AND handled_at < " . (int) $cutoff);
		return $deleted + (int) $this->db->sql_affectedrows();
	}

	/**
	 * Rows of a table.
	 *
	 * @param string $table    The table.
	 * @param string $where    The condition (already escaped).
	 * @param string $order_by The order.
	 * @param string $key      The column the result is keyed by.
	 * @param int    $limit    At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	protected function select($table, $where, $order_by, $key, $limit)
	{
		$rows = array();
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $table . ' WHERE ' . $where . ' ORDER BY ' . $order_by, (int) $limit);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$rows[(int) $row[$key]] = $row;
		}
		$this->db->sql_freeresult($result);
		return $rows;
	}

	/**
	 * @param string $table The table.
	 * @param string $where The condition.
	 * @return int
	 */
	protected function count($table, $where)
	{
		$result = $this->db->sql_query('SELECT COUNT(*) AS total FROM ' . $table . ' WHERE ' . $where);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? (int) $row['total'] : 0;
	}

	/**
	 * A label that is safe to store and show.
	 *
	 * @param string $code The label.
	 * @return string The label, or '' for anything else.
	 */
	protected static function code($code)
	{
		return preg_match('/^[a-z0-9_]{1,40}$/', (string) $code) ? (string) $code : '';
	}
}
