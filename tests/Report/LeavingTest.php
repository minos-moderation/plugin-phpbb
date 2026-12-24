<?php

namespace minos\moderation\tests\Report;

use minos\moderation\ext;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\ClockedSender;
use minos\moderation\tests\Fake\Extension;

/**
 * Rule R7: the extension is disabled, or its data deleted - the reports stop first, then
 * everything is withdrawn; a withdrawal that is not confirmed is told, never swallowed.
 */
final class LeavingTest extends ReportCase
{
	const KEY_B = 'wgb2b_nowy-klucz-B-0123456789abcdef0123456789';

	protected function tearDown(): void
	{
		ClockedSender::$ahead = 0;
	}

	/**
	 * A text relayed under the key, the consent on.
	 *
	 * @return int The post.
	 */
	private function relayed(): int
	{
		$this->consent(true);
		$id = $this->wronglyBlocked();
		$this->cron();
		self::assertNotSame(array(), $this->board->report_queue->relayed());
		$this->gateway->requests = array();
		return $id;
	}

	/** The extension manager's request: its own copy of the configuration. */
	private function manager(): Extension
	{
		return new Extension($this->board->another_process(), $this->gateway);
	}

	private function rows(string $where): int
	{
		return (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_' . $where)->fetchColumn();
	}

	public function testDisablingDuringARunStopsItAndNoTextFollowsTheWithdrawal(): void
	{
		$this->consent(true);
		$first = $this->wronglyBlocked();
		$second = $this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$this->board->db->sql_query("UPDATE phpbb_minos_reports SET assessed_text = '' WHERE item_id = 'phpbb:{$first}'");
		$this->gateway->requests = array();
		$this->gateway->script[] = function () {
			self::assertFalse($this->manager()->disable_step(false));
			return self::counted();
		};

		$this->cron();

		self::assertSame(array("REP(phpbb:{$first})", 'WD(all)'), $this->trace());
		self::assertSame(array('queued', ''), array($this->reports($second)[0]['status'], $this->reports($second)[0]['assessed_text']));
		self::assertSame(array(), $this->board->log->of('LOG_GENERAL_ERROR'), 'confirmed: nothing to tell');
	}

	/**
	 * The mark comes before the withdrawal: a run that begins while the withdrawal's request
	 * lasts sends no report.
	 */
	public function testARunDuringTheDisablingsRequestSendsNoReport(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->gateway->requests = array();
		$this->gateway->script[] = function () {
			$this->board->another_process()->sweeper()->sweep(time());
			return self::confirmed();
		};

		$this->manager()->disable_step(false);

		self::assertSame(array('WD(all)'), $this->trace());
	}

	/**
	 * Also when that run's clock reads an earlier moment than the disabling's.
	 *
	 * @testWith [0]
	 *           [1]
	 *           [60]
	 */
	public function testATextOnItsWayDuringADisablingIsWithdrawnByTheRunThatSentIt(int $behind): void
	{
		$this->consent(true);
		$id = $this->wronglyBlocked();
		$this->gateway->requests = array();
		$manager = $this->manager();
		$this->gateway->script[] = static function () use ($manager, $behind) {
			ClockedSender::$ahead = -$behind;
			$manager->disable_step(false);
			// No answer: the text may have arrived.
			return null;
		};

		$this->cron();

		self::assertSame(array("REP(phpbb:{$id}+TEXT)", 'WD(all)', 'WD(all)'), $this->trace(), 'asked again after the text, by the run that sent it');
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $this->board->report_queue->relayed());
		self::assertCount(1, $manager->console, 'the disabling could not know that and said so');
	}

	public function testATextAnsweredDuringTheDisablingsRequestIsWithdrawnByTheDisabling(): void
	{
		$this->consent(true);
		$report = $this->onItsWay($this->wronglyBlocked(), time());
		$started = (int) $this->board->report_queue->report($report)['started_at'];
		$this->gateway->requests = array();
		$this->gateway->script[] = function () use ($report, $started) {
			$this->board->report_queue->finish_report($report, $started, 'przekazane', time());
			return self::confirmed();
		};
		$manager = $this->manager();

		$manager->disable_step(false);

		self::assertSame(array('WD(all)', 'WD(all)'), $this->trace());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $manager->console);
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function answersThatConfirmNothing(): array
	{
		return array(
			'no answer'                => array(null),
			'401 brak_klucza'          => array(array('status' => 401, 'body' => '{"blad":{"kod":"brak_klucza"}}')),
			'503 wycofanie_niedostepne' => array(array('status' => 503, 'body' => '{"blad":{"kod":"wycofanie_niedostepne"}}')),
			'a proxy\'s 200'           => array(array('status' => 200, 'body' => '<html>Zaloguj się</html>')),
			'a failing transport'      => array(static function () {
				throw new \RuntimeException('a transport that fails');
			}),
		);
	}

