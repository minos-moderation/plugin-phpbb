<?php

namespace minos\moderation\tests\Report;

use minos\moderation\controller\acp;
use minos\moderation\ext;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\Extension;
use minos\moderation\tests\Fake\FormRequest;
use minos\moderation\tests\Fake\MemoryTemplate;
use minos\moderation\tests\Fake\RecordingTransport;

/**
 * Rules R6 (a withdrawal is kept and sent again until a `200`, also with the plugin off, over
 * a restart and a failing row) and R7 (everything is withdrawn before the data goes).
 */
final class WithdrawalTest extends ReportCase
{
	public function testSwitchingTheConsentOffQueuesAWithdrawalOfEverythingAndDeletesWaitingTexts(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		self::assertNotSame('', $this->reports($id)[0]['assessed_text']);

		$this->saveSettings(array('minos_consent' => '0'));

		self::assertFalse($this->board->settings->consent());
		self::assertSame('', $this->reports($id)[0]['assessed_text'], 'the text a pending report holds goes with the withdrawal');
		$open = $this->board->report_queue->open_withdrawals();
		self::assertCount(1, $open);
		self::assertSame(array('all', ''), array(array_values($open)[0]['scope'], array_values($open)[0]['item_id']));
	}

	public function testSwitchingTheConsentOnQueuesNothingAndAFormWithoutItLeavesItOff(): void
	{
		$this->saveSettings(array('minos_consent' => '1'));
		self::assertTrue($this->board->settings->consent());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());

