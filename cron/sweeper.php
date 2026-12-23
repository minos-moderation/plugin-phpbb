<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\cron;

use minos\moderation\service\pending_store;
use minos\moderation\service\report_sender;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\service\submitter;
use minos\moderation\service\verdict_applier;

/**
 * The cron task, every five minutes.
 *
 * 1. applies verdicts the webhook recorded but did not apply (a process that stopped);
 * 2. gives the failure mode to posts that waited longer than the timeout without a verdict
 *    (the gateway may give up on a delivery, and keeps no verdict after its TTL);
 * 3. sends again the posts whose retry is due;
 * 4. forgets finished rows after 30 days.
 *
 * Switched off, the extension does nothing, and the task only forgets: no applying, no
 * time-outs, no retries, but finished rows still go after 30 days (shared rule A8: the same
 * period in every plugin, whatever the switch, so a forum's privacy notice can name it). The
 * posts it held wait in phpBB's queue for a moderator. Switched on
 * again in the ACP, the posts still waiting are sent again with a fresh time-out
 * ({@see \minos\moderation\service\pending_store::restart_waiting}); re-enabled in the
 * extension manager, the task picks up where it stopped.
 */
class sweeper extends \phpbb\cron\task\base
{
	/** Seconds between runs. */
	const INTERVAL_S = 300;

	/** Seconds a finished row is kept (the ACP list, the MCP notes, the original text). */
	const RETENTION_S = 2592000;

	/** Rows handled per step and run, so that one run stays short. */
	const BATCH = 100;

	/** @var \phpbb\config\config */
	protected $config;

	/** @var settings */
	protected $settings;

	/** @var pending_store */
	protected $store;

	/** @var submitter */
	protected $submitter;

	/** @var verdict_applier */
	protected $applier;

	/** @var \minos\moderation\platform\forum */
	protected $forum;

	/** @var report_store */
	protected $reports;

	/** @var report_sender */
	protected $sender;

	/**
	 * @param \phpbb\config\config $config    phpBB's configuration (the last run).
	 * @param settings             $settings  The administrator's settings.
	 * @param pending_store        $store     The pending rows.
	 * @param submitter            $submitter Sends posts to the gateway.
	 * @param verdict_applier      $applier   Applies outcomes.
	 * @param \minos\moderation\platform\forum $forum The error log for a row that fails.
	 * @param report_store         $reports   The queues of reports and withdrawals.
	 * @param report_sender        $sender    Sends them.
	 */
	public function __construct(\phpbb\config\config $config, settings $settings, pending_store $store, submitter $submitter,
		verdict_applier $applier, \minos\moderation\platform\forum $forum, report_store $reports, report_sender $sender)
	{
		$this->reports = $reports;
		$this->sender = $sender;
		$this->forum = $forum;
		$this->config = $config;
		$this->settings = $settings;
		$this->store = $store;
		$this->submitter = $submitter;
		$this->applier = $applier;
	}

	/**
	 * Whether the task may run at all: always, because forgetting after 30 days does not
	 * wait for the extension to be switched on again (A8); {@see sweep} does nothing else
	 * while it is switched off.
	 *
	 * @return bool
	 */
	public function is_runnable()
	{
		return true;
	}

	/**
	 * Whether the last run is at least {@see INTERVAL_S} old.
	 *
	 * @return bool
	 */
	public function should_run()
	{
		return (int) $this->config[settings::LAST_SWEEP] <= time() - self::INTERVAL_S;
	}

	/**
	 * Runs the task.
	 *
	 * @return void
	 */
	public function run()
	{
		$now = time();
		$this->config->set(settings::LAST_SWEEP, $now, false);
		$this->sweep($now);
	}

	/**
	 * The four steps; switched off, the last one only.
	 *
	 * @param int $now Unix seconds.
	 * @return array<string,int> How many rows each step touched.
	 */
	public function sweep($now)
	{
		$this->sender->start($now);
		$done = array('applied' => 0, 'timed_out' => 0, 'resubmitted' => 0, 'pruned' => 0, 'reported' => 0, 'withdrawn' => 0);
		// First and whatever the switch (A8): one DELETE of finished rows only, so nothing a
		// switched-off extension keeps waiting (queued, pending, received) is touched.
		$done['pruned'] = $this->store->prune($now - self::RETENTION_S);
		// Also whatever the switch: a report, text included, is forgotten 30 days after it was
		// queued (A8), and a withdrawal of consent is sent and sent again until the gateway
		// confirms it (R6; F3 holds back submitting, not taking consent back).
		// Each in a block of its own (F6): a failing prune never holds back a withdrawal.
		try
		{
			$done['pruned'] += $this->reports->prune($now - self::RETENTION_S);
		}
		catch (\Throwable $e)
		{
			$this->forum->log_failure('prune', 0);
		}
		try
		{
			// The open withdrawals that can never do anything: counted in the error log, by
			// scope only (never a key, a fingerprint or an id).
			foreach ($this->reports->drop_undeliverable($now - self::RETENTION_S) as $scope => $count)
			{
				if ($count > 0)
				{
					$this->forum->log_withdrawals_dropped($count, $scope);
				}
			}
		}
		catch (\Throwable $e)
		{
			$this->forum->log_failure('drop', 0);
		}
		try
		{
			// A consent that is off without the settings page is taken back too; a withdrawal of
			// a replaced key that covers nothing ends.
			$void = $this->sender->prepare_withdrawals(self::RETENTION_S);
			if ($void > 0)
			{
				$this->forum->log_withdrawals_void($void);
			}
		}
		catch (\Throwable $e)
		{
			$this->forum->log_failure('withdraw', 0);
		}
		$done['withdrawn'] = $this->send_withdrawals();
		if (!$this->settings->enabled())
		{
			return $done;
		}

		// Row by row: one that fails is logged (step and post id only) and the others go on.
		foreach ($this->store->received(self::BATCH) as $row)
		{
			try
			{
				$done['applied'] += ($this->applier->apply((int) $row['post_id'], $now) !== null) ? 1 : 0;
			}
			catch (\Throwable $e)
			{
				$this->forum->log_failure('apply', (int) $row['post_id']);
			}
		}

		foreach ($this->store->overdue($now - $this->settings->timeout_seconds(), self::BATCH) as $row)
		{
			try
			{
				$done['timed_out'] += ($this->applier->fail($row, pending_store::VERDICT_TIMEOUT, '', $now) !== null) ? 1 : 0;
			}
			catch (\Throwable $e)
			{
				$this->forum->log_failure('timeout', (int) $row['post_id']);
			}
		}

		if ($this->settings->is_ready())
		{
			$due = $this->store->due($now, self::BATCH);
			$this->submitter->submit($due, $now);
			$done['resubmitted'] = count($due);
			try
			{
				$done['reported'] = $this->sender->send_reports();
			}
			catch (\Throwable $e)
			{
				$this->forum->log_failure('report', 0);
			}
			if ($this->sender->text_left())
			{
				// A withdrawal queued while a text was on its way waited for it, and maybe no
				// later run comes: the extension may have been disabled meanwhile (R7).
				$done['withdrawn'] += $this->send_withdrawals();
			}
		}

		return $done;
	}

	/**
	 * Sends the due withdrawals of consent; a failure is logged and stops nothing (F6).
	 *
	 * @return int How many were confirmed.
	 */
	protected function send_withdrawals()
	{
		try
		{
			return $this->sender->send_withdrawals();
		}
		catch (\Throwable $e)
		{
			$this->forum->log_failure('withdraw', 0);
			return 0;
		}
	}
}
