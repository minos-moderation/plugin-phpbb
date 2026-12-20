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
 * The `minos_pending` table: one row per post the extension held for assessment.
 *
 * A row moves `queued` (to be sent) → `pending` (the gateway took it) → `received` (a
 * verdict, or its absence, is recorded) → a final status once the verdict was applied.
 * Every move is a conditional UPDATE, so a repeated delivery, a webhook that overtakes the
 * gateway's own `202`, and the cron task racing the webhook each change a row at most once.
 *
 * `revision` counts edits of a post while it waits: a verdict for an earlier revision never
 * applies to the edited text. `sent_md5` is the digest of the text last sent, stored before
 * the request leaves, so a verdict is applied only to that text, however the post was changed
 * meanwhile - also when the webhook overtakes the gateway's own `202` - and no verdict is
 * recorded for a revision whose text was never sent.
 *
 * `submitted_at` is when the wait for a verdict began: the gateway's `202`, or for a row the
 * gateway never accepted, its queueing (see {@see overdue}). `received_at` is when the
 * gateway's outcome arrived; the two measure the time from sending to verdict
 * ({@see verdict_stats}).
 */
class pending_store
{
	/** To be sent (first time, or again after a retryable failure). */
	const QUEUED = 'queued';

	/** The gateway accepted it; the verdict is awaited. */
	const PENDING = 'pending';

	/** A verdict (or its absence) is recorded and waits to be applied. */
	const RECEIVED = 'received';

	/** Final: published. */
	const PUBLISHED = 'published';

	/** Final: published with the gateway's masked text. */
	const MASKED = 'masked';

	/** Final: kept in the approval queue for a moderator. */
	const HELD = 'held';

	/** Final: soft-deleted. */
	const DELETED = 'deleted';

	/** Final: a moderator acted first, or the post is gone; nothing was applied. */
	const SUPERSEDED = 'superseded';

	/** Rows that still wait for a verdict. */
	const OPEN = array(self::QUEUED, self::PENDING);

	/** Rows whose post stays unapproved because of the extension. */
	const UNSETTLED = array(self::QUEUED, self::PENDING, self::RECEIVED);

	/** Rows the extension is done with. */
	const FINAL_STATUSES = array(self::PUBLISHED, self::MASKED, self::HELD, self::DELETED, self::SUPERSEDED);

	/** Verdict recorded when no verdict arrived in time. */
	const VERDICT_TIMEOUT = 'timeout';

	/** Verdict recorded when the gateway refused the request (a configuration error). */
	const VERDICT_REFUSED = 'refused';

	/** The gateway's verdicts, as `kwalifikacja` (and `nieocenione`) name them. */
	const GATEWAY_VERDICTS = array('bezpieczne', 'ocenzurowane', 'zablokowane', 'nieocenione');

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var string */
	protected $table;

	/**
	 * @param \phpbb\db\driver\driver_interface $db    The database.
	 * @param string                            $table The table's full name.
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, $table)
	{
		$this->db = $db;
		$this->table = $table;
	}

	/**
	 * Adds a new post, queued for its first submission.
	 *
	 * @param int $post_id The post.
	 * @param int $now     Unix seconds.
	 * @return bool False when the post already has a row.
	 */
	public function create($post_id, $now)
	{
		if ($this->find($post_id) !== null)
		{
			return false;
		}
		$this->db->sql_query('INSERT INTO ' . $this->table . ' ' . $this->db->sql_build_array('INSERT', array(
			'post_id'       => (int) $post_id,
			'revision'      => 0,
			'status'        => self::QUEUED,
			'verdict'       => '',
			'categories'    => '',
			'support'       => 0,
			'attempts'      => 0,
			'submitted_at'  => (int) $now,
			'retry_at'      => (int) $now,
			'handled_at'    => 0,
			'error_code'    => '',
			'masked_text'   => '',
			'original_text' => '',
		)));
		return true;
	}

