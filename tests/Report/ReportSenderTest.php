<?php

namespace minos\moderation\tests\Report;

use minos\moderation\service\report_store;
use minos\moderation\service\settings;

/**
 * Rules R2 (the request's shape), R3 (the consent is read when the report is sent) and R4
 * (what each answer means), through the cron task, over the recording transport.
 */
final class ReportSenderTest extends ReportCase
{
	/** A blocked post, restored by a moderator: one report in the queue. */
	private function reported(array $extra = array(), string $text = 'Zwykły testowy wpis o pogodzie.'): int
	{
		$id = $this->judged('zablokowane', $extra, $text);
		$this->asModerator();
		$this->restore($id);
		return $id;
	}

	public function testTheRequestIsExactlyTheContractsTableWithoutTheConsent(): void
	{
		$id = $this->reported(array('kategorie' => array('spam')));

		$this->cron();

		$sent = $this->sentReports();
		self::assertCount(1, $sent);
		self::assertSame($this->board->settings->gateway_url() . '/api/v1/b2b/zgloszenia', $sent[0]['request']['url']);
		self::assertSame(\minos\moderation\tests\Fake\Board::KEY, $sent[0]['request']['headers']['X-Gateway-Key']);
		self::assertSame(array(
			'id'       => 'phpbb:' . $id,
			'wersja'   => '3f0c9a41d2b7e8c5',
			'zwrocona' => array('kwalifikacja' => 'zablokowane', 'kategoria' => 'spam'),
			'poprawna' => array('kwalifikacja' => 'bezpieczne', 'kategoria' => null),
			'profil'   => 'forum_adult',
		), $sent[0]['body'], 'no zgoda and no tekst: labels and numbers only');
		self::assertSame('sent', $this->reports($id)[0]['status']);
	}

	public function testAVerdictWithoutAWersjaOrACategoryGoesWithNulls(): void
	{
		$id = $this->reported(array('wersja' => null));

		$this->cron();

		$body = $this->sentReports()[0]['body'];
		self::assertNull($body['wersja']);
		self::assertSame(array('kwalifikacja' => 'zablokowane', 'kategoria' => null), $body['zwrocona']);
	}

	public function testWithTheConsentTheTextThatWasAssessedGoesWithZgoda(): void
	{
		$this->consent(true);
		$id = $this->reported(array(), 'Tekst oceniony przez bramę.');

		$this->cron();

		$body = $this->sentReports()[0]['body'];
		self::assertTrue($body['zgoda']);
		self::assertSame($this->board->title($id) . "\n\nTekst oceniony przez bramę.", $body['tekst']);
		self::assertSame($this->gateway->items(0)[0]['tekst'], $body['tekst'], 'the text the gateway assessed, to the letter');
		self::assertSame('', $this->reports($id)[0]['assessed_text'], 'the text is not kept once the report is counted');
	}

	public function testTheConsentIsReadWhenTheReportIsSentNotWhenItWasQueued(): void
	{
		$this->consent(true);
		$id = $this->reported();
		self::assertNotSame('', $this->reports($id)[0]['assessed_text']);
		// Switched off, and the withdrawal not yet sent: the report goes without its text.
		$this->consent(false);

		$this->cron();

		$body = $this->sentReports()[0]['body'];
		self::assertArrayNotHasKey('zgoda', $body);
		self::assertArrayNotHasKey('tekst', $body);
		self::assertSame('', $this->reports($id)[0]['assessed_text']);
	}

