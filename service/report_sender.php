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

use minos\moderation\platform\forum;

/**
 * Sends the two durable queues to the gateway: wrong-verdict reports
 * (`POST /api/v1/b2b/zgloszenia`) and withdrawals of consent
 * (`POST /api/v1/b2b/zgloszenia/wycofanie`), by the plugins' shared rules R2-R6 of
 * client-php's `docs/plugin-behaviour.md`.
 *
 * A report is taken by a claim and built when it is sent: its labels are the ones stored with
 * it, and its text goes only if the consent is on NOW (R3, read from the database after the
 * claim, {@see settings_reader}) and the stored text is still the text that was assessed (A1,
 * its digest). What an answer means (R4):
 *
 * - `200` is final. `odrzucone` is told to the administrator (the consented text is lost, and
 *   never sent again); `wylaczone`, `bez_tresci` and `przekazane` are no error;
 * - `429`, `502`, any other `5xx`, `408` and no answer at all keep the SAME report, sent again
 *   after `ponow_za_s`, else after a pause that starts at a minute, doubles and stops at an
 *   hour (F5a); a run stops after the first such answer;
 * - any other `4xx` and `3xx` is a configuration error (F5b): the code goes to the error log
 *   and the ACP, and the report is never sent again.
 *
 * A text that left counts as relayed from the moment before its request, with an answer or
 * without one; only the gateway's own refusal, or an outcome that says so, takes that back.
 *
 * A withdrawal is not dropped while somebody can confirm it (R6): the same retries, until a `200` that says `wycofano`; a
 * `4xx` other than `429` is logged and told to the administrator, and the withdrawal stays
 * queued (tried again hourly) until the configuration is mended. A withdrawal is sent only under
 * the key it was queued for (a fingerprint of it is stored, never the key): under another key it
 * stays open. It waits for a report that carries a text and is in flight; the run that sent such
 * a text sends the withdrawals once more after it ({@see text_left}), because the extension may
 * have been disabled meanwhile and no later run come.
 *
 * The reports are sent only while the extension is switched on (F3), the withdrawals
 * whatever the switch: {@see \minos\moderation\cron\sweeper}.
 */
class report_sender
{
	/** The gateway's routes. */
	const REPORT_PATH = '/api/v1/b2b/zgloszenia';
	const WITHDRAWAL_PATH = '/api/v1/b2b/zgloszenia/wycofanie';

	/** The whole request's time limit. */
	const TIMEOUT_S = 10;

	/** Reports and withdrawals handled per run. */
	const BATCH = 20;

	/** What `przekazanie` may say. */
	const OUTCOMES = array('przekazane', 'bez_tresci', 'wylaczone', 'odrzucone');

	/** `przekazanie`: the text is not at the review. */
	const NOT_RELAYED = array('bez_tresci', 'wylaczone', 'odrzucone');

	/** @var settings */
	protected $settings;

	/** @var report_store */
	protected $reports;

	/** @var transport_interface */
	protected $transport;

	/** @var settings_reader */
	protected $reader;

	/** @var forum|null The error log; null where no board service exists (an uninstall). */
	protected $forum;

	/** @var int Seconds between the run's time and the clock. */
	protected $offset = 0;

	/** @var bool Whether this run sent a report with its text. */
	protected $text_left = false;

	/**
	 * @param settings            $settings  Where the refusals are recorded for the ACP.
	 * @param report_store        $reports   The queues.
	 * @param transport_interface $transport HTTP.
	 * @param settings_reader     $reader    The settings as they are now.
	 * @param forum|null          $forum     The error log.
	 */
	public function __construct(settings $settings, report_store $reports, transport_interface $transport, settings_reader $reader, ?forum $forum = null)
	{
		$this->settings = $settings;
		$this->reports = $reports;
		$this->transport = $transport;
		$this->reader = $reader;
		$this->forum = $forum;
	}

	/**
	 * A run begins.
	 *
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function start($now)
	{
		$this->offset = (int) $now - $this->clock();
		$this->text_left = false;
	}

	/**
	 * The time now, not when the run began: a run may have spent minutes on other requests, and
	 * a claim dated by its beginning would look dead to another run.
	 *
	 * @return int Unix seconds.
	 */
	protected function now()
	{
		return $this->clock() + $this->offset;
	}

	/**
	 * @return int The clock (a seam for tests).
	 */
	protected function clock()
	{
		return time();
	}

	/**
	 * Whether this run sent a report with its text: then the withdrawals are due once more, one
	 * queued meanwhile waited for that text.
	 *
	 * @return bool
	 */
	public function text_left()
	{
		return $this->text_left;
	}

