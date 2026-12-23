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
 * (`minos_reports`) and withdrawals of consent (`minos_withdrawals`); and the record that a
 * text left the forum under a key (`minos_relayed`), kept until a withdrawal of everything is
 * confirmed for that key, whatever becomes of the report.
 *
 * A report is queued once per moderator's decision, in the transaction that records the
 * decision (R5), and is sent by the cron task: `queued` -> `sending` (the request is in
 * flight) -> `sent` (the gateway's `200`, final) or `refused` (a configuration error, never
 * resent). A report that waits holds the text that was assessed only if the consent was on
 * when it was queued; the consent is read again when it is sent (R3). A report is forgotten
 * 30 days after it was queued, whatever its state (A8).
 *
 * A withdrawal is `queued` until the gateway's `200` (`done`); without one it ends only when it
 * covers nothing, or 30 days after its key was lost ({@see END_S}, R6).
 * Neither queue is ever emptied by a switch, a restart or a failing row.
 *
 * Another process may change every row while this one waits for the gateway, so nothing is
 * written back from a copy: a run takes a row with one conditional `UPDATE` (a claim) and
 * records the answer with another, on the row as it is then, if it is still there.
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

	/** The gateway's code for a key it does not know (`401`). */
	const REVOKED = 'brak_klucza';

	/**
	 * Seconds after which a withdrawal nobody can confirm ends unconfirmed (R6): from the first
	 * time the gateway did not know its key, or from the moment the key was found replaced.
	 */
	const END_S = 2592000;

	/** The label of a withdrawal confirmed while a text was on its way: it is asked for again. */
	const ERROR_IN_FLIGHT = 'tekst_w_drodze';

	/** Seconds after which a report left `sending` is taken as lost with its request. */
	const STALE_S = 120;

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var string */
	protected $reports;

	/** @var string */
	protected $withdrawals;

	/** @var string */
	protected $relayed;

	/**
	 * @param \phpbb\db\driver\driver_interface $db          The database.
	 * @param string                            $reports     The reports table's full name.
	 * @param string                            $withdrawals The withdrawals table's full name.
	 * @param string                            $relayed     The relayed texts table's full name;
	 *     '' where it does not exist (the tables of version 0.2.0, read by `ext` when the files
	 *     were replaced before the extension was disabled): nothing is on record then.
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, $reports, $withdrawals, $relayed)
	{
		$this->db = $db;
		$this->reports = $reports;
		$this->withdrawals = $withdrawals;
		$this->relayed = $relayed;
	}

	/**
	 * Whether the tables are still there: "Delete data" may drop them while another process
	 * waits for the gateway.
	 *
	 * @return bool
	 */
	public function exists()
	{
		// phpBB ends the request on an SQL error unless it is asked to return it.
		$this->db->sql_return_on_error(true);
		$found = true;
		foreach (array($this->reports, $this->withdrawals, $this->relayed) as $table)
		{
			$result = $this->db->sql_query_limit('SELECT key_fp FROM ' . $table, 1);
			$found = $found && $result !== false;
			if ($result !== false)
			{
				$this->db->sql_freeresult($result);
			}
		}
		$this->db->sql_return_on_error(false);
		return $found;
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
		return $this->select($this->reports, self::report_is_due($now), 'report_id', 'report_id', $limit);
	}

	/**
	 * The condition of a report to send now.
	 *
	 * @param int $now Unix seconds.
	 * @return string
	 */
	protected static function report_is_due($now)
	{
		return "((status = '" . self::QUEUED . "' AND retry_at <= " . (int) $now . ")
			OR (status = '" . self::SENDING . "' AND started_at <= " . ((int) $now - self::STALE_S) . '))';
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
	 * Takes a due report for one request and marks it as on its way, and whether it holds a
	 * text - before the consent is read, so that a withdrawal queued from here on waits for this
	 * request (R6). Of two runs that read the same row, one takes it.
	 *
	 * @param int $id  The report.
	 * @param int $now Unix seconds: the claim's moment, which every later write names.
	 * @return bool True for the one caller that took it; false too when the row is gone.
	 */
	public function claim_report($id, $now)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET status = '" . self::SENDING . "', started_at = " . (int) $now . ",
			text_sent = CASE WHEN assessed_text <> '' THEN 1 ELSE 0 END, attempts = attempts + 1
			WHERE report_id = " . (int) $id . ' AND ' . self::report_is_due($now));
		return (int) $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Gives a claimed report back unsent: it waits as it did.
	 *
	 * @param int $id      The report.
	 * @param int $started The claim's moment.
	 * @return void
	 */
	public function release_report($id, $started)
	{
		$this->update_claimed($id, $started, "status = '" . self::QUEUED . "', text_sent = 0, attempts = attempts - 1");
	}

	/**
	 * Changes a report while the claim made at a moment still holds it: never a row that was
	 * deleted, or taken by another run, meanwhile.
	 *
	 * @param int    $id      The report.
	 * @param int    $started The claim's moment.
	 * @param string $set     The assignments (already escaped).
	 * @return void
	 */
	protected function update_claimed($id, $started, $set)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . ' SET ' . $set . ' WHERE report_id = ' . (int) $id . "
			AND status = '" . self::SENDING . "' AND started_at = " . (int) $started);
	}

	/**
	 * A report the gateway did not count: the same report, later.
	 *
	 * @param int    $id         The report.
	 * @param int    $started    The claim's moment.
	 * @param int    $retry_at   Unix seconds.
	 * @param string $error_code Why (a label, never content).
	 * @return void
	 */
	public function mark_retry($id, $started, $retry_at, $error_code)
	{
		$this->update_claimed($id, $started, "status = '" . self::QUEUED . "', retry_at = " . (int) $retry_at . ",
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "'");
	}

	/**
	 * A report the gateway counted (`200`): final. The text it held goes.
	 *
	 * @param int    $id      The report.
	 * @param int    $started The claim's moment.
	 * @param string $outcome The `przekazanie` the answer carried.
	 * @param int    $now     Unix seconds.
	 * @return void
	 */
	public function finish_report($id, $started, $outcome, $now)
	{
		$this->update_claimed($id, $started, "status = '" . self::SENT . "', assessed_text = '',
			outcome = '" . $this->db->sql_escape(self::code($outcome)) . "', error_code = '', handled_at = " . (int) $now);
	}

	/**
	 * A report the gateway refused as a wrong request: never sent again. The text goes.
	 *
	 * @param int    $id         The report.
	 * @param int    $started    The claim's moment.
	 * @param string $error_code The refusal's code.
	 * @param int    $now        Unix seconds.
	 * @return void
	 */
	public function refuse_report($id, $started, $error_code, $now)
	{
		$this->update_claimed($id, $started, "status = '" . self::REFUSED . "', assessed_text = '',
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "', handled_at = " . (int) $now);
	}

	/**
	 * Takes the stored text out of a claimed report (the consent is off now, or the text is not
	 * the one assessed): it goes without it.
	 *
	 * @param int $id      The report.
	 * @param int $started The claim's moment.
	 * @return void
	 */
	public function clear_text($id, $started)
	{
		$this->update_claimed($id, $started, "assessed_text = '', text_sent = 0");
	}

	/**
	 * Records that a claimed report's text leaves the forum under a key - before it does: with
	 * no answer, or a process that dies, the text counts as relayed and has to be withdrawn.
	 *
	 * @param int    $id      The report.
	 * @param int    $started The claim's moment.
	 * @param string $key_fp  The fingerprint of the key it goes under: only that key can withdraw
	 *     it.
	 * @return void
	 */
	public function mark_relayed($id, $started, $key_fp)
	{
		$fp = self::fingerprint($key_fp);
		if ($fp === '' || $this->relayed === '')
		{
			return;
		}
		$this->db->sql_query('INSERT INTO ' . $this->relayed . ' ' . $this->db->sql_build_array('INSERT', array(
			'key_fp'     => $fp,
			'report_id'  => (int) $id,
			'relayed_at' => (int) $started,
		)));
		$this->update_claimed($id, $started, "key_fp = '" . $fp . "', text_at = " . (int) $started);
	}

	/**
	 * Takes {@see mark_relayed} back: the gateway's answer says that this request's text did not
	 * reach the review. What an earlier request left there stays on record.
	 *
	 * @param array<string,mixed> $report  The report as it was claimed.
	 * @param int                 $started The claim's moment.
	 * @return void
	 */
	public function unmark_relayed(array $report, $started)
	{
		$id = (int) $report['report_id'];
		$this->db->sql_query('DELETE FROM ' . $this->relayed . ' WHERE report_id = ' . $id . ' AND relayed_at = ' . (int) $started);
		$this->update_claimed($id, $started, "key_fp = '" . self::fingerprint($report['key_fp']) . "', text_at = " . (int) $report['text_at']);
	}

	/**
	 * Keeps one record of a key's texts, the newest: the older ones say nothing it does not.
	 * Called once that one's text may be at the review.
	 *
	 * @param int    $id      The report.
	 * @param int    $started The claim's moment.
	 * @param string $key_fp  The key's fingerprint.
	 * @return void
	 */
	public function merge_relayed($id, $started, $key_fp)
	{
		$own = $this->maximum($this->relayed, 'relay_id', 'report_id = ' . (int) $id . ' AND relayed_at = ' . (int) $started);
		$this->db->sql_query('DELETE FROM ' . $this->relayed . " WHERE key_fp = '" . self::fingerprint($key_fp) . "' AND relay_id < " . $own);
	}

	/**
	 * Every key a text left under, with no withdrawal of everything confirmed for it since.
	 *
	 * @return array<string,int> The key's fingerprint => when a text last left.
	 */
	public function relayed()
	{
		$keys = array();
		if ($this->relayed === '')
		{
			return $keys;
		}
		$result = $this->db->sql_query('SELECT key_fp, MAX(relayed_at) AS last_at FROM ' . $this->relayed . ' GROUP BY key_fp');
		while ($row = $this->db->sql_fetchrow($result))
		{
			$keys[(string) $row['key_fp']] = (int) $row['last_at'];
		}
		$this->db->sql_freeresult($result);
		return $keys;
	}

	/**
	 * Takes the consent back for everything: queues a withdrawal of everything for the current
	 * key, and for every other key a text left under that has none open, and deletes the texts
	 * the waiting reports hold.
	 *
	 * @param string $key_fp The current key's fingerprint.
	 * @param int    $now    Unix seconds.
	 * @return void
	 */
	public function withdraw_everything($key_fp, $now)
	{
		$this->db->sql_transaction('begin');
		try
		{
			$this->queue_withdrawal(self::ALL, '', $now, $key_fp);
			$this->withdraw_relayed($now);
			$this->db->sql_transaction('commit');
		}
		catch (\Throwable $e)
		{
			$this->db->sql_transaction('rollback');
			throw $e;
		}
	}

	/**
	 * While the consent is off: no waiting report holds a text, and every key a text left under
	 * has a withdrawal of everything on its way - also when the consent went off without the
	 * settings page (a value changed or restored in the database, phpBB's `config:set`).
	 *
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function withdraw_relayed($now)
	{
		$this->db->sql_query('UPDATE ' . $this->reports . " SET assessed_text = '' WHERE assessed_text <> ''");
		$this->queue_for_keys($this->relayed(), $now);
	}

	/**
	 * While the consent is on: a key that is not the forum's any more (another one replaced it, or
	 * it was cleared) has left, so what it relayed is withdrawn under it too. The consent stands,
	 * so the texts that wait stay.
	 *
	 * @param string $key_fp The current key's fingerprint, '' for none.
	 * @param int    $now    Unix seconds.
	 * @return void
	 */
	public function withdraw_replaced($key_fp, $now)
	{
		$this->queue_for_keys(array_diff_key($this->relayed(), array(self::fingerprint($key_fp) => 0)), $now);
	}

	/**
	 * Queues a withdrawal of everything for each key that has none open.
	 *
	 * @param array<string,int> $keys Keyed by the key's fingerprint.
	 * @param int               $now  Unix seconds.
	 * @return void
	 */
	protected function queue_for_keys(array $keys, $now)
	{
		foreach ($keys ? $this->open_withdrawals() : array() as $row)
		{
			if ($row['scope'] === self::ALL)
			{
				unset($keys[(string) $row['key_fp']]);
			}
		}
		foreach (array_keys($keys) as $fp)
		{
			$this->insert_withdrawal(self::ALL, '', $now, (string) $fp);
		}
	}

	/**
	 * Queues a withdrawal and deletes the text every report it covers still holds (R6).
	 *
	 * @param string $scope   {@see ALL} or {@see ONE}.
	 * @param string $item_id The item id for {@see ONE}.
	 * @param int    $now     Unix seconds.
	 * @param string $key_fp  The fingerprint of the key it is for: a key withdraws only its own
	 *     reports, so it is sent under that key alone ('' for any).
	 * @return void
	 */
	public function queue_withdrawal($scope, $item_id, $now, $key_fp = '')
	{
		// One transaction: the withdrawal is queued together with the deletion of the waiting
		// texts, or neither.
		$this->db->sql_transaction('begin');
		try
		{
			$this->insert_withdrawal($scope, $item_id, $now, $key_fp);
			$this->db->sql_query('UPDATE ' . $this->reports . " SET assessed_text = ''
				WHERE assessed_text <> ''" . (($scope === self::ONE) ? " AND item_id = '" . $this->db->sql_escape((string) $item_id) . "'" : ''));
			$this->db->sql_transaction('commit');
		}
		catch (\Throwable $e)
		{
			$this->db->sql_transaction('rollback');
			throw $e;
		}
	}

	/**
	 * @param string $scope   {@see ALL} or {@see ONE}.
	 * @param string $item_id The item id for {@see ONE}.
	 * @param int    $now     Unix seconds.
	 * @param string $key_fp  The key's fingerprint.
	 * @return void
	 */
	protected function insert_withdrawal($scope, $item_id, $now, $key_fp)
	{
		$this->db->sql_query('INSERT INTO ' . $this->withdrawals . ' ' . $this->db->sql_build_array('INSERT', array(
			'scope'      => ($scope === self::ONE) ? self::ONE : self::ALL,
			'item_id'    => ($scope === self::ONE) ? (string) $item_id : '',
			'key_fp'     => self::fingerprint($key_fp),
			'status'     => self::QUEUED,
			'error_code' => '',
			'attempts'   => 0,
			'created_at' => (int) $now,
			'retry_at'   => (int) $now,
			'handled_at' => 0,
		)));
	}

	/**
	 * Whether a text was relayed under a key and no withdrawal of everything was confirmed for
	 * that key since: such a key must not be replaced, because only it can take the text back at
	 * the review.
	 *
	 * @param string $key_fp The key's fingerprint.
	 * @return bool
	 */
	public function texts_relayed_under($key_fp)
	{
		$fp = self::fingerprint($key_fp);
		$relayed = $this->relayed();
		if ($fp === '' || !isset($relayed[$fp]))
		{
			return false;
		}
		// A key the gateway says is not a key (`401` with the gateway's own `brak_klucza`) cannot
		// confirm its withdrawal ever: the lock would hold the administrator out for good.
		// Nothing else releases it - not a `403` (`nie_ta_powierzchnia`), not a `401` that is not
		// the gateway's (a proxy, a firewall, HTML): that fails closed. The reference is the
		// EARLIEST refusal of any open withdrawal of everything for the key, whatever it answers
		// now (a later withdrawal of the same key is refused later, and a text that left between
		// them must keep the lock), and a text that left under the key after it locks again. The
		// withdrawals stay open and visible; the README sends the administrator to the gateway's
		// operator.
		$result = $this->db->sql_query('SELECT MIN(refused_at) AS first_at, SUM(CASE WHEN http_status = 401 AND error_code = \'' . self::REVOKED . '\' THEN 1 ELSE 0 END) AS revoked FROM ' . $this->withdrawals . "
			WHERE scope = '" . self::ALL . "' AND status = '" . self::QUEUED . "' AND key_fp = '" . $fp . "' AND refused_at > 0");
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return !($row && (int) $row['revoked'] > 0 && $relayed[$fp] <= (int) $row['first_at']);
	}

	/**
	 * How many withdrawals wait for another key than the one the forum has now.
	 *
	 * @param string $key_fp  The current key's fingerprint.
	 * @param bool   $revoked Only those the gateway refused as an unknown key (`brak_klucza`):
	 *     they cannot be sent under any key; the others when false (the previous key can).
	 * @return int
	 */
	public function withdrawals_for_other_key($key_fp, $revoked = false)
	{
		$refused = "http_status = 401 AND error_code = '" . self::REVOKED . "'";
		return $this->count($this->withdrawals, "status = '" . self::QUEUED . "' AND key_fp <> '' AND key_fp <> '" . self::fingerprint($key_fp) . "'
			AND " . ($revoked ? $refused : 'NOT (' . $refused . ')'));
	}

	/**
	 * Withdrawals to send now: those of everything first, so no number of single ones, and no
	 * refusal of one, keeps them waiting.
	 *
	 * @param int    $now    Unix seconds.
	 * @param int    $limit  At most this many.
	 * @param string $key_fp The current key's fingerprint: only withdrawals for it (or for any
	 *     key) are due - one for another key never takes a place in the batch.
	 * @return array<int,array<string,mixed>> Keyed by withdrawal id.
	 */
	public function due_withdrawals($now, $limit, $key_fp = '')
	{
		return $this->select($this->withdrawals, "status = '" . self::QUEUED . "' AND retry_at <= " . (int) $now
			. " AND key_fp IN ('', '" . self::fingerprint($key_fp) . "')",
			"CASE WHEN scope = '" . self::ALL . "' THEN 0 ELSE 1 END, withdrawal_id", 'withdrawal_id', $limit);
	}

	/**
	 * The newest open withdrawal of everything for a key, due or not.
	 *
	 * @param string $key_fp The key's fingerprint.
	 * @return array<string,mixed>|null
	 */
	public function open_withdrawal_of_everything($key_fp)
	{
		$rows = $this->select($this->withdrawals, "status = '" . self::QUEUED . "' AND scope = '" . self::ALL . "'
			AND key_fp = '" . self::fingerprint($key_fp) . "'", 'withdrawal_id DESC', 'withdrawal_id', 1);
		return $rows ? reset($rows) : null;
	}

	/**
	 * Takes an open withdrawal for one request, and puts its next one off, so that two runs do
	 * not both send it and one that dies is followed by another.
	 *
	 * @param int  $id  The withdrawal.
	 * @param int  $now Unix seconds.
	 * @param bool $any Also one that is not due yet (the extension is being disabled or deleted).
	 * @return bool True for the one caller that took it; false too when it is not open any more.
	 */
	public function claim_withdrawal($id, $now, $any = false)
	{
		$this->db->sql_query('UPDATE ' . $this->withdrawals . ' SET attempts = attempts + 1, retry_at = ' . ((int) $now + self::STALE_S) . '
			WHERE withdrawal_id = ' . (int) $id . " AND status = '" . self::QUEUED . "'" . ($any ? '' : ' AND retry_at <= ' . (int) $now));
		return (int) $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Gives a claimed withdrawal back unsent: it waits as it did.
	 *
	 * @param array<string,mixed> $withdrawal The withdrawal, as it was before the claim.
	 * @return void
	 */
	public function release_withdrawal(array $withdrawal)
	{
		$this->db->sql_query('UPDATE ' . $this->withdrawals . ' SET attempts = attempts - 1, retry_at = ' . (int) $withdrawal['retry_at'] . '
			WHERE withdrawal_id = ' . (int) $withdrawal['withdrawal_id'] . " AND status = '" . self::QUEUED . "' AND attempts > 0");
	}

	/**
	 * What a withdrawal of everything sent now covers: every withdrawal queued, and every text
	 * recorded as relayed, so far. By row id, not by time: a text may leave in the same second.
	 *
	 * @param string $key_fp The fingerprint of the key it is sent under.
	 * @return array{withdrawals:int,relayed:int}
	 */
	public function covered_now($key_fp)
	{
		$where = "key_fp = '" . self::fingerprint($key_fp) . "'";
		return array(
			'withdrawals' => $this->maximum($this->withdrawals, 'withdrawal_id', $where),
			'relayed'     => ($this->relayed !== '') ? $this->maximum($this->relayed, 'relay_id', $where) : 0,
		);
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
	 * @param int    $http_status The answer's status, 0 for none.
	 * @param int    $now         Unix seconds: when a refusal was answered (`refused_at`).
	 * @return void
	 */
	public function mark_withdrawal_retry($id, $retry_at, $error_code, $http_status = 0, $now = 0)
	{
		// `refused_at` is the FIRST time the gateway said `brak_klucza` and is never reset: it is
		// set only by that answer and only while it is 0, whatever the retries in between answer
		// (a `503`, no answer, a `403`, a `401` that is not the gateway's). A text that left after
		// it is newer than it for good, so the lock holds whenever the current answer is
		// `brak_klucza` again ({@see texts_relayed_under}, which also needs that answer: a stale
		// `refused_at` releases nothing).
		$revoked = ((int) $http_status === 401 && self::code($error_code) === self::REVOKED);
		$this->db->sql_query('UPDATE ' . $this->withdrawals . ' SET '
			. ($revoked ? 'refused_at = CASE WHEN refused_at > 0 THEN refused_at ELSE ' . (int) $now . ' END, ' : '')
			. 'http_status = ' . (int) $http_status . ', retry_at = ' . (int) $retry_at . ",
			error_code = '" . $this->db->sql_escape(self::code($error_code)) . "' WHERE withdrawal_id = " . (int) $id . " AND status = '" . self::QUEUED . "'");
	}

	/**
	 * A withdrawal the gateway confirmed (`200`): final, whether or not it found anything. One
	 * of everything also ends what it covered: the key's withdrawals queued before it, and the
	 * record of the texts relayed before it.
	 *
	 * @param array<string,mixed>                $withdrawal The withdrawal.
	 * @param int                                $now        Unix seconds.
	 * @param string                             $key_fp     The fingerprint of the key it went under.
	 * @param array{withdrawals:int,relayed:int} $covered    {@see covered_now}, read before it was sent.
	 * @return void
	 */
	public function finish_withdrawal(array $withdrawal, $now, $key_fp, array $covered)
	{
		$where = 'withdrawal_id = ' . (int) $withdrawal['withdrawal_id'];
		$fp = self::fingerprint($key_fp);
		$all = ($withdrawal['scope'] === self::ALL);
		if ($all)
		{
			$where = '(' . $where . " OR (key_fp = '" . $fp . "' AND withdrawal_id <= " . (int) $covered['withdrawals'] . '))';
		}
		$this->db->sql_transaction('begin');
		try
		{
			$this->db->sql_query('UPDATE ' . $this->withdrawals . " SET status = '" . self::DONE . "', error_code = '', handled_at = " . (int) $now . "
				WHERE status = '" . self::QUEUED . "' AND " . $where);
			if ($all && $this->relayed !== '')
			{
				$this->db->sql_query('DELETE FROM ' . $this->relayed . " WHERE key_fp = '" . $fp . "' AND relay_id <= " . (int) $covered['relayed']);
			}
			$this->db->sql_transaction('commit');
		}
		catch (\Throwable $e)
		{
			$this->db->sql_transaction('rollback');
			throw $e;
		}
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
	 * Whether a withdrawal that covers an item id was queued at or after a moment and is confirmed
	 * already: a report whose request left at that moment may have reached the review after it.
	 * (One still open is sent after the report anyway.)
	 *
	 * @param string $item_id The item id.
	 * @param int    $since   Unix seconds.
	 * @return bool
	 */
	public function withdrawn_since($item_id, $since)
	{
		return $this->count($this->withdrawals, "status = '" . self::DONE . "' AND (scope = '" . self::ALL . "' OR item_id = '" . $this->db->sql_escape((string) $item_id) . "')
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
	 * withdrawal that is not confirmed yet is not forgotten here ({@see end_replaced} and
	 * {@see end_refused} end those nobody can confirm, {@see drop_void} those that cover nothing). The
	 * record that a text left under a key stays: only its withdrawal ends it.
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
	 * Notes when the key of an open withdrawal was first found not to be the forum's, and forgets
	 * it when that key is back: the withdrawal goes under it again.
	 *
	 * @param string $key_fp The current key's fingerprint, '' for none.
	 * @param int    $now    Unix seconds.
	 * @return int Withdrawals whose key is newly found gone.
	 */
	public function mark_replaced($key_fp, $now)
	{
		$current = self::fingerprint($key_fp);
		$this->db->sql_query('UPDATE ' . $this->withdrawals . " SET key_gone_at = 0 WHERE key_gone_at > 0 AND key_fp = '" . $current . "'");
		$this->db->sql_query('UPDATE ' . $this->withdrawals . ' SET key_gone_at = ' . (int) $now . "
			WHERE status = '" . self::QUEUED . "' AND key_gone_at = 0 AND key_fp <> '' AND key_fp <> '" . $current . "'");
		return (int) $this->db->sql_affectedrows();
	}

	/**
	 * Ends, unconfirmed, the open withdrawals whose key is not the forum's any more, 30 days after
	 * it was found gone or after the gateway FIRST said that it does not know it (`401`,
	 * `brak_klucza`), whichever comes first: nothing can send them, and the key had that long to
	 * come back.
	 *
	 * @param string $key_fp The current key's fingerprint, '' for none.
	 * @param int    $cutoff Unix seconds.
	 * @return array<string,int> Rows ended by scope (`all`, `id`): the counts to be told, never a
	 *     key or a fingerprint.
	 */
	public function end_replaced($key_fp, $cutoff)
	{
		$ended = array(self::ALL => 0, self::ONE => 0);
		foreach ($this->select($this->withdrawals, "status = '" . self::QUEUED . "' AND key_fp <> '' AND key_fp <> '" . self::fingerprint($key_fp) . "'
			AND ((key_gone_at > 0 AND key_gone_at < " . (int) $cutoff . ') OR (' . self::is_refused() . ' AND refused_at < ' . (int) $cutoff . '))',
			'withdrawal_id', 'withdrawal_id', 1000) as $row)
		{
			$gone = (int) $row['key_gone_at'];
			$ended[($row['scope'] === self::ALL) ? self::ALL : self::ONE] += $this->end_withdrawal($row,
				max((int) $row['refused_at'], ($gone < (int) $cutoff) ? $gone : 0));
		}
		return $ended;
	}

	/**
	 * Ends, unconfirmed, a withdrawal under the forum's own key that the gateway has just refused
	 * as an unknown key once more, 30 days after it FIRST did - not after it was queued (a gateway
	 * that was down for a month must not make the first refusal the last), and only on such an
	 * answer: while the forum has the key, any other one means that a `200` may still come.
	 *
	 * @param int $id     The withdrawal.
	 * @param int $cutoff Unix seconds.
	 * @return array<string,int> As {@see end_replaced}.
	 */
	public function end_refused($id, $cutoff)
	{
		$ended = array(self::ALL => 0, self::ONE => 0);
		foreach ($this->select($this->withdrawals, 'withdrawal_id = ' . (int) $id . " AND status = '" . self::QUEUED . "'
			AND " . self::is_refused() . ' AND refused_at <= ' . (int) $cutoff, 'withdrawal_id', 'withdrawal_id', 1) as $row)
		{
			$ended[($row['scope'] === self::ALL) ? self::ALL : self::ONE] += $this->end_withdrawal($row, (int) $row['refused_at']);
		}
		return $ended;
	}

	/**
	 * The condition of a withdrawal the gateway answered last that it does not know its key.
	 *
	 * @return string
	 */
	protected static function is_refused()
	{
		return "http_status = 401 AND error_code = '" . self::REVOKED . "' AND refused_at > 0";
	}

	/**
	 * Deletes one open withdrawal nobody can confirm; with one of everything goes the record of
	 * the texts its key relayed up to a moment. One of a single item says nothing about the others.
	 *
	 * @param array<string,mixed> $row   The withdrawal.
	 * @param int                 $until Unix seconds.
	 * @return int 1, or 0 when it is not open any more.
	 */
	protected function end_withdrawal(array $row, $until)
	{
		$this->db->sql_query('DELETE FROM ' . $this->withdrawals . ' WHERE withdrawal_id = ' . (int) $row['withdrawal_id'] . " AND status = '" . self::QUEUED . "'");
		$ended = (int) $this->db->sql_affectedrows();
		if ($ended > 0 && $row['scope'] === self::ALL && $this->relayed !== '')
		{
			$this->db->sql_query('DELETE FROM ' . $this->relayed . " WHERE key_fp = '" . self::fingerprint($row['key_fp']) . "'
				AND relayed_at <= " . (int) $until);
		}
		return $ended;
	}

	/**
	 * Drops the open withdrawals of a key that is not the forum's any more (another one replaced
	 * it, or it was cleared) and under which no text is on record: there is nothing to take back.
	 * One of a key with a text keeps waiting for that key ({@see end_replaced}).
	 *
	 * @param string $key_fp The current key's fingerprint, '' for none.
	 * @return int Rows dropped.
	 */
	public function drop_void($key_fp)
	{
		$dropped = 0;
		if ($this->relayed === '')
		{
			// No record says what a withdrawal covers.
			return $dropped;
		}
		$current = self::fingerprint($key_fp);
		$relayed = $this->relayed();
		foreach ($this->open_withdrawals() as $id => $row)
		{
			$fp = (string) $row['key_fp'];
			if ($fp !== '' && $fp !== $current && !isset($relayed[$fp]))
			{
				$this->db->sql_query('DELETE FROM ' . $this->withdrawals . ' WHERE withdrawal_id = ' . (int) $id);
				$dropped++;
			}
		}
		return $dropped;
	}

	/**
	 * What every ACP page has to say about the open withdrawals. Never an SQL error: with the
	 * files of another version than the tables, the administrator still needs the extension
	 * manager.
	 *
	 * @param string $key_fp The current key's fingerprint, '' for none.
	 * @return array{code:string,waiting:int,refused:int} Why the last one under the current key
	 *     failed ('' for none that did); how many wait for another key; and how many of another
	 *     key the gateway does not know.
	 */
	public function withdrawal_troubles($key_fp)
	{
		$current = self::fingerprint($key_fp);
		$troubles = array('code' => '', 'waiting' => 0, 'refused' => 0);
		$this->db->sql_return_on_error(true);
		$result = $this->db->sql_query_limit('SELECT key_fp, http_status, error_code FROM ' . $this->withdrawals . " WHERE status = '" . self::QUEUED . "' ORDER BY withdrawal_id", 1000);
		while ($result !== false && $row = $this->db->sql_fetchrow($result))
		{
			$code = (string) $row['error_code'];
			if ((string) $row['key_fp'] !== '' && (string) $row['key_fp'] !== $current)
			{
				$troubles[((int) $row['http_status'] === 401 && $code === self::REVOKED) ? 'refused' : 'waiting']++;
			}
			else if ($code !== '' && $code !== self::ERROR_IN_FLIGHT)
			{
				$troubles['code'] = $code;
			}
		}
		if ($result !== false)
		{
			$this->db->sql_freeresult($result);
		}
		$this->db->sql_return_on_error(false);
		return $troubles;
	}

	/**
	 * Whether anything is left to withdraw: a withdrawal not confirmed, or a text relayed with
	 * none queued.
	 *
	 * @return bool
	 */
	public function anything_to_withdraw()
	{
		return $this->count($this->withdrawals, "status = '" . self::QUEUED . "'") > 0 || $this->relayed() !== array();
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
	 * @param string $table  The table.
	 * @param string $column A numeric column.
	 * @param string $where  The condition.
	 * @return int Its greatest value, 0 for no row.
	 */
	protected function maximum($table, $column, $where)
	{
		$result = $this->db->sql_query('SELECT MAX(' . $column . ') AS top FROM ' . $table . ' WHERE ' . $where);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? (int) $row['top'] : 0;
	}

	/**
	 * A key fingerprint that is safe to store: 64 hex digits, else ''.
	 *
	 * @param string $fp The fingerprint.
	 * @return string
	 */
	protected static function fingerprint($fp)
	{
		return preg_match('/^[a-f0-9]{64}$/', (string) $fp) ? (string) $fp : '';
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