		$this->saveSettings(array('minos_consent' => '0'));
		$this->saveSettings(array('minos_consent' => '0'));
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'once: only the change is a withdrawal');
	}

	public function testTheWithdrawalIsExactlyWszystkieTrueAndIsConfirmedByA200(): void
	{
		$this->board->reporter->withdraw_all(time());

		$this->cron();

		$sent = $this->sentWithdrawals();
		self::assertCount(1, $sent);
		self::assertSame(array('wszystkie' => true), $sent[0]['body']);
		self::assertSame(Board::KEY, $sent[0]['request']['headers']['X-Gateway-Key']);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		$this->cron(time() + 7200);
		self::assertCount(1, $this->sentWithdrawals(), 'a 200 is final');
	}

	public function testOneReportedPostCanBeTakenOutOfReviewById(): void
	{
		$this->board->reporter->withdraw_one('phpbb:42', time());

		$this->cron();

		self::assertSame(array('id' => 'phpbb:42'), $this->sentWithdrawals()[0]['body']);
	}

	/**
	 * @return array<string,array{0:int|null,1:string,2:int}>
	 */
	public function answersThatLeaveTheConsentStanding(): array
	{
		return array(
			'429 limit_wycofan_klucza'   => array(429, 'limit_wycofan_klucza', 45),
			'502 wycofanie_nieudane'     => array(502, 'wycofanie_nieudane', 20),
			'503 wycofanie_niedostepne'  => array(503, 'wycofanie_niedostepne', 600),
			'503 licznik_niedostepny'    => array(503, 'licznik_niedostepny', 30),
			'another 5xx'                => array(500, 'blad', 10),
			'a 408'                      => array(408, 'przekroczony_czas', 10),
		);
	}

	/**
	 * @dataProvider answersThatLeaveTheConsentStanding
	 */
	public function testAWithdrawalIsSentAgainAfterPonowZaSUntilA200(int $status, string $code, int $wait): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->gateway->refuse($status, $code, $wait);
		$this->gateway->refuse($status, $code, $wait);
		$now = time();

		$this->cron($now);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		$this->cron($now + $wait - 1);
		self::assertCount(1, $this->sentWithdrawals(), 'not before ponow_za_s');
		$this->cron($now + $wait + 1);
		self::assertCount(2, $this->sentWithdrawals());
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'still not confirmed');
		$this->cron($now + 2 * $wait + 5);

		self::assertCount(3, $this->sentWithdrawals());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'the 200 ended it');
		self::assertSame($this->sentWithdrawals()[0]['body'], $this->sentWithdrawals()[2]['body']);
	}

	public function testNoAnswerAtAllIsRetriedWithTheDoublingPause(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->gateway->script[] = null;
		$this->gateway->script[] = null;
		$now = time();

		$this->cron($now);
		$this->cron($now + 61);
		self::assertCount(2, $this->sentWithdrawals());
		$this->cron($now + 61 + 100);
		self::assertCount(2, $this->sentWithdrawals(), 'the second pause is 120 s');
		$this->cron($now + 61 + 121);
		self::assertCount(3, $this->sentWithdrawals());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
	}

	public function testA4xxOtherThan429IsToldToTheAdministratorAndStaysQueued(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->gateway->refuse(401, 'brak_klucza');
		$now = time();

		$this->cron($now);

		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'never dropped');
		self::assertSame('brak_klucza', $this->board->settings->last_error()['code']);
		self::assertCount(1, $this->board->log->of('LOG_MINOS_GATEWAY_REFUSED'));
		self::assertCount(1, $this->sentWithdrawals());

		// The configuration is mended: it goes, and is confirmed.
		$this->cron($now + 3601);
		self::assertCount(2, $this->sentWithdrawals());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertNull($this->board->settings->last_error(), 'and the refusal is over');
	}

	public function testASwitchedOffPluginStillSendsItButNoReport(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->board->reporter->withdraw_all(time());
		$this->board->configure(array(settings::ENABLED => 0));

		$this->cron();

		self::assertCount(1, $this->sentWithdrawals(), 'F3 holds back submitting, not taking consent back');
		self::assertSame(array(), $this->sentReports(), 'a waiting report is kept, not sent');
		self::assertSame('queued', $this->reports($id)[0]['status']);
	}

	/**
	 * A withdrawal nobody confirms is in the error log without anyone looking for it: once per
	 * reason, not at every retry, and with no key.
	 */
	public function testAnUnconfirmedWithdrawalIsLoggedOncePerReason(): void
	{
		$this->board->reporter->withdraw_all($now = time());
		$codes = function (): array {
			return array_column(array_column($this->board->log->of('LOG_MINOS_WITHDRAWAL_UNCONFIRMED'), 'data'), 0);
		};
		foreach (array(503, 503, 500) as $i => $status)
		{
			$this->gateway->refuse($status, $status === 503 ? 'magazyn_niedostepny' : 'blad_serwera');
			$this->cron($now + $i * 7200);
		}

		self::assertSame(array('magazyn_niedostepny', 'blad_serwera'), $codes());
		self::assertStringNotContainsString(Board::KEY, serialize($this->board->log));
	}

	public function testAWithdrawalNeedsNoWebhookSecretOnlyTheKey(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->board->configure(array(settings::ENABLED => 0), array(settings::WEBHOOK_SECRET => ''));

		$this->cron();

		self::assertCount(1, $this->sentWithdrawals());

		$this->board->report_queue->mark_relayed(1, time(), $this->board->settings->key_fingerprint());
		$this->board->reporter->withdraw_all(time());
		$this->board->configure(array(), array(settings::API_KEY => ''));
		$this->cron(time() + 5);
		self::assertCount(1, $this->sentWithdrawals(), 'without a key nothing can be sent, and nothing is dropped');
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
	}

	public function testAWithdrawalSurvivesARestart(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'minos');
		try
		{
			$first = Board::open($file, new RecordingTransport());
			$first->reporter->withdraw_all(time());
			unset($first);

			$gateway = new RecordingTransport();
			$second = Board::open($file, $gateway, false);
			$sweeper = $second->sweeper();
			$sweeper->sweep(time());

			self::assertCount(1, $gateway->to('/api/v1/b2b/zgloszenia/wycofanie'));
			self::assertSame(array(), $second->report_queue->open_withdrawals());
		}
		finally
		{
			@unlink($file);
		}
	}

	public function testAFailingWithdrawalNeverStopsTheLoopOrTheRest(): void
	{
		$this->board->reporter->withdraw_one('phpbb:1', time());
		$this->board->reporter->withdraw_one('phpbb:2', time());
		$this->gateway->script[] = static function () {
			throw new \RuntimeException('a transport that fails');
		};

		$this->cron();

		self::assertCount(1, $this->board->log->of('LOG_MINOS_ROW_FAILED'));
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'the second one went on');
		$this->cron(time() + report_store::STALE_S + 5);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'sent again once its request is given up');
	}

	public function testAWithdrawalWaitsForAReportCarryingATextThatIsInFlight(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$now = time();
		$this->onItsWay($id, $now);
		$this->board->reporter->withdraw_all($now);

		$this->cron($now + 5);
		self::assertSame(array(), $this->sentWithdrawals(), 'a text may still be on its way');

		// The request never came back: once stale, the report is sent again (without a text:
		// the withdrawal deleted it) and the withdrawal goes.
		$this->cron($now + report_store::STALE_S + 5);
		self::assertCount(1, $this->sentWithdrawals());
	}

	public function testAWithdrawalQueuedWhileATextWasOnItsWayGoesRightAfterItInTheSameRun(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$board = $this->board;
		$now = time();
		// The consent is taken back while the report's request is in the gateway's hands.
		$this->gateway->script[] = static function () use ($board, $now) {
			$board->another_process()->reporter->withdraw_all($now);
			return self::counted();
		};

		$this->cron($now);

		self::assertSame(array("REP(phpbb:{$id}+TEXT)", 'WD(all)'), $this->trace(), 'no later run is needed: the extension may be disabled by then');
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $this->board->report_queue->relayed());
	}

	/**
	 * The withdrawal was even confirmed while the text was on its way (its request outlived the
	 * time a report counts as in flight): the item is withdrawn again after the report's answer.
	 */
	public function testAWithdrawalConfirmedWhileATextWasOnItsWayIsAskedForAgain(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$queue = $this->board->report_queue;
		$fp = $this->board->settings->key_fingerprint();
		$this->gateway->script[] = static function () use ($queue, $fp) {
			$queue->queue_withdrawal(report_store::ALL, '', time(), $fp);
			$queue->finish_withdrawal($queue->open_withdrawal_of_everything($fp), time(), $fp, $queue->covered_now($fp));
			return self::counted();
		};

		$this->cron();

		self::assertSame(array("REP(phpbb:{$id}+TEXT)", "WD(phpbb:{$id})"), $this->trace());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
	}

	public function testAConfirmedWithdrawalIsForgottenAfterThirtyDaysAnUnconfirmedOneNotForItsAge(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->gateway->refuse(503, 'wycofanie_niedostepne', 30);
		$this->cron();
		$this->board->reporter->withdraw_one('phpbb:3', time());

		$this->cron(time() + 40);
		$this->cron(time() + 31 * 86400);

		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'both confirmed by then');
		self::assertSame(0, $this->rows('phpbb_minos_withdrawals'), 'confirmed rows go after 30 days');
		$this->board->report_queue->mark_relayed(1, time(), $this->board->settings->key_fingerprint());
		$this->board->reporter->withdraw_all(time());
		$this->board->configure(array(), array(settings::API_KEY => ''));
		$this->cron(time() + 365 * 86400);
		self::assertSame(1, $this->rows('phpbb_minos_withdrawals'), 'one not confirmed stays, whatever its age');
	}

	public function testUninstallingWithdrawsEverythingOnceAndNeverBlocksOnTheNetwork(): void
	{
		$gateway = new RecordingTransport();
		$extension = new Extension($this->board, $gateway);

		self::assertFalse($extension->purge_step(false));

		$sent = $gateway->to('/api/v1/b2b/zgloszenia/wycofanie');
		self::assertCount(1, $sent);
		self::assertSame(array('wszystkie' => true), $sent[0]['body']);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'confirmed before the data goes');
		self::assertSame(array(), $this->board->log->of('LOG_GENERAL_ERROR'));
		self::assertSame(array(), $extension->template->vars);

		// The network fails: the uninstall goes on, and what could not be sent stays queued.
		$gateway->script[] = null;
		self::assertFalse($extension->purge_step(false));
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		// Only the first step does it.
		self::assertFalse($extension->purge_step(ext::LEFT));
		self::assertFalse($extension->purge_step(ext::WITHDRAWN));
		self::assertCount(2, $gateway->to('/api/v1/b2b/zgloszenia/wycofanie'));
	}

	public function testDisablingTheExtensionAttemptsTheWithdrawalToo(): void
	{
		$this->consent(true);
		$gateway = new RecordingTransport();

		self::assertFalse((new Extension($this->board, $gateway))->disable_step(false));

		self::assertCount(1, $gateway->to('/api/v1/b2b/zgloszenia/wycofanie'));
	}

	public function testDisablingWithNothingToTakeBackAsksNothing(): void
	{
		$gateway = new RecordingTransport();
		$extension = new Extension($this->board, $gateway);

		self::assertFalse($extension->disable_step(false));

		self::assertSame(array(), $gateway->requests, 'no consent, no text on record, no withdrawal open');
		self::assertSame(array(), $this->board->log->of('LOG_GENERAL_ERROR'));
	}

	public function testWithoutAKeyTheUninstallJustGoesOnAndWithoutATableItStillAsks(): void
	{
		$gateway = new RecordingTransport();
		$this->board->configure(array(), array(settings::API_KEY => ''));
		$extension = new Extension($this->board, $gateway);
		self::assertFalse($extension->purge_step(false));
		self::assertSame(array(), $gateway->requests);
		self::assertSame(array(), $this->board->log->of('LOG_GENERAL_ERROR'), 'no key, nothing on record: nothing is left');

		$this->board->db->pdo->exec('DROP TABLE phpbb_minos_withdrawals');
		$this->board->configure(array(), array(settings::API_KEY => Board::KEY));
		self::assertFalse($extension->purge_step(false), 'a missing table is no reason to block');
		self::assertSame(array('wszystkie' => true), $gateway->to('/api/v1/b2b/zgloszenia/wycofanie')[0]['body'], 'nor to keep silent');
	}

	private function rows(string $table): int
	{
		return (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
	}

	/**
	 * The ACP form, saved with the fields a test names over the board's current settings.
	 *
	 * @param array<string,string> $fields
	 * @return void
	 */
	private function saveSettings(array $fields): void
	{
		$fields += array(
			'minos_enabled'     => '1',
			'minos_gateway_url' => Board::GATEWAY,
			'minos_profile'     => 'forum_adult',
			'minos_fail_mode'   => 'fail-closed',
			'minos_timeout_min' => '20',
			'minos_censored'    => 'publish',
			'minos_blocked'     => 'hold',
			'submit'            => '1',
		);
		$helper = new \phpbb\controller\helper();
		$controller = new acp($this->board->settings, $this->board->store, $this->board->forum, $this->board->reporter, $this->board->report_queue, $this->board->settings_reader,
			new FormRequest($fields), new MemoryTemplate(), $this->board->language, $this->board->log, $this->board->user, $helper, './', 'php');
		$controller->display('index.php?i=1');
	}
}