	/**
	 * Sends the due reports, until one answer asks to wait, or the extension is switched off or
	 * is being disabled. The caller does it only while the extension is switched on (F3) and can
	 * submit.
	 *
	 * @return int How many reports were answered with a `200`.
	 */
	public function send_reports()
	{
		$done = 0;
		$begun = $this->reader->read();
		foreach (array_keys($this->reports->due_reports($this->now(), self::BATCH)) as $id)
		{
			try
			{
				$result = $this->send_report($id, $begun);
			}
			catch (\Throwable $e)
			{
				// F6: logged by its step and id; the others go on.
				$this->log_failure('report', $id);
				continue;
			}
			if ($result === 1)
			{
				$done++;
			}
			else if ($result === 0)
			{
				// Wait: no further report in this run.
				break;
			}
		}
		return $done;
	}

	/**
	 * Before the withdrawals are sent, whatever the switch: a consent that is off without the
	 * settings page (a value changed or restored in the database) is taken back too, and so is what
	 * a key relayed that is not the forum's any more, with the consent on as well; the withdrawals
	 * of such a key that cover nothing end.
	 *
	 * @return int Withdrawals dropped because they cover nothing.
	 */
	public function prepare_withdrawals()
	{
		$live = $this->reader->read();
		if (!$live->consent())
		{
			$this->reports->withdraw_relayed($this->now());
		}
		else
		{
			$this->reports->withdraw_replaced($live->key_fingerprint(), $this->now());
		}
		return $this->reports->drop_void($live->key_fingerprint());
	}

	/**
	 * Follows the withdrawals of a key the forum does not have any more: tells when one is found,
	 * and ends it, unconfirmed and told, 30 days later (R6). A refusal of such a key is forgotten.
	 * Not part of {@see prepare_withdrawals}, which also runs on the tables of an earlier version.
	 *
	 * @return void
	 */
	public function follow_replaced_keys()
	{
		$live = $this->reader->read();
		$fingerprint = $live->key_fingerprint();
		$this->settings->forget_refusal_of_another_key($live);
		$waiting = $this->reports->mark_replaced($fingerprint, $this->now());
		if ($waiting > 0 && $this->forum !== null)
		{
			$this->forum->log_withdrawals_waiting($waiting);
		}
		$this->tell_ended($this->reports->end_replaced($fingerprint, $this->now() - report_store::END_S));
	}

	/**
	 * Tells that withdrawals ended unconfirmed: in the error log, by scope only (never a key, a
	 * fingerprint or an id), and on every ACP page until the settings are saved.
	 *
	 * @param array<string,int> $ended Rows by scope.
	 * @return void
	 */
	protected function tell_ended(array $ended)
	{
		foreach (array_filter($ended) as $scope => $count)
		{
			$this->settings->record_withdrawal_ended($this->now());
			if ($this->forum !== null)
			{
				$this->forum->log_withdrawals_dropped($count, $scope);
			}
		}
	}

	/**
	 * Sends the due withdrawals, whatever the switch (R6), unless a report with a text is in
	 * flight.
	 *
	 * @return int How many withdrawals were confirmed.
	 */
	public function send_withdrawals()
	{
		$live = $this->reader->read();
		if (!$live->can_call())
		{
			return 0;
		}
		$done = 0;
		// A key withdraws only the reports it sent: under another key the gateway would confirm a
		// withdrawal that takes nothing back. Such a withdrawal is not due (it stays open, the ACP
		// says so, and it never fills the batch).
		foreach ($this->reports->due_withdrawals($this->now(), self::BATCH, $live->key_fingerprint()) as $id => $withdrawal)
		{
			if ($this->reports->text_in_flight($this->now()))
			{
				break;
			}
			if (!$this->reports->claim_withdrawal($id, $this->now()))
			{
				// Taken by another run, or ended with a withdrawal of everything.
				continue;
			}
			try
			{
				$now = $this->reader->read();
				if ($now->key_fingerprint() !== $live->key_fingerprint() || $now->gateway_url() !== $live->gateway_url())
				{
					// Another key or gateway meanwhile (R5): the next run begins with it.
					$this->reports->release_withdrawal($withdrawal);
					break;
				}
				$result = $this->send_withdrawal($withdrawal, $live, false);
			}
			catch (\Throwable $e)
			{
				$this->log_failure('withdraw', $id);
				continue;
			}
			if ($result === 1)
			{
				$done++;
			}
			else if ($result === 0)
			{
				break;
			}
			else
			{
				$this->tell_ended($this->reports->end_refused($id, $this->now() - report_store::END_S));
			}
		}
		return $done;
	}

