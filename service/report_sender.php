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
 * A report is built when it is sent: its labels are the ones stored with it, and its text
 * goes only if the consent is on NOW (R3) and the stored text is still the text that was
 * assessed (A1, its digest). What an answer means (R4):
 *
 * - `200` is final. `odrzucone` is told to the administrator (the consented text is lost, and
 *   never sent again); `wylaczone`, `bez_tresci` and `przekazane` are no error;
 * - `429`, `502`, any other `5xx`, `408` and no answer at all keep the SAME report, sent again
 *   after `ponow_za_s`, else after a pause that starts at a minute, doubles and stops at an
 *   hour (F5a); a run stops after the first such answer;
 * - any other `4xx` and `3xx` is a configuration error (F5b): the code goes to the error log
 *   and the ACP, and the report is never sent again.
 *
 * A withdrawal is never dropped (R6): the same retries, until a `200`; a `4xx` other than
 * `429` is logged and told to the administrator, and the withdrawal stays queued (tried again
 * hourly) until the configuration is mended. A withdrawal is sent only under the key it was
 * queued for (a fingerprint of it is stored, never the key): under another key it stays open. It waits for a report that carries a text and is
 * in flight, and when such a report is answered after a withdrawal that covers it, the
 * withdrawal of its id is queued again, so a text never outlives its consent at the review.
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

	/** @var settings */
	protected $settings;

	/** @var report_store */
	protected $reports;

	/** @var transport_interface */
	protected $transport;

	/** @var forum|null The error log; null where no board service exists (an uninstall). */
	protected $forum;

	/**
	 * @param settings            $settings  The administrator's settings.
	 * @param report_store        $reports   The queues.
	 * @param transport_interface $transport HTTP.
	 * @param forum|null          $forum     The error log.
	 */
	public function __construct(settings $settings, report_store $reports, transport_interface $transport, ?forum $forum = null)
	{
		$this->settings = $settings;
		$this->reports = $reports;
		$this->transport = $transport;
		$this->forum = $forum;
	}

	/**
	 * Sends the due reports. The caller does it only while the extension is switched on (F3)
	 * and can submit.
	 *
	 * @param int $now Unix seconds.
	 * @return int How many reports were answered with a `200`.
	 */
	public function send_reports($now)
	{
		$done = 0;
		foreach ($this->reports->due_reports($now, self::BATCH) as $report)
		{
			try
			{
				$result = $this->send_report($report, $now);
			}
			catch (\Throwable $e)
			{
				// F6: logged by its step and id; the others go on.
				$this->log_failure('report', (int) $report['report_id']);
				continue;
			}
			if ($result === 1)
			{
				$done++;
			}
			else if ($result === 0)
			{
				// The gateway asked to wait: no further report in this run.
				break;
			}
		}
		return $done;
	}

	/**
	 * Sends the due withdrawals, whatever the switch (R6), unless a report with a text is in
	 * flight.
	 *
	 * @param int  $now   Unix seconds.
	 * @param bool $force Send even while such a report is in flight (an uninstall: the queue dies
	 *     with its table, so waiting is no option).
	 * @return int How many withdrawals were confirmed.
	 */
	public function send_withdrawals($now, $force = false)
	{
		if (!$this->settings->can_call() || (!$force && $this->reports->text_in_flight($now)))
		{
			return 0;
		}
		$done = 0;
		$fingerprint = $this->settings->key_fingerprint();
		foreach ($this->reports->due_withdrawals($now, self::BATCH) as $withdrawal)
		{
			if ((string) $withdrawal['key_fp'] !== '' && !hash_equals((string) $withdrawal['key_fp'], $fingerprint))
			{
				// A key withdraws only the reports it sent: under another key the gateway would
				// confirm a withdrawal that takes nothing back. It stays open, and the ACP says so.
				continue;
			}
			try
			{
				$result = $this->send_withdrawal($withdrawal, $now);
			}
			catch (\Throwable $e)
			{
				$this->log_failure('withdraw', (int) $withdrawal['withdrawal_id']);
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
		}
		return $done;
	}

	/**
	 * One report.
	 *
	 * @param array<string,mixed> $report A queued report.
	 * @param int                 $now    Unix seconds.
	 * @return int 1 counted, 0 the gateway asks to wait, -1 refused for good.
	 */
	protected function send_report(array $report, $now)
	{
		// R3: the consent is read now, not when the report was queued; and a text that is not
		// the one assessed (its digest) never goes.
		$text = (string) $report['assessed_text'];
		$with_text = ($text !== '' && $this->settings->consent() && hash_equals((string) $report['text_md5'], md5($text)));
		if ($text !== '' && !$with_text)
		{
			$this->reports->clear_text((int) $report['report_id']);
		}
		$body = array(
			'id'       => (string) $report['item_id'],
			'wersja'   => ((string) $report['wersja'] !== '') ? (string) $report['wersja'] : null,
			'zwrocona' => array(
				'kwalifikacja' => (string) $report['from_label'],
				'kategoria'    => ((string) $report['from_category'] !== '') ? (string) $report['from_category'] : null,
			),
			'poprawna' => array('kwalifikacja' => (string) $report['to_label'], 'kategoria' => null),
			'profil'   => ((string) $report['profile'] !== '') ? (string) $report['profile'] : $this->settings->profile(),
		);
		if ($with_text)
		{
			$body['zgoda'] = true;
			$body['tekst'] = $text;
		}
		$id = (int) $report['report_id'];
		// Recorded before the request leaves: a restart finds the report in flight.
		$this->reports->mark_sending($id, $now, $with_text, $this->settings->key_fingerprint());

		list($status, $data, $code, $wait) = $this->post(self::REPORT_PATH, $body);
		if ($status === 200)
		{
			$outcome = (is_array($data) && isset($data['przekazanie']) && in_array($data['przekazanie'], self::OUTCOMES, true)) ? $data['przekazanie'] : '';
			$this->reports->finish_report($id, $outcome, $now);
			if ($outcome === 'odrzucone')
			{
				// Counted, but the review refused the text for good: the administrator is told.
				$this->settings->record_text_lost($now);
			}
			if ($with_text && $this->reports->withdrawn_since((string) $report['item_id'], (int) $now))
			{
				// A withdrawal was queued while the text was on its way.
				$this->reports->queue_withdrawal(report_store::ONE, (string) $report['item_id'], $now, $this->settings->key_fingerprint());
			}
			return 1;
		}
		if ($this->retryable($status))
		{
			$this->reports->mark_retry($id, $now + $this->pause($wait, (int) $report['attempts']), $code);
			return 0;
		}
		// A wrong request: a configuration error, never resent (F5b).
		$this->settings->record_error((int) $status, $code, $now);
		if ($this->forum !== null)
		{
			$this->forum->log_refusal((int) $status, $code);
		}
		$this->reports->refuse_report($id, $code, $now);
		return -1;
	}

	/**
	 * One withdrawal.
	 *
	 * @param array<string,mixed> $withdrawal A queued withdrawal.
	 * @param int                 $now        Unix seconds.
	 * @return int 1 confirmed, 0 the gateway asks to wait, -1 a configuration error.
	 */
	protected function send_withdrawal(array $withdrawal, $now)
	{
		$body = ($withdrawal['scope'] === report_store::ONE) ? array('id' => (string) $withdrawal['item_id']) : array('wszystkie' => true);
		list($status, , $code, $wait) = $this->post(self::WITHDRAWAL_PATH, $body);
		$id = (int) $withdrawal['withdrawal_id'];
		if ($status === 200)
		{
			$this->reports->finish_withdrawal($id, $now);
			return 1;
		}
		if ($this->retryable($status))
		{
			$this->reports->mark_withdrawal_retry($id, $now + $this->pause($wait, (int) $withdrawal['attempts']), $code);
			return 0;
		}
		// Not cured by sending again: told to the administrator, who can still take the consent
		// back at the review by hand. It stays queued and is tried again every hour, until the
		// configuration is mended.
		$this->settings->record_error((int) $status, $code, $now);
		if ($this->forum !== null)
		{
			$this->forum->log_refusal((int) $status, $code);
		}
		$this->reports->mark_withdrawal_retry($id, $now + submitter::MAX_BACKOFF_S, $code);
		return -1;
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
	 * @param string              $path The route.
	 * @param array<string,mixed> $body The request body.
	 * @return array{0:int|null,1:mixed,2:string,3:int|null} The status (null: no answer), the
	 *     decoded body, the code (the gateway's `kod`, else a label) and `ponow_za_s`.
	 */
	protected function post($path, array $body)
	{
		$answer = $this->transport->post($this->settings->gateway_url() . $path, array(
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'X-Gateway-Key' => $this->settings->api_key(),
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
