<?php

namespace minos\moderation\tests\Report;

use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\ClockedSender;

/**
 * What another request changes while a cron run waits for the gateway: the consent, the switch,
 * the key, the row itself (rules R3, R5, R6). The other request is `Board::another_process()`:
 * its own copy of phpBB's configuration on the same database, run inside the run's HTTP call.
 */
final class OverlapTest extends ReportCase
{
	const KEY_B = 'wgb2b_nowy-klucz-B-0123456789abcdef0123456789';

	protected function tearDown(): void
	{
		ClockedSender::$ahead = 0;
	}

	/**
	 * Two reports with a text; the first one's request runs the given step before it is answered.
	 *
	 * @param callable $meanwhile What another request does, given its board.
	 * @return array{0:int,1:int} The posts.
	 */
	private function whileTheFirstIsSent(callable $meanwhile): array
	{
		$this->consent(true);
		$ids = array($this->wronglyBlocked(), $this->wronglyBlocked('Drugi testowy wpis o pogodzie.'));
		$this->gateway->script[] = function () use ($meanwhile) {
			$meanwhile($this->board->another_process());
			return self::counted();
		};
		$this->gateway->requests = array();
		return $ids;
	}

	public function testAConsentWithdrawnDuringARunStopsTheTextsThatWait(): void
	{
		list($first, $second) = $this->whileTheFirstIsSent(static function (Board $other) {
			$other->reporter->withdraw_all(time());
			$other->settings->set_consent(false);
		});

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first}+TEXT)", "REP(phpbb:{$second})", 'WD(all)'), $this->trace());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
	}

	public function testATextWithdrawnDuringARunIsNotSentThoughTheConsentIsOnAgain(): void
	{
		list($first, $second) = $this->whileTheFirstIsSent(static function (Board $other) {
			$other->reporter->withdraw_all(time());
			$other->settings->set_consent(false);
			$other->settings->set_consent(true);
		});

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first}+TEXT)", "REP(phpbb:{$second})", 'WD(all)'), $this->trace(), 'the row is read again: its text is gone');
	}

	public function testAConsentOffInTheDatabaseOnlyIsSeenDuringARun(): void
	{
		list($first, $second) = $this->whileTheFirstIsSent(static function (Board $other) {
			$other->settings->set_consent(false);
		});

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first}+TEXT)", "REP(phpbb:{$second})"), $this->trace());
		self::assertSame('', $this->reports($second)[0]['assessed_text']);
	}

	/**
	 * A report that goes on without its text holds none while it is on its way: a withdrawal asked
	 * for then need not wait for it.
	 */
	public function testAReportThatGoesWithoutItsTextHoldsNoneOnItsWay(): void
	{
		list(, $second) = $this->whileTheFirstIsSent(static function (Board $other) {
			$other->settings->set_consent(false);
		});
		$this->gateway->script[] = function () use ($second) {
			$report = $this->reports($second)[0];
			self::assertSame(array('sending', '', '0'), array($report['status'], $report['assessed_text'], $report['text_sent']));
			self::assertFalse($this->board->report_queue->text_in_flight(time()));
			return self::counted();
		};

		$this->cron();

		self::assertSame(array(), $this->board->log->of('LOG_MINOS_ROW_FAILED'));
		self::assertCount(2, $this->sentReports());
	}

	/**
	 * @return array<string,array{0:callable}>
	 */
	public static function changesThatStopTheRun(): array
	{
		return array(
			'switched off'          => array(static function (Board $other) {
				$other->config->set(settings::ENABLED, 0);
			}),
			'being disabled'        => array(static function (Board $other) {
				$other->settings->set_leaving(time());
			}),
			'another key'           => array(static function (Board $other) {
				$other->config_text->set(settings::API_KEY, self::KEY_B);
			}),
			'another gateway'       => array(static function (Board $other) {
				$other->config->set(settings::GATEWAY_URL, 'https://inna-brama.example');
			}),
		);
	}

	/**
	 * @dataProvider changesThatStopTheRun
	 */
	public function testARunStopsWhenTheExtensionTheKeyOrTheGatewayChanged(callable $change): void
	{
		list($first, $second) = $this->whileTheFirstIsSent($change);

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first}+TEXT)"), $this->trace());
		$report = $this->reports($second)[0];
		self::assertSame(array('queued', '0', '0'), array($report['status'], $report['attempts'], $report['text_sent']), 'given back as it was');
		self::assertNotSame('', $report['assessed_text']);
	}

	public function testOverlappingRunsSendEachReportOnce(): void
	{
		$first = $this->wronglyBlocked();
		$second = $this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$third = $this->wronglyBlocked('Trzeci testowy wpis o pogodzie.');
		$this->gateway->requests = array();
		$this->gateway->script[] = function () {
			$this->board->another_process()->sweeper()->sweep(time() + 1);
			return self::counted();
		};

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first})", "REP(phpbb:{$second})", "REP(phpbb:{$third})"), $this->trace());
	}

	public function testOfTwoRunsThatReadTheSameRowOneTakesIt(): void
	{
		$id = (int) $this->reports($this->wronglyBlocked())[0]['report_id'];
		$queue = $this->board->report_queue;
		$now = time();
		self::assertArrayHasKey($id, $queue->due_reports($now, 20));

		self::assertTrue($queue->claim_report($id, $now));
		self::assertFalse($queue->claim_report($id, $now));
		self::assertTrue($queue->claim_report($id, $now + report_store::STALE_S), 'the request never came back');
	}

	public function testOfTwoRunsThatReadTheSameWithdrawalOneTakesIt(): void
	{
		$this->board->reporter->withdraw_all(time());
		$queue = $this->board->report_queue;
		$id = (int) array_keys($queue->open_withdrawals())[0];

		self::assertTrue($queue->claim_withdrawal($id, time()));
		self::assertFalse($queue->claim_withdrawal($id, time()));
		self::assertTrue($queue->claim_withdrawal($id, time() + report_store::STALE_S));
	}

	/**
	 * A key or a gateway address replaced in the database while the run sends withdrawals: the next
	 * one is given back as it was, and the run stops.
	 *
	 * @testWith ["key"]
	 *           ["address"]
	 */
	public function testAKeyOrAddressReplacedDuringARunStopsItsWithdrawals(string $replaced): void
	{
		$queue = $this->board->report_queue;
		$now = time();
		$this->consent(true);
		$queue->mark_relayed(1, $now, $this->board->settings->key_fingerprint());
		$this->board->reporter->withdraw_one('phpbb:1', $now);
		$this->board->reporter->withdraw_one('phpbb:2', $now);
		$board = $this->board;
		$this->gateway->script[] = static function () use ($board, $replaced) {
			if ($replaced === 'key')
			{
				$board->config_text->set(settings::API_KEY, 'wgb2b_inny-klucz-0123456789abcdef');
			}
			else
			{
				$board->another_process()->config->set(settings::GATEWAY_URL, 'https://inna-brama.example');
			}
			return self::confirmed();
		};

		$this->cron($now);

		self::assertSame(array('WD(phpbb:1)'), $this->trace());
		$open = array_values($queue->open_withdrawals());
		self::assertSame(array('phpbb:2', 0, $now), array($open[0]['item_id'], (int) $open[0]['attempts'], (int) $open[0]['retry_at']));
	}

	/**
	 * A claim is dated when it is made, not when the run began: a run that spent minutes on other
	 * requests would otherwise make claims that look dead, and another run would send them again.
	 */
	public function testAClaimIsDatedByTheClockNotByTheRunsBeginning(): void
	{
		$first = $this->wronglyBlocked();
		$second = $this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$this->gateway->requests = array();
		$now = time();
		$this->gateway->script[] = static function () {
			ClockedSender::$ahead = 300;
			return self::counted();
		};
		$this->gateway->script[] = function () use ($now) {
			$this->board->another_process()->sweeper()->sweep($now + 301);
			return self::counted();
		};

		$this->cron($now);

		self::assertSame(array("REP(phpbb:{$first})", "REP(phpbb:{$second})"), $this->trace());
	}

	public function testAReportDeletedMeanwhileIsNotSentAndDoesNotComeBack(): void
	{
		list($first) = $this->whileTheFirstIsSent(static function (Board $other) {
			$other->db->sql_query('DELETE FROM phpbb_minos_reports');
		});

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first}+TEXT)"), $this->trace());
		self::assertSame('0', (string) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_minos_reports')->fetchColumn());
		self::assertNotSame(array(), $this->board->report_queue->relayed(), 'the text is still on record');
	}

	public function testAReportDeletedRightAfterItWasTakenIsNotSent(): void
	{
		$this->wronglyBlocked();
		$this->gateway->requests = array();
		$queue = new class($this->board->db, Board::PREFIX . 'minos_reports', Board::PREFIX . 'minos_withdrawals', Board::PREFIX . 'minos_relayed') extends report_store {
			public function report($id)
			{
				$this->db->sql_query('DELETE FROM ' . $this->reports);
				return parent::report($id);
			}
		};
		$sender = new ClockedSender($this->board->settings, $queue, $this->gateway, $this->board->settings_reader, $this->board->forum);
		$sender->start(time());

		self::assertSame(0, $sender->send_reports());

		self::assertSame(array(), $this->trace());
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_ROW_FAILED'), 'skipped, not failed');
	}

	/**
	 * An answer is written only by the run whose claim still holds the row.
	 */
	public function testAnAnswerThatComesAfterAnotherRunTookTheReportChangesNothing(): void
	{
		$id = (int) $this->reports($this->wronglyBlocked())[0]['report_id'];
		$queue = $this->board->report_queue;
		$now = time();
		$queue->claim_report($id, $now);
		$queue->claim_report($id, $now + report_store::STALE_S);

		$queue->finish_report($id, $now, 'przekazane', $now + 200);
		$queue->mark_retry($id, $now, $now + 900, 'network');
		$queue->release_report($id, $now);

		self::assertSame(array('sending', '2', ''), array($queue->report($id)['status'], $queue->report($id)['attempts'], $queue->report($id)['error_code']));
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function answersThatMayHaveRelayedTheText(): array
	{
		return array(
			'no answer'                => array(null),
			'502 przekazanie_nieudane' => array(array('status' => 502, 'body' => '{"blad":{"kod":"przekazanie_nieudane"}}')),
			'a 401 that is HTML'       => array(array('status' => 401, 'body' => '<html>Unauthorized</html>')),
			'a redirect'               => array(array('status' => 302, 'body' => '')),
			'a 200 that is HTML'       => array(array('status' => 200, 'body' => '<html></html>')),
		);
	}

	/**
	 * @dataProvider answersThatMayHaveRelayedTheText
	 * @param mixed $answer
	 */
	public function testATextWithoutTheGatewaysOwnRefusalCountsAsRelayedAndIsWithdrawn($answer): void
	{
		$this->consent(true);
		$id = $this->wronglyBlocked();
		$this->gateway->requests = array();
		$this->gateway->script[] = $answer;
		$now = time();

		$this->cron($now);
		self::assertSame(array(hash('sha256', Board::KEY)), array_keys($this->board->report_queue->relayed()));
		$this->consent(false);
		$this->cron($now + 5);

		self::assertSame(array("REP(phpbb:{$id}+TEXT)", 'WD(all)'), array_slice($this->trace(), 0, 2));
		self::assertSame(array(), $this->board->report_queue->relayed(), 'confirmed');
	}
}