	/**
	 * Asks for the queued withdrawal of everything under the current key now, due or not and
	 * before any other, even while a report with a text is in flight: the extension is being
	 * disabled or deleted, and no later run may come. A confirmation does not cover that text, so
	 * it is asked for once more when the text has been answered meanwhile, and stays open when it
	 * has not (the run that sent the text then asks again, {@see text_left}).
	 *
	 * @return void
	 */
	public function withdraw_now()
	{
		$live = $this->reader->read();
		for ($try = 0; $try < 2; $try++)
		{
			$withdrawal = $this->reports->open_withdrawal_of_everything($live->key_fingerprint());
			if ($withdrawal === null || !$this->reports->claim_withdrawal((int) $withdrawal['withdrawal_id'], $this->now(), true))
			{
				return;
			}
			$in_flight = $this->reports->text_in_flight($this->now());
			$this->send_withdrawal($withdrawal, $live, $in_flight);
			if (!$in_flight || $this->reports->text_in_flight($this->now()))
			{
				return;
			}
		}
	}

	/**
	 * Asks for the withdrawal of everything once, with no queue: its tables are missing or gone.
	 *
	 * @param settings $live The settings.
	 * @return bool Whether the gateway confirmed it.
	 */
	public function withdraw_unrecorded(settings $live)
	{
		list($status, $data) = $this->post($live, self::WITHDRAWAL_PATH, array('wszystkie' => true));
		return self::confirmed($status, $data);
	}

	/**
	 * One report.
	 *
	 * The order guards the consent. The report is claimed and marked as on its way with its text
	 * first, so a withdrawal queued from then on waits for it; only then are the row, the switch,
	 * the key and the consent read from the database. A text deleted, a consent withdrawn, a key
	 * replaced or an extension switched off before that moment is seen here; after it, the
	 * withdrawal is sent after this request.
	 *
	 * @param int      $id    The report.
	 * @param settings $begun The settings when the run's reports began.
	 * @return int 1 counted, 0 stop the run, -1 refused for good, or taken or deleted meanwhile.
	 */
	protected function send_report($id, settings $begun)
	{
		$started = $this->now();
		if (!$this->reports->claim_report($id, $started))
		{
			return -1;
		}
		$report = $this->reports->report($id);
		if ($report === null)
		{
			return -1;
		}
		$live = $this->reader->read();
		$fingerprint = $live->key_fingerprint();
		if (!$live->is_ready() || $live->leaving() > 0
			|| $fingerprint !== $begun->key_fingerprint() || $live->gateway_url() !== $begun->gateway_url())
		{
			// Switched off, being disabled, or another key or gateway meanwhile: it waits (F3, R7).
			$this->reports->release_report($id, $started);
			return 0;
		}
		// R3: the consent is the one of now, not of when the report was queued; and a text that is
		// not the one assessed (its digest) never goes.
		$text = (string) $report['assessed_text'];
		$with_text = ($text !== '' && $live->consent() && hash_equals((string) $report['text_md5'], md5($text)));
		if ($text !== '' && !$with_text)
		{
			$this->reports->clear_text($id, $started);
		}
		$body = array(
			'id'       => (string) $report['item_id'],
			'wersja'   => ((string) $report['wersja'] !== '') ? (string) $report['wersja'] : null,
			'zwrocona' => array(
				'kwalifikacja' => (string) $report['from_label'],
				'kategoria'    => ((string) $report['from_category'] !== '') ? (string) $report['from_category'] : null,
			),
			'poprawna' => array('kwalifikacja' => (string) $report['to_label'], 'kategoria' => null),
			'profil'   => ((string) $report['profile'] !== '') ? (string) $report['profile'] : $live->profile(),
		);
		if ($with_text)
		{
			$body['zgoda'] = true;
			$body['tekst'] = $text;
			// Before the request: with no answer the text counts as relayed.
			$this->reports->mark_relayed($id, $started, $fingerprint);
			$this->text_left = true;
		}

		list($status, $data, $code, $wait) = $this->post($live, self::REPORT_PATH, $body);
		$outcome = ($status === 200 && is_array($data) && isset($data['przekazanie']) && in_array($data['przekazanie'], self::OUTCOMES, true)) ? $data['przekazanie'] : '';
		if ($with_text && !$this->reports->exists())
		{
			// "Delete data" took the tables while the text was on its way, so its own withdrawal
			// may have come before the text: this process is the last that can ask.
			$this->text_left = false;
			if (!$this->withdraw_unrecorded($live) && $this->forum !== null)
			{
				$this->forum->log_consent_left();
			}
			return 0;
		}
		if ($with_text)
		{
			$this->settle_text($report, $started, $fingerprint, $status, $code, $outcome);
		}
		if ($status === 200)
		{
			$this->settings->accepted(settings::ROUTE_REPORTS);
			if ($outcome !== '')
			{
				$this->settings->key_accepted($this->reader->read(), $live);
			}
			$this->reports->finish_report($id, $started, $outcome, $this->now());
			if ($outcome === 'odrzucone')
			{
				// Counted, but the review refused the text for good: the administrator is told.
				$this->settings->record_text_lost($this->now());
			}
			return 1;
		}
		if ($this->retryable($status))
		{
			$this->reports->mark_retry($id, $started, $this->now() + $this->pause($wait, (int) $report['attempts'] - 1), $code);
			return 0;
		}
		// A wrong request: a configuration error, never resent (F5b).
		$this->settings->record_error((int) $status, $code, $this->now(), settings::ROUTE_REPORTS, $this->reader->read(), $live);
		if ($this->forum !== null)
		{
			$this->forum->log_refusal((int) $status, $code);
		}
		$this->reports->refuse_report($id, $started, $code, $this->now());
		return -1;
	}