	public function testATextThatIsNotTheOneAssessedNeverGoes(): void
	{
		$this->consent(true);
		$id = $this->reported();
		$this->board->db->sql_query("UPDATE phpbb_minos_reports SET assessed_text = 'Inny tekst.' WHERE item_id = 'phpbb:" . $id . "'");

		$this->cron();

		self::assertArrayNotHasKey('tekst', $this->sentReports()[0]['body'], 'A1: its digest is the digest of what was sent for the verdict');
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function finalOutcomes(): array
	{
		return array(
			'the review took it'   => array('przekazane'),
			'the report had none'  => array('bez_tresci'),
			'the relay is off'     => array('wylaczone'),
		);
	}

	/**
	 * @dataProvider finalOutcomes
	 */
	public function test200IsFinalAndNoOutcomeButOdrzuconeIsAnError(string $outcome): void
	{
		$id = $this->reported();
		$this->gateway->answer(200, array('zliczone' => true, 'przekazanie' => $outcome));

		$this->cron();
		$this->cron(time() + 7200);

		self::assertCount(1, $this->sentReports(), 'final: never sent again');
		self::assertSame(array('sent', $outcome), array($this->reports($id)[0]['status'], $this->reports($id)[0]['outcome']));
		self::assertSame(0, $this->board->settings->text_lost());
		self::assertNull($this->board->settings->last_error());
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_GATEWAY_REFUSED'));
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_ROW_FAILED'));
	}

	public function testARefusedTextIsToldToTheAdministratorAndNeverSentAgain(): void
	{
		$this->consent(true);
		$id = $this->reported();
		$this->gateway->answer(200, array('zliczone' => true, 'przekazanie' => 'odrzucone'));
		$before = time();

		$this->cron();
		$this->cron(time() + 7200);

		self::assertCount(1, $this->sentReports());
		self::assertSame('odrzucone', $this->reports($id)[0]['outcome']);
		self::assertGreaterThanOrEqual($before, $this->board->settings->text_lost());
		self::assertNull($this->board->settings->last_error(), 'counted: no configuration error');
		self::assertSame('', $this->reports($id)[0]['assessed_text']);
	}

	/**
	 * @return array<string,array{0:int|null,1:string,2:int|null}>
	 */
	public function answersThatKeepTheReport(): array
	{
		return array(
			'502 przekazanie_nieudane' => array(502, 'przekazanie_nieudane', 40),
			'429 limit_zgloszen_klucza' => array(429, 'limit_zgloszen_klucza', 90),
			'503 licznik_niedostepny'  => array(503, 'licznik_niedostepny', 30),
			'503 a key-store code'     => array(503, 'klucz_odtwarzany', 300),
			'another 5xx'              => array(500, 'blad_serwera', 25),
			'a 408'                    => array(408, 'przekroczony_czas', 15),
		);
	}

	/**
	 * @dataProvider answersThatKeepTheReport
	 */
	public function testAnAnswerThatDidNotCountTheReportKeepsItForTheSameRequestAfterPonowZaS(int $status, string $code, int $wait): void
	{
		$id = $this->reported();
		$this->gateway->refuse($status, $code, $wait);
		$now = time();

		$this->cron($now);

		$report = $this->reports($id)[0];
		self::assertSame(array(report_store::QUEUED, $code), array($report['status'], $report['error_code']));
		self::assertSame($now + $wait, (int) $report['retry_at']);
		self::assertNull($this->board->settings->last_error(), 'not a configuration error');
		self::assertSame('forum_adult', $this->board->settings->profile());

		$this->cron($now + $wait - 1);
		self::assertCount(1, $this->sentReports(), 'not before ponow_za_s');
		$this->cron($now + $wait + 1);
		self::assertCount(2, $this->sentReports());
		self::assertSame($this->sentReports()[0]['body'], $this->sentReports()[1]['body'], 'the SAME report');
		self::assertSame(\minos\moderation\tests\Fake\Board::KEY, $this->sentReports()[1]['request']['headers']['X-Gateway-Key']);
		self::assertSame('sent', $this->reports($id)[0]['status']);
	}

	public function testWithoutPonowZaSThePauseStartsAtAMinuteDoublesAndStopsAtAnHour(): void
	{
		$id = $this->reported();
		$now = time();
		$waits = array();
		for ($i = 0; $i < 9; $i++)
		{
			$this->gateway->answer(503, array('blad' => array('kod' => 'licznik_niedostepny', 'komunikat' => 'x')));
			$this->cron($now);
			$waits[] = (int) $this->reports($id)[0]['retry_at'] - $now;
			$now = (int) $this->reports($id)[0]['retry_at'];
		}

		self::assertSame(array(60, 120, 240, 480, 960, 1920, 3600, 3600, 3600), $waits);
	}

	public function testNoAnswerAtAllKeepsTheReportToo(): void
	{
		$id = $this->reported();
		$this->gateway->script[] = null;
		$now = time();

		$this->cron($now);

		self::assertSame(array(report_store::QUEUED, 'network'), array($this->reports($id)[0]['status'], $this->reports($id)[0]['error_code']));
		self::assertSame($now + 60, (int) $this->reports($id)[0]['retry_at']);
	}

	public function testARunStopsAtTheFirstAnswerThatAsksToWait(): void
	{
		$first = $this->reported();
		$second = $this->reported();
		$this->gateway->refuse(429, 'limit_zgloszen_klucza', 60);

		$this->cron();

		self::assertCount(1, $this->sentReports(), 'the second report waits for the next run');
		self::assertSame('queued', $this->reports($second)[0]['status']);
		self::assertSame('queued', $this->reports($first)[0]['status']);
	}

	/**
	 * @return array<string,array{0:int,1:string}>
	 */
	public function wrongRequests(): array
	{
		return array(
			'401 brak_klucza'             => array(401, 'brak_klucza'),
			'400 brak_roznicy'            => array(400, 'brak_roznicy'),
			'403 profil_niedozwolony'     => array(403, 'profil_niedozwolony'),
			'404 nie_znaleziono'          => array(404, 'nie_znaleziono'),
			'a redirect'                  => array(302, ''),
		);
	}

	/**
	 * @dataProvider wrongRequests
	 */
	public function testAnyOther4xxIsAConfigurationErrorLoggedByItsCodeAndNeverResent(int $status, string $code): void
	{
		$id = $this->reported();
		if ($code === '')
		{
			$this->gateway->script[] = array('status' => $status, 'body' => '');
			$code = 'redirect';
		}
		else
		{
			$this->gateway->refuse($status, $code);
		}
		$this->consent(true);

		$this->cron();
		$this->cron(time() + 7200);

		self::assertCount(1, $this->sentReports());
		self::assertSame(array('refused', $code), array($this->reports($id)[0]['status'], $this->reports($id)[0]['error_code']));
		self::assertSame($code, $this->board->settings->last_error()['code'], 'told to the administrator');
		self::assertSame(settings::ROUTE_REPORTS, $this->board->settings->last_error()['route']);
		self::assertCount(1, $this->board->log->of('LOG_MINOS_GATEWAY_REFUSED'));
		self::assertStringNotContainsString(\minos\moderation\tests\Fake\Board::KEY, serialize($this->board->log->entries));
	}

	public function testSwitchedOffAWaitingReportIsKeptNotSent(): void
	{
		$id = $this->reported();
		$this->board->configure(array(settings::ENABLED => 0));

		$this->cron();

		self::assertSame(array(), $this->sentReports());
		self::assertSame('queued', $this->reports($id)[0]['status']);

		$this->board->configure(array(settings::ENABLED => 1));
		$this->cron();
		self::assertCount(1, $this->sentReports(), 'switched on again, it goes');
	}

	public function testAWaitingReportIsForgottenWithItsTextAfterThirtyDays(): void
	{
		$this->consent(true);
		$id = $this->reported();
		$this->board->configure(array(settings::ENABLED => 0));
		$created = (int) $this->reports($id)[0]['created_at'];

		$this->cron($created + 30 * 86400 - 10);
		self::assertCount(1, $this->reports($id), 'not before 30 days');
		$this->cron($created + 30 * 86400 + 10);

		self::assertSame(array(), $this->reports($id), 'a pending report holding a text is pruned (A8)');
	}

	public function testAFailingReportNeverStopsTheOthers(): void
	{
		$first = $this->reported();
		$second = $this->reported();
		$this->gateway->script[] = static function () {
			throw new \RuntimeException('a transport that fails');
		};

		$this->cron();

		self::assertSame('sending', $this->reports($first)[0]['status'], 'left in flight; sent again once it is stale');
		self::assertSame('sent', $this->reports($second)[0]['status'], 'F6: the next one went on');
		self::assertCount(1, $this->board->log->of('LOG_MINOS_ROW_FAILED'));

		$this->cron(time() + report_store::STALE_S + 5);
		self::assertSame('sent', $this->reports($first)[0]['status']);
	}
}