	/**
	 * One row.
	 *
	 * @param int $post_id The post.
	 * @return array<string,mixed>|null
	 */
	public function find($post_id)
	{
		$result = $this->db->sql_query('SELECT * FROM ' . $this->table . ' WHERE post_id = ' . (int) $post_id);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? $row : null;
	}

	/**
	 * Rows for several posts.
	 *
	 * @param array<int,int> $post_ids The posts.
	 * @return array<int,array<string,mixed>> Keyed by post id.
	 */
	public function find_many(array $post_ids)
	{
		$post_ids = array_values(array_unique(array_map('intval', $post_ids)));
		if (!$post_ids)
		{
			return array();
		}
		return $this->select($this->db->sql_in_set('post_id', $post_ids), 'post_id', count($post_ids));
	}

	/**
	 * Queued rows whose next attempt is due.
	 *
	 * @param int $now   Unix seconds.
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	public function due($now, $limit)
	{
		return $this->select("status = '" . self::QUEUED . "' AND retry_at <= " . (int) $now, 'retry_at, post_id', $limit);
	}

	/**
	 * Rows still without a verdict whose wait began at or before a moment.
	 *
	 * The wait begins when the gateway accepts the row (`202`, {@see mark_pending}): only then
	 * does it assess the post and try to deliver the verdict for its 15 minutes. A row the
	 * gateway never accepted (refused, busy, unreachable) waits from its queueing
	 * ({@see create}, {@see restart}).
	 *
	 * @param int $cutoff Unix seconds.
	 * @param int $limit  At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	public function overdue($cutoff, $limit)
	{
		return $this->select($this->db->sql_in_set('status', self::OPEN) . ' AND submitted_at <= ' . (int) $cutoff,
			'submitted_at, post_id', $limit);
	}

	/**
	 * Rows with a recorded verdict that was not applied yet.
	 *
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	public function received($limit)
	{
		return $this->select("status = '" . self::RECEIVED . "'", 'post_id', $limit);
	}

	/**
	 * Rows whose post the extension still keeps in the queue: waiting for a verdict, or for a
	 * recorded outcome to be applied.
	 *
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	public function unsettled($limit)
	{
		return $this->select($this->db->sql_in_set('status', self::UNSETTLED), 'post_id', $limit);
	}

	/**
	 * The newest rows, for the ACP.
	 *
	 * @param int $limit At most this many.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent($limit)
	{
		return $this->select('1 = 1', 'submitted_at DESC, post_id DESC', $limit);
	}

	/**
	 * How many rows are in each status.
	 *
	 * @return array<string,int>
	 */
	public function counts()
	{
		$counts = array();
		$result = $this->db->sql_query('SELECT status, COUNT(post_id) AS total FROM ' . $this->table . ' GROUP BY status');
		while ($row = $this->db->sql_fetchrow($result))
		{
			$counts[(string) $row['status']] = (int) $row['total'];
		}
		$this->db->sql_freeresult($result);
		return $counts;
	}