	/**
	 * What the answer says about a text that left. The gateway checks a report before it relays
	 * its text, so its own `4xx` relayed nothing, and neither did an outcome that says so; any
	 * other answer, and none, may have.
	 *
	 * @param array<string,mixed> $report      The report as it was claimed.
	 * @param int                 $started     The claim's moment.
	 * @param string              $fingerprint The fingerprint of the key it went under.
	 * @param int|null            $status      The status, null for no answer.
	 * @param string              $code        The gateway's code, or a label of the extension's own.
	 * @param string              $outcome     `przekazanie`, '' for none.
	 * @return void
	 */
	protected function settle_text(array $report, $started, $fingerprint, $status, $code, $outcome)
	{
		if (in_array($outcome, self::NOT_RELAYED, true) || self::refused_by_the_gateway($status, $code))
		{
			$this->reports->unmark_relayed($report, $started);
			return;
		}
		$this->reports->merge_relayed((int) $report['report_id'], $started, $fingerprint);
		if ($this->reports->withdrawn_since((string) $report['item_id'], $started))
		{
			// Withdrawn, and confirmed, while the text was on its way: it may have come after.
			$this->reports->mark_relayed((int) $report['report_id'], $started, $fingerprint);
			$this->reports->queue_withdrawal(report_store::ONE, (string) $report['item_id'], $this->now(), $fingerprint);
		}
	}

	/**
	 * One withdrawal, claimed by this run.
	 *
	 * @param array<string,mixed> $withdrawal A queued withdrawal, as it was before the claim.
	 * @param settings            $live       The settings it is sent under.
	 * @param bool                $in_flight  Whether a text is on its way: a confirmation does not
	 *     cover it, so the withdrawal stays open and is due at once.
	 * @return int 1 confirmed, 0 wait, -1 a configuration error.
	 */
	protected function send_withdrawal(array $withdrawal, settings $live, $in_flight)
	{
		$id = (int) $withdrawal['withdrawal_id'];
		$fingerprint = $live->key_fingerprint();
		$covered = $this->reports->covered_now($fingerprint);
		$body = ($withdrawal['scope'] === report_store::ONE) ? array('id' => (string) $withdrawal['item_id']) : array('wszystkie' => true);
		list($status, $data, $code, $wait) = $this->post($live, self::WITHDRAWAL_PATH, $body);
		if (self::confirmed($status, $data))
		{
			$this->settings->accepted(settings::ROUTE_WITHDRAWALS);
			$this->settings->key_accepted($this->reader->read(), $live);
			if ($in_flight)
			{
				// Due at any moment, not from now on: the run that sent the text takes it, by its own
				// clock, which may read an earlier second, and no later run may come.
				$this->reports->mark_withdrawal_retry($id, 0, report_store::ERROR_IN_FLIGHT, 200);
				return 0;
			}
			$this->reports->finish_withdrawal($withdrawal, $this->now(), $fingerprint, $covered);
			return 1;
		}
		if ($status === 200 || $this->retryable($status))
		{
			// A `200` without `wycofano` is not the gateway's (a proxy's page). Told once per reason,
			// not at every retry; the ACP says it for as long as it lasts.
			if ($this->forum !== null && $code !== (string) $withdrawal['error_code'])
			{
				$this->forum->log_withdrawal_unconfirmed($code);
			}
			$this->reports->mark_withdrawal_retry($id, $this->now() + $this->pause($wait, (int) $withdrawal['attempts']), $code);
			return 0;
		}
		// Not cured by sending again: told to the administrator, who can still take the consent
		// back at the review by hand. It stays queued and is tried again every hour, until the
		// configuration is mended.
		$this->settings->record_error((int) $status, $code, $this->now(), settings::ROUTE_WITHDRAWALS, $this->reader->read(), $live);
		if ($this->forum !== null)
		{
			$this->forum->log_refusal((int) $status, $code);
		}
		$this->reports->mark_withdrawal_retry($id, $this->now() + submitter::MAX_BACKOFF_S, $code, (int) $status, $this->now());
		return -1;
	}