	/**
	 * @dataProvider answersThatConfirmNothing
	 * @param mixed $answer
	 */
	public function testADisablingTheGatewayDoesNotConfirmIsLoudAndFinishedOnceEnabledAgain($answer): void
	{
		$this->relayed();
		$this->gateway->script[] = $answer;
		$manager = $this->manager();

		self::assertFalse($manager->disable_step(false), 'never blocks');

		$logged = $this->board->log->of('LOG_GENERAL_ERROR');
		self::assertCount(1, $logged);
		self::assertSame('critical', $logged[0]['mode'], 'phpBB\'s error log');
		$text = $this->board->language->lang('MINOS_DISABLED_NOT_WITHDRAWN');
		self::assertStringContainsString('nie potwierdziła wycofania zgody', $text);
		self::assertSame(array('Minos', $text), $logged[0]['data'], 'readable without the extension\'s texts');
		self::assertStringContainsString(htmlspecialchars($text, ENT_COMPAT, 'UTF-8'), $manager->template->vars['L_EXTENSION_DISABLE_SUCCESS']);
		self::assertSame(array($text), $manager->console);
		self::assertStringNotContainsString(Board::KEY, serialize($this->board->log->entries) . $manager->template->everything());
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'kept for when it is enabled again');

		$this->manager()->enable_step(false);
		self::assertSame(0, $this->board->another_process()->settings->leaving());
		$this->board->another_process()->sweeper()->sweep(time() + 3700);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $this->board->report_queue->relayed());
	}

	/**
	 * Whenever a key is set, also with the consent off and nothing on record, everything is asked
	 * for first, and once: the single withdrawals, however many, are covered by it.
	 */
	public function testDeletingTheDataAlwaysWithdrawsEverythingBeforeTheSingleOnes(): void
	{
		$this->manager()->purge_step(false);
		self::assertSame(array('WD(all)'), $this->trace(), 'consent off, nothing on record');

		$this->gateway->requests = array();
		for ($i = 0; $i < 25; $i++)
		{
			$this->board->reporter->withdraw_one('phpbb:9' . $i, time());
		}
		$manager = $this->manager();
		self::assertFalse($manager->purge_step(false));

		self::assertSame(array('WD(all)'), $this->trace());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'confirmed for every one queued before it');
		self::assertSame(array(), $manager->console);
	}

	public function testTheCronSendsAWithdrawalOfEverythingBeforeTheSingleOnesToo(): void
	{
		for ($i = 0; $i < 25; $i++)
		{
			$this->board->reporter->withdraw_one('phpbb:9' . $i, time());
		}
		$this->board->reporter->withdraw_all(time());

		$this->cron();

		self::assertSame(array('WD(all)'), $this->trace());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
	}

	/**
	 * @dataProvider answersThatConfirmNothing
	 * @param mixed $answer
	 */
	public function testADeletionTheGatewayDoesNotConfirmIsLoudAlsoInTheRequestThatEndsIt($answer): void
	{
		$this->relayed();
		$this->gateway->script[] = $answer;
		$manager = $this->manager();

		self::assertFalse($manager->purge_step(false), 'never blocks');

		$text = $this->board->language->lang('MINOS_DELETED_NOT_WITHDRAWN');
		self::assertSame(array('Minos', $text), $this->board->log->of('LOG_GENERAL_ERROR')[0]['data']);
		self::assertStringContainsString(htmlspecialchars($text, ENT_COMPAT, 'UTF-8'), $manager->template->vars['L_EXTENSION_DELETE_DATA_SUCCESS']);

		// phpBB reverts the migrations over several requests: the last one shows the message.
		$asked = count($this->trace());
		$last = $this->manager();
		$last->purge_step(ext::LEFT);
		self::assertArrayHasKey('L_EXTENSION_DELETE_DATA_SUCCESS', $last->template->vars);
		self::assertCount($asked, $this->trace(), 'asked once');
		self::assertSame(array(1, 0), array(count($manager->console), count($last->console)), 'said once on the console');
		self::assertCount(1, $this->board->log->of('LOG_GENERAL_ERROR'), 'logged once');
	}

	/**
	 * phpBB reverts one migration a step, all in one request, and past half of
	 * `max_execution_time` (at once where it is 0) tells the browser to come back for the next one.
	 * The step that ends it takes that back, or nobody would read the message.
	 */
	public function testTheMessageIsNotLostToPhpbbsNextStepPage(): void
	{
		$this->relayed();
		$this->gateway->script[] = null;
		$manager = $this->manager();
		$manager->migrations_left = 1;
		$next = array('S_NEXT_STEP' => true, 'META' => '<meta http-equiv="refresh" content="0; url=index.php" />');

		$state = $manager->purge_step(false);
		self::assertSame(ext::LEFT, $state);
		$manager->template->assign_vars($next);
		self::assertFalse($manager->purge_step($state));

		self::assertSame(array(false, ''), array($manager->template->vars['S_NEXT_STEP'], $manager->template->vars['META']));
		self::assertStringContainsString('nie potwierdziła wycofania', $manager->template->vars['L_EXTENSION_DELETE_DATA_SUCCESS']);
	}

	public function testADeletionAfterAnInterruptedEnablingStillWithdraws(): void
	{
		// What phpBB stores when an enabling stopped between two migrations.
		$this->manager()->purge_step(true);

		self::assertSame(array('WD(all)'), $this->trace());
	}

	public function testADeletionThatCannotAskIsLoud(): void
	{
		$this->relayed();
		$this->board->configure(array(settings::GATEWAY_URL => 'http://brama.example'));
		$manager = $this->manager();

		self::assertFalse($manager->purge_step(false));

		self::assertSame(array(), $this->trace());
		self::assertCount(1, $manager->console);
		self::assertCount(1, $this->board->log->of('LOG_GENERAL_ERROR'));
	}

	/**
	 * A withdrawal that waits for an earlier key dies with the tables: told too.
	 */
	public function testADeletionThatLeavesAnEarlierKeysTextsIsLoud(): void
	{
		$this->relayed();
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));
		$manager = $this->manager();

		$manager->purge_step(false);

		self::assertSame(array('WD(all)'), $this->trace(), 'under the current key');
		self::assertCount(1, $manager->console);
	}

	/**
	 * "Delete data" while a text is on its way: the tables are gone when the answer comes, so the
	 * run that sent it asks for the withdrawal itself.
	 */
	public function testATextOnItsWayWhileTheDataIsDeletedIsWithdrawnByTheRunThatSentIt(): void
	{
		foreach (array(true, false) as $confirmed)
		{
			$this->setUp();
			$this->consent(true);
			$id = $this->wronglyBlocked();
			$this->gateway->requests = array();
			$this->gateway->script[] = function () use ($confirmed) {
				$this->manager()->purge_step(false);
				foreach (array('reports', 'withdrawals', 'relayed') as $table)
				{
					$this->board->db->pdo->exec('DROP TABLE phpbb_minos_' . $table);
				}
				$this->gateway->script[] = $confirmed ? self::confirmed() : null;
				return self::counted();
			};

			$this->cron();

			self::assertSame(array("REP(phpbb:{$id}+TEXT)", 'WD(all)', 'WD(all)'), $this->trace());
			self::assertSame(array(), $this->board->log->of('LOG_MINOS_ROW_FAILED'), 'no table that is gone is touched');
			self::assertCount($confirmed ? 1 : 2, $this->board->log->of('LOG_GENERAL_ERROR'), 'the deletion could not know; the run tells only what it could not cure');
		}
	}

	/**
	 * The files were replaced without disabling the extension first: the tables are those of
	 * version 0.2.0, without the record of the relayed texts, until it is enabled again.
	 */
	public function testDisablingAndDeletingWorkOnTheTablesOfAnEarlierVersion(): void
	{
		$this->board->db->pdo->exec('DROP TABLE phpbb_minos_relayed');
		$this->board->config->delete(settings::LEAVING);
		$this->manager()->disable_step(false);
		self::assertSame(array('WD(all)'), $this->trace(), 'no record to say that nothing left');
		$this->gateway->requests = array();

		$this->board->report_queue->queue_withdrawal(report_store::ALL, '', time(), hash('sha256', 'an earlier key'));
		$this->gateway->script[] = null;

		$manager = $this->manager();
		self::assertFalse($manager->disable_step(false));
		self::assertSame(array('WD(all)'), $this->trace());
		self::assertCount(2, $this->board->report_queue->open_withdrawals(), 'its own and the earlier key\'s');
		self::assertCount(1, $manager->console);

		$this->manager()->purge_step(false);
		self::assertSame(array('WD(all)', 'WD(all)'), $this->trace());
		self::assertSame(0, $this->rows("config WHERE config_name = '" . settings::LEAVING . "'"), 'no setting is left behind');
	}

	/**
	 * What the README says of "Wyłącz": the reports stop, everything is withdrawn, and the setting
	 * of the consent is left as it was.
	 */
	public function testDisablingLeavesTheConsentAsItWas(): void
	{
		$this->relayed();
		$this->manager()->disable_step(false);
		self::assertSame(array('WD(all)'), $this->trace());
		self::assertTrue($this->board->another_process()->settings->consent());

		$this->manager()->enable_step(false);
		$id = $this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$this->board->another_process()->sweeper()->sweep(time());

		self::assertContains("REP(phpbb:{$id}+TEXT)", $this->trace());
	}

	public function testEnablingEndsTheLeavingAndTheReportsGoAgain(): void
	{
		$id = $this->wronglyBlocked();
		$this->gateway->requests = array();
		$this->manager()->disable_step(false);
		$this->board->another_process()->sweeper()->sweep(time());
		self::assertSame(array(), $this->trace());

		self::assertFalse($this->manager()->enable_step(false));

		$this->board->another_process()->sweeper()->sweep(time());
		self::assertSame(array("REP(phpbb:{$id})"), $this->trace());
	}
}