	/**
	 * Claims the one announcement of a post the extension leaves in the queue: the moderators
	 * are told once per post (`announced`), whatever happens to it afterwards - a late
	 * verdict, an edit, the assessment switched off and on. New revisions keep the mark.
	 *
	 * @param int $post_id The post.
	 * @return bool True the first time: the caller tells the moderators now.
	 */
	public function mark_announced($post_id)
	{
		$this->db->sql_query('UPDATE ' . $this->table . ' SET announced = 1
			WHERE post_id = ' . (int) $post_id . ' AND announced = 0');
		return $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Stores the digest of the text about to be sent, before the request leaves: a verdict may
	 * come back before the gateway's `202` is handled, and must find it.
	 *
	 * @param int    $post_id  The post.
	 * @param int    $revision The revision being sent.
	 * @param string $sent_md5 The MD5 of the text being sent.
	 * @param string $profile  The profile it is assessed on, kept for a later report (R2).
	 * @return bool False when the row is not queued under that revision (nothing to send).
	 */
	public function mark_sending($post_id, $revision, $sent_md5, $profile = '')
	{
		return $this->update(array('sent_md5' => (string) $sent_md5, 'sent_profile' => self::code($profile)),
			$post_id, $revision, array(self::QUEUED), false);
	}

	/**
	 * The gateway accepted a queued row: the wait for its verdict begins now.
	 *
	 * @param int $post_id  The post.
	 * @param int $revision The revision that was sent.
	 * @param int $now      Unix seconds: the moment of the `202`.
	 * @return bool False when the row moved on meanwhile (its webhook may have come first).
	 */
	public function mark_pending($post_id, $revision, $now)
	{
		return $this->update(array('status' => self::PENDING, 'error_code' => '', 'submitted_at' => (int) $now),
			$post_id, $revision, array(self::QUEUED), true);
	}

	/**
	 * A queued row gets another attempt later.
	 *
	 * @param int    $post_id    The post.
	 * @param int    $revision   The revision that was sent.
	 * @param int    $retry_at   Unix seconds.
	 * @param string $error_code Why, for the ACP (never content).
	 * @return bool
	 */
	public function mark_retry($post_id, $revision, $retry_at, $error_code)
	{
		return $this->update(array('retry_at' => (int) $retry_at, 'error_code' => self::code($error_code)),
			$post_id, $revision, array(self::QUEUED), true);
	}

	/**
	 * Records the outcome of an assessment, once.
	 *
	 * A row that timed out (published by the fail-open mode, or held by the fail-closed one)
	 * still takes a verdict that arrives late, since the gateway may have been slower than
	 * the time-out.
	 *
	 * An outcome from the gateway is recorded only for a revision whose text was sent (its
	 * digest is stored): any other is about no text this forum knows, is not applied, and the
	 * row keeps waiting - for its time-out (the failure mode) or a new revision. The extension's
	 * own outcomes ({@see VERDICT_TIMEOUT}, {@see VERDICT_REFUSED}) need no digest.
	 *
	 * @param int                $post_id    The post.
	 * @param int                $revision   The revision the outcome is for.
	 * @param string             $verdict    `bezpieczne`, `ocenzurowane`, `zablokowane`,
	 *     `nieocenione`, {@see VERDICT_TIMEOUT} or {@see VERDICT_REFUSED}.
	 * @param array<int,string>  $categories The categories the gateway named.
	 * @param bool               $support    The gateway's `wsparcie`.
	 * @param string|null        $masked     The gateway's `ocenzurowany`.
	 * @param string             $error_code The refusal's code, for {@see VERDICT_REFUSED}.
	 * @param int                $now        Unix seconds: when the gateway's outcome arrived
	 *     (`received_at`); the extension's own outcomes arrive from nowhere and keep 0.
	 * @param string|null        $wersja     The verdict's `wersja` (16 hex characters), kept for a
	 *     later report of it (R2); null or anything else is kept as none.
	 * @return bool False when the row is unknown, of another revision, or already has one.
	 */
	public function record_verdict($post_id, $revision, $verdict, array $categories, $support, $masked, $error_code = '', $now = 0, $wersja = null)
	{
		$labels = array();
		foreach ($categories as $label)
		{
			if (is_string($label) && preg_match('/^[a-z0-9_]{1,40}$/', $label))
			{
				$labels[] = $label;
			}
		}
		return $this->update(array(
			'status'      => self::RECEIVED,
			'verdict'     => self::code($verdict),
			'categories'  => substr(implode(',', $labels), 0, 255),
			'support'     => $support ? 1 : 0,
			'masked_text' => is_string($masked) ? $masked : '',
			'error_code'  => self::code($error_code),
			'received_at' => self::is_own_outcome($verdict) ? 0 : (int) $now,
			'wersja'      => (is_string($wersja) && preg_match('/^[0-9a-f]{16}$/', $wersja)) ? $wersja : '',
		), $post_id, $revision, self::OPEN, false, array(self::PUBLISHED, self::HELD), !self::is_own_outcome($verdict));
	}

	/**
	 * What the gateway answered lately, for the ACP: how long its verdicts took from the `202`
	 * (`submitted_at`) to their delivery (`received_at`) - the median and the 95th percentile,
	 * by nearest rank - and how many of each it gave, all over the outcomes that arrived since a
	 * moment; and how many posts got no verdict in time (their time-out handled since then, and
	 * no late verdict after it). Times and counts only, never content.
	 *
	 * @param int $since Unix seconds.
	 * @return array{count:int,p50:int|null,p95:int|null,verdicts:array<string,int>,timeouts:int}
	 */
	public function verdict_stats($since)
	{
		$verdicts = array_fill_keys(self::GATEWAY_VERDICTS, 0);
		$result = $this->db->sql_query('SELECT verdict, COUNT(post_id) AS total FROM ' . $this->table . '
			WHERE received_at >= ' . max(1, (int) $since) . '
			GROUP BY verdict');
		while ($row = $this->db->sql_fetchrow($result))
		{
			if (isset($verdicts[(string) $row['verdict']]))
			{
				$verdicts[(string) $row['verdict']] = (int) $row['total'];
			}
		}
		$this->db->sql_freeresult($result);

		// The wait is measured where the outcome came after its 202 (never a negative time).
		$timed = ' FROM ' . $this->table . '
			WHERE received_at >= ' . max(1, (int) $since) . '
				AND submitted_at > 0
				AND received_at >= submitted_at';
		$count = $this->number('SELECT COUNT(post_id) AS total' . $timed);
		$timeouts = $this->number('SELECT COUNT(post_id) AS total FROM ' . $this->table . "
			WHERE verdict = '" . self::VERDICT_TIMEOUT . "'
				AND handled_at >= " . (int) $since);

		return array(
			'count'    => $count,
			'p50'      => $this->nth_wait($timed, $count, 50),
			'p95'      => $this->nth_wait($timed, $count, 95),
			'verdicts' => $verdicts,
			'timeouts' => $timeouts,
		);
	}

	/**
	 * A percentile of the waits, by nearest rank: the smallest wait at least that share of
	 * them does not exceed.
	 *
	 * @param string $from       The `FROM ... WHERE ...` of the measured rows.
	 * @param int    $count      How many there are.
	 * @param int    $percentile 1 to 100.
	 * @return int|null Seconds, or null without a row.
	 */
	protected function nth_wait($from, $count, $percentile)
	{
		if ($count < 1)
		{
			return null;
		}
		$rank = (int) ceil($percentile * $count / 100);
		$result = $this->db->sql_query_limit('SELECT received_at - submitted_at AS wait_s' . $from . '
			ORDER BY wait_s ASC', 1, max(0, $rank - 1));
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? (int) $row['wait_s'] : null;
	}

	/**
	 * The `total` of a one-row count.
	 *
	 * @param string $sql The query.
	 * @return int
	 */
	protected function number($sql)
	{
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		return $row ? (int) $row['total'] : 0;
	}

	/**
	 * Whether an outcome is the extension's own (no answer in time, a refused request) rather
	 * than the gateway's: it is about no text, so it needs no digest of one.
	 *
	 * @param string $verdict The outcome.
	 * @return bool
	 */
	public static function is_own_outcome($verdict)
	{
		return $verdict === self::VERDICT_TIMEOUT || $verdict === self::VERDICT_REFUSED;
	}

	/**
	 * Marks a recorded verdict as applied.
	 *
	 * @param int    $post_id       The post.
	 * @param int    $revision      The revision.
	 * @param string $status        A final status.
	 * @param string $original_text The post's stored text before it was replaced, or ''.
	 * @param int    $now           Unix seconds.
	 * @param array<string,int|string> $extra Other columns: `truncated` (the gateway saw only
	 *     the first 3000 characters), `error_code`, and the mark of the extension's own
	 *     fail-open approval: `approved_at` (its time, 0 for none) and `approved_md5` (the
	 *     stored text it approved).
	 * @return bool False when the row is not `received` (someone else applied it).
	 */
	public function finish($post_id, $revision, $status, $original_text, $now, array $extra = array())
	{
		if (isset($extra['error_code']))
		{
			$extra['error_code'] = self::code($extra['error_code']);
		}
		return $this->update(array_intersect_key($extra, array_flip(array('truncated', 'error_code', 'approved_at', 'approved_md5'))) + array(
			'status'        => $status,
			'original_text' => (string) $original_text,
			'handled_at'    => (int) $now,
		), $post_id, $revision, array(self::RECEIVED), false);
	}

	/**
	 * Claims the signal of `wsparcie` that a verdict for an earlier revision carries (the post
	 * was edited since, so the verdict itself is not applied): true only for a revision older
	 * than the row's, and only when no verdict for that revision or a later one was signalled
	 * (`support_signalled` = the newest signalled revision + 1). The claim moves forward only,
	 * a decision rather than an oversight: once the moderators have the signal about a text
	 * before an edit, a verdict for a text further back adds none (the post is in their reports
	 * already; phpBB keeps one open report per post), while a newer revision's is still raised.
	 *
	 * @param int $post_id  The post.
	 * @param int $revision The revision the verdict is about.
	 * @return bool
	 */
	public function claim_earlier_support($post_id, $revision)
	{
		$sql = 'UPDATE ' . $this->table . '
			SET support_signalled = ' . ((int) $revision + 1) . '
			WHERE post_id = ' . (int) $post_id . '
				AND revision > ' . (int) $revision . '
				AND support_signalled < ' . ((int) $revision + 1);
		$this->db->sql_query($sql);
		return $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Records the label a moderator's decision gave a post (`decided`), once per change: false
	 * when the row already carries it (a repeated event of the same decision) or is another
	 * revision. A reversal is a change, so it is recorded again (R5).
	 *
	 * @param int    $post_id  The post.
	 * @param int    $revision The revision the verdict belongs to.
	 * @param string $label    `bezpieczne` or `zablokowane`.
	 * @return bool
	 */
	public function set_decided($post_id, $revision, $label)
	{
		$this->db->sql_query('UPDATE ' . $this->table . " SET decided = '" . $this->db->sql_escape(self::code($label)) . "'
			WHERE post_id = " . (int) $post_id . ' AND revision = ' . (int) $revision . "
				AND decided <> '" . $this->db->sql_escape(self::code($label)) . "'");
		return $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Closes a row whose post no longer waits (approved by a moderator, deleted, gone).
	 *
	 * @param int $post_id  The post.
	 * @param int $revision The revision.
	 * @param int $now      Unix seconds.
	 * @return bool
	 */
	public function supersede($post_id, $revision, $now)
	{
		return $this->update(array('status' => self::SUPERSEDED, 'handled_at' => (int) $now),
			$post_id, $revision, self::UNSETTLED, false);
	}

	/**
	 * Starts the assessment again after the post was edited while it waited, or after a
	 * time-out left it unassessed (held by fail-closed, published by fail-open): a new
	 * revision, queued now, with the previous outcome and marks forgotten.
	 *
	 * A row whose gateway verdict is recorded (`received`) but not yet applied carries the
	 * verdict's `wsparcie`, which the restart forgets with the verdict: the signal is then
	 * owed for the old revision (A7), and `$owed` names it - the revision and the verdict -
	 * for the caller to raise ({@see verdict_applier::signal_earlier_support}). That row is
	 * restarted only by an update that names its revision and verdict, so a verdict recorded
	 * between the read and the update is never forgotten unseen: the other update leaves such
	 * a row alone and the read is tried once more.
	 *
	 * @param int                     $post_id The post.
	 * @param int                     $now     Unix seconds.
	 * @param array{0:int,1:string}|null $owed Set to the old revision and its verdict when
	 *     the restart forgot a recorded `wsparcie`, else null.
	 * @return bool False when the row is neither waiting nor timed out.
	 */
	public function restart($post_id, $now, &$owed = null)
	{
		$owed = null;
		for ($attempt = 0; $attempt < 2; $attempt++)
		{
			$row = $this->find($post_id);
			if ($row === null)
			{
				return false;
			}
			$support = ((string) $row['status'] === self::RECEIVED && (int) $row['support'] === 1);
			$which = $support
				? "status = '" . self::RECEIVED . "' AND support = 1 AND revision = " . (int) $row['revision'] . "
					AND verdict = '" . $this->db->sql_escape((string) $row['verdict']) . "'"
				: $this->reopenable() . " AND NOT (status = '" . self::RECEIVED . "' AND support = 1)";
			$sql = 'UPDATE ' . $this->table . '
				SET revision = revision + 1, ' . $this->db->sql_build_array('UPDATE', array(
					'status'       => self::QUEUED,
					'verdict'      => '',
					'categories'   => '',
					'support'      => 0,
					'attempts'     => 0,
					'submitted_at' => (int) $now,
					'retry_at'     => (int) $now,
					'error_code'   => '',
					'masked_text'  => '',
					'sent_md5'     => '',
					'approved_at'  => 0,
					'approved_md5' => '',
					'received_at'  => 0,
					'wersja'       => '',
					'decided'      => '',
				)) . '
				WHERE post_id = ' . (int) $post_id . '
					AND ' . $which;
			$this->db->sql_query($sql);
			if ($this->db->sql_affectedrows() === 1)
			{
				if ($support)
				{
					$owed = array((int) $row['revision'], (string) $row['verdict']);
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Starts the assessment again for every row still waiting for a verdict (`queued`,
	 * `pending`), when the extension is switched on again: while it was off nothing was sent,
	 * and the webhook refused the gateway's deliveries. Each row becomes a new revision,
	 * queued now, with a fresh time-out (the plugins' shared rule F9). A recorded verdict
	 * (`received`) is left to be applied.
	 *
	 * The revision before the restart is no earlier text a person replaced: the same text is
	 * sent again, and its new verdict carries its own `wsparcie`. So that the gateway's late
	 * delivery of the old revision's verdict, which the webhook refused while switched off,
	 * files no report saying it came "after a moderator's decision or an edit", the old
	 * revision's signal counts as claimed ({@see claim_earlier_support}) - but only when every
	 * revision before it is claimed already (`support_signalled` = `revision`, as on a post
	 * never edited). Otherwise the claim stays where it is: an earlier revision an edit
	 * replaced may still bring its signal, and the claim only moves forward, so moving it past
	 * that revision would lose a real signal to save a redundant one. The column is assigned
	 * before `revision`, so its `CASE` reads the old revision on every database phpBB supports
	 * (MySQL assigns left to right with the values already assigned; PostgreSQL, SQLite,
	 * MSSQL and Oracle read the old row throughout).
	 *
	 * @param int $now Unix seconds.
	 * @return int Rows restarted.
	 */
	public function restart_waiting($now)
	{
		$this->db->sql_query('UPDATE ' . $this->table . '
			SET support_signalled = CASE WHEN support_signalled = revision THEN revision + 1 ELSE support_signalled END,
				revision = revision + 1, ' . $this->db->sql_build_array('UPDATE', array(
				'status'       => self::QUEUED,
				'verdict'      => '',
				'categories'   => '',
				'support'      => 0,
				'attempts'     => 0,
				'submitted_at' => (int) $now,
				'retry_at'     => (int) $now,
				'error_code'   => '',
				'masked_text'  => '',
				'sent_md5'     => '',
				'approved_at'  => 0,
				'approved_md5' => '',
				'received_at'  => 0,
				'wersja'       => '',
				'decided'      => '',
			)) . '
			WHERE ' . $this->db->sql_in_set('status', self::OPEN));
		return (int) $this->db->sql_affectedrows();
	}

	/**
	 * Whether a row still belongs to the assessment: waiting, or timed out.
	 *
	 * @return string The condition.
	 */
	public function reopenable()
	{
		return '(' . $this->db->sql_in_set('status', self::UNSETTLED) . ' OR ('
			. $this->db->sql_in_set('status', array(self::PUBLISHED, self::HELD)) . " AND verdict = '" . self::VERDICT_TIMEOUT . "'))";
	}

	/**
	 * Whether a row is waiting or timed out, as {@see reopenable} says in SQL.
	 *
	 * @param array<string,mixed> $row The row.
	 * @return bool
	 */
	public static function is_reopenable(array $row)
	{
		return in_array($row['status'], self::UNSETTLED, true)
			|| (in_array($row['status'], array(self::PUBLISHED, self::HELD), true) && $row['verdict'] === self::VERDICT_TIMEOUT);
	}

	/**
	 * Deletes rows the extension finished with before a moment.
	 *
	 * @param int $cutoff Unix seconds.
	 * @return int Rows deleted.
	 */
	public function prune($cutoff)
	{
		$this->db->sql_query('DELETE FROM ' . $this->table . '
			WHERE ' . $this->db->sql_in_set('status', self::FINAL_STATUSES) . '
				AND handled_at < ' . (int) $cutoff);
		return (int) $this->db->sql_affectedrows();
	}

	/**
	 * A conditional update of one row.
	 *
	 * @param array<string,mixed> $values        Columns to set.
	 * @param int                 $post_id       The post.
	 * @param int                 $revision      The revision the change is for.
	 * @param array<int,string>   $from          Statuses the row must be in.
	 * @param bool                $count_attempt Whether this was a submission attempt.
	 * @param array<int,string>   $timed_out     Statuses a timed-out row may also be in.
	 * @param bool                $sent          Whether the row's text must have been sent
	 *     (a stored digest).
	 * @return bool Whether the row changed.
	 */
	protected function update(array $values, $post_id, $revision, array $from, $count_attempt, array $timed_out = array(), $sent = false)
	{
		$status = $this->db->sql_in_set('status', $from);
		if ($timed_out)
		{
			$status = '(' . $status . ' OR (' . $this->db->sql_in_set('status', $timed_out) . " AND verdict = '" . self::VERDICT_TIMEOUT . "'))";
		}
		$sql = 'UPDATE ' . $this->table . '
			SET ' . ($count_attempt ? 'attempts = attempts + 1, ' : '') . $this->db->sql_build_array('UPDATE', $values) . '
			WHERE post_id = ' . (int) $post_id . '
				AND revision = ' . (int) $revision . '
				AND ' . $status . ($sent ? "
				AND sent_md5 <> ''" : '');
		$this->db->sql_query($sql);
		return $this->db->sql_affectedrows() === 1;
	}

	/**
	 * Rows matching a condition.
	 *
	 * @param string $where    The condition (already escaped).
	 * @param string $order_by The order.
	 * @param int    $limit    At most this many.
	 * @return array<int,array<string,mixed>> Keyed by post id.
	 */
	protected function select($where, $order_by, $limit)
	{
		$rows = array();
		$result = $this->db->sql_query_limit('SELECT * FROM ' . $this->table . ' WHERE ' . $where . ' ORDER BY ' . $order_by, (int) $limit);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$rows[(int) $row['post_id']] = $row;
		}
		$this->db->sql_freeresult($result);
		return $rows;
	}

	/**
	 * A label that is safe to store and show: lower-case letters, digits and underscores.
	 *
	 * @param string $code The label.
	 * @return string The label, or '' for anything else.
	 */
	protected static function code($code)
	{
		return preg_match('/^[a-z0-9_]{1,40}$/', (string) $code) ? (string) $code : '';
	}
}