	/**
	 * Whether an answer is the gateway's confirmation of a withdrawal.
	 *
	 * @param int|null $status The status.
	 * @param mixed    $data   The decoded body.
	 * @return bool
	 */
	protected static function confirmed($status, $data)
	{
		return $status === 200 && is_array($data) && isset($data['wycofano']) && $data['wycofano'] === true;
	}

	/**
	 * Whether an answer is a refusal of the gateway's own: a `4xx` with a code of its JSON, not
	 * one of a proxy or a firewall in the way.
	 *
	 * @param int|null $status The status, null for no answer.
	 * @param string   $code   The code, or a label of the extension's own.
	 * @return bool
	 */
	public static function refused_by_the_gateway($status, $code)
	{
		return $status >= 400 && $status < 500 && $code !== 'http_' . $status;
	}

	/**
	 * Whether the same request is worth sending again: a `429`, any `5xx`, a `408` and no
	 * answer at all (a `2xx` other than `200` is not a known answer either).
	 *
	 * @param int|null $status The status, null for no answer.
	 * @return bool
	 */
	protected function retryable($status)
	{
		return $status === null || $status === 429 || $status === 408 || $status >= 500 || ($status >= 200 && $status < 300);
	}

	/**
	 * Seconds to wait: the gateway's `ponow_za_s`, else a pause that starts at a minute,
	 * doubles and stops growing at an hour.
	 *
	 * @param int|null $retry_after `ponow_za_s`.
	 * @param int      $attempts    Attempts before this one.
	 * @return int
	 */
	protected function pause($retry_after, $attempts)
	{
		if ($retry_after !== null && $retry_after > 0)
		{
			return min(submitter::MAX_RETRY_AFTER_S, $retry_after);
		}
		return min(submitter::MAX_BACKOFF_S, submitter::FIRST_BACKOFF_S * (2 ** min(10, max(0, $attempts))));
	}

	/**
	 * One request.
	 *
	 * @param settings            $live The settings: the gateway and the key.
	 * @param string              $path The route.
	 * @param array<string,mixed> $body The request body.
	 * @return array{0:int|null,1:mixed,2:string,3:int|null} The status (null: no answer), the
	 *     decoded body, the code (the gateway's `kod`, else a label) and `ponow_za_s`.
	 */
	protected function post(settings $live, $path, array $body)
	{
		$answer = $this->transport->post($live->gateway_url() . $path, array(
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'X-Gateway-Key' => $live->api_key(),
		), (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), self::TIMEOUT_S);
		if ($answer === null)
		{
			return array(null, null, submitter::ERROR_NETWORK, null);
		}
		$status = (int) $answer['status'];
		$data = json_decode((string) $answer['body'], true);
		$error = (is_array($data) && isset($data['blad']) && is_array($data['blad'])) ? $data['blad'] : array();
		$code = (isset($error['kod']) && is_string($error['kod']) && preg_match('/^[a-z0-9_]{1,40}$/', $error['kod'])) ? $error['kod'] : '';
		if ($code === '')
		{
			$code = ($status >= 300 && $status < 400) ? submitter::ERROR_REDIRECT : 'http_' . $status;
		}
		$wait = (isset($error['ponow_za_s']) && is_int($error['ponow_za_s'])) ? $error['ponow_za_s'] : null;
		return array($status, $data, $code, $wait);
	}

	/**
	 * @param string $step    The step.
	 * @param int    $post_id The row's id.
	 * @return void
	 */
	protected function log_failure($step, $post_id)
	{
		if ($this->forum !== null)
		{
			$this->forum->log_failure($step, $post_id);
		}
	}
}
