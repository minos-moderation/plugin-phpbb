<?php

namespace minos\moderation\tests\Report;

use minos\moderation\controller\acp;
use minos\moderation\cron\sweeper;
use minos\moderation\service\report_sender;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\Extension;
use minos\moderation\tests\Fake\FormRequest;
use minos\moderation\tests\Fake\MemoryTemplate;
use minos\moderation\tests\Fake\RecordingTransport;

/**
 * What the security review of the reports asked for: a withdrawal goes only under the key its
 * texts were relayed under; a soft-deleted topic is no report per post; the consent is switched
 * off only once its withdrawal is queued; a failing prune holds nothing back; an uninstall
 * sends its withdrawal whatever is in flight; no raw markup in the consent text.
 */
final class ReviewFixesTest extends ReportCase
{
	const KEY_B = 'wgb2b_nowy-klucz-B-0123456789abcdef0123456789';

	public function testAWithdrawalIsNeverSentUnderAnotherKeyThanTheOneItWasQueuedFor(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		self::assertArrayHasKey('tekst', $this->sentReports()[0]['body']);
		$this->board->reporter->withdraw_all(time());

		// The key is replaced behind the form's back (the configuration, a restore of a backup).
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));
		$this->cron(time() + 5);

		self::assertSame(array(), $this->sentWithdrawals(), 'key B cannot take back what key A sent');
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'it stays open');
		self::assertSame(1, $this->board->report_queue->withdrawals_for_other_key($this->board->settings->key_fingerprint()));
		$template = $this->display();
		self::assertTrue($template->vars['S_MINOS_WITHDRAWAL_OTHER_KEY']);

		// Key A again: the withdrawal goes, and under key A.
		$this->board->configure(array(), array(settings::API_KEY => Board::KEY));
		$this->cron(time() + 10);
		self::assertCount(1, $this->sentWithdrawals());
		self::assertSame(Board::KEY, $this->sentWithdrawals()[0]['request']['headers']['X-Gateway-Key']);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
	}

	public function testTheFingerprintIsASha256OfTheKeyAndTheKeyIsNeverStored(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$this->board->reporter->withdraw_all(time());

		$expected = hash('sha256', Board::KEY);
		self::assertSame($expected, $this->reports($id)[0]['key_fp']);
		self::assertSame($expected, array_values($this->board->report_queue->open_withdrawals())[0]['key_fp']);
		foreach (array('minos_reports', 'minos_withdrawals') as $table)
		{
			$dump = json_encode($this->board->db->pdo->query('SELECT * FROM ' . Board::PREFIX . $table)->fetchAll());
			self::assertStringNotContainsString(Board::KEY, (string) $dump);
		}
	}

	public function testAKeyIsNotReplacedWhileTextsRelayedUnderItAreNotWithdrawn(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();

		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(Board::KEY, $this->board->settings->api_key(), 'the key stays');
		self::assertStringContainsString($this->board->language->lang('MINOS_ERROR_KEY_RELAYED'), $this->template->vars['ERROR_MSG']);

		// Consent off, the gateway confirms; now the key may change.
		$this->save(array('minos_consent' => '0'));
		$this->cron(time() + 5);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	public function testAKeyTheGatewayRefusedForGoodDoesNotLockTheAdministratorOut(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$this->save(array('minos_consent' => '0'));
		// The key was revoked: its withdrawal can never be confirmed.
		$this->gateway->refuse(401, 'brak_klucza');
		$this->cron(time() + 5);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(self::KEY_B, $this->board->settings->api_key(), 'the change goes through');
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'the old key withdrawal stays visible');
		$vars = $this->display()->vars;
		self::assertTrue($vars['S_MINOS_WITHDRAWAL_KEY_REVOKED'], 'the operator is named, not the previous key');
		self::assertFalse($vars['S_MINOS_WITHDRAWAL_OTHER_KEY']);
	}

	public function testAServerErrorDoesNotLiftTheLockOnAKeyThatIsStillGood(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$this->save(array('minos_consent' => '0'));
		$this->gateway->refuse(503, 'magazyn_niedostepny', 30);
		$this->cron(time() + 5);

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(Board::KEY, $this->board->settings->api_key());
	}

	public function testAReportResentWithoutItsTextDoesNotKeepTheKeyLocked(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$now = time();
		// The text went out under key A and the gateway answered 503.
		$this->gateway->refuse(503, 'magazyn_niedostepny', 30);
		$this->cron($now);
		self::assertArrayHasKey('tekst', $this->sentReports()[0]['body']);
		// Consent off, the gateway confirms the withdrawal; the report goes on without its text.
		$this->save(array('minos_consent' => '0'));
		$this->cron($now + 100);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertCount(2, $this->sentReports());
		self::assertArrayNotHasKey('tekst', $this->sentReports()[1]['body']);

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	public function testAWithdrawalForAnotherKeyNeverFillsTheBatchOfTheCurrentOne(): void
	{
		$old = hash('sha256', Board::KEY);
		$this->board->report_queue->mark_relayed(1, time(), $old);
		for ($i = 1; $i <= report_sender::BATCH; $i++)
		{
			$this->board->report_queue->queue_withdrawal(report_store::ONE, 'phpbb:' . $i, time(), $old);
		}
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));
		$this->board->report_queue->queue_withdrawal(report_store::ONE, 'phpbb:999', time(), $this->board->settings->key_fingerprint());

		$this->cron(time() + 5);

		self::assertCount(1, $this->sentWithdrawals());
		self::assertSame(array('id' => 'phpbb:999'), $this->sentWithdrawals()[0]['body']);
		self::assertSame(self::KEY_B, $this->sentWithdrawals()[0]['request']['headers']['X-Gateway-Key']);
	}

	public function testAWithdrawalForAnotherKeyIsNotForgottenForItsAge(): void
	{
		$now = time();
		$old = hash('sha256', Board::KEY);
		$this->board->report_queue->mark_relayed(1, $now - 91 * 86400, $old);
		$this->board->report_queue->queue_withdrawal(report_store::ALL, '', $now - 90 * 86400, $old);
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));

		$this->cron($now);

		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'queued until its key is restored (R6)');
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
	}

	public function testATextRelayedMoreThanThirtyDaysBeforeIsStillWithdrawnAfterAKeyChange(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$now = time();
		$this->cron($now);
		self::assertArrayHasKey('tekst', $this->sentReports()[0]['body']);
		// Forty days on the report is forgotten (A8); only then the consent goes off and the key
		// changes behind the form's back.
		$later = $now + 40 * 86400;
		$this->cron($later);
		self::assertSame(array(), $this->reports($id));
		$this->board->reporter->withdraw_all($later);
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));

		$this->cron($later + 60);

		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'no report says the key sent a text, yet it did');
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
	}

	public function testAWithdrawalQueuedWhileATextWasLeavingIsNeverForgottenEither(): void
	{
		// The race: the withdrawal is queued between the consent being read and the report being
		// marked; the key changes before the next run.
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->board->reporter->withdraw_all(time());
		$this->onItsWay($id, time());
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));

		$this->cron(time() + 5);

		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
	}

	public function testAWithdrawalOfOneItemRefusedAsAnUnknownKeyIsForgottenAfterThirtyDays(): void
	{
		$now = time();
		$this->board->report_queue->queue_withdrawal(report_store::ONE, 'phpbb:5', $now, $this->board->settings->key_fingerprint());
		$this->gateway->refuse(401, 'brak_klucza');
		$this->cron($now + 5);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());

		$this->gateway->refuse(401, 'brak_klucza');
		$this->cron($now + 31 * 86400);

		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		$logged = $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED');
		self::assertCount(1, $logged);
		self::assertSame(array(1, 'id'), array_values($logged[0]['data']));
	}

	public function testARevokedKeysWithdrawalIsForgottenAfterThirtyDaysNotBefore(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$this->save(array('minos_consent' => '0'));
		$this->gateway->refuse(401, 'brak_klucza');
		$now = time();
		$this->cron($now + 5);
		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));

		$this->cron($now + 10);
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'visible while the retention lasts');

		$this->cron($now + 31 * 86400);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertCount(1, $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
	}

	public function testA403DoesNotReleaseTheLock(): void
	{
		$this->relayAndRefuse(array('status' => 403, 'body' => json_encode(array('blad' => array('kod' => 'nie_ta_powierzchnia')))));

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(Board::KEY, $this->board->settings->api_key());
	}

	public function testA401ThatIsNotTheGatewaysDoesNotReleaseTheLock(): void
	{
		// A proxy or a firewall in the way: HTML, not the gateway's JSON.
		$this->relayAndRefuse(array('status' => 401, 'body' => '<html><body>Unauthorized</body></html>'));
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(Board::KEY, $this->board->settings->api_key());

		// A 401 with a code that is not `brak_klucza`.
		$this->setUp();
		$this->relayAndRefuse(array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'inny_kod')))));
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(Board::KEY, $this->board->settings->api_key());
	}

	/**
	 * A text on record is protected by the lock until the gateway says it does not know the key,
	 * and by its open withdrawal after that.
	 */
	public function testAKeySetBackIsLockedByItsTextUntilTheGatewayRefusesItAgain(): void
	{
		$this->relayAndRefuse(array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'brak_klucza')))));
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(self::KEY_B, $this->board->settings->api_key(), 'released by the refusal');
		$this->board->configure(array(), array(settings::API_KEY => Board::KEY));

		// A text leaves under the key again (the key works after all).
		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $this->post))[0];
		$this->board->report_queue->mark_relayed((int) $report['report_id'], time() + 60, hash('sha256', Board::KEY));
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(Board::KEY, $this->board->settings->api_key(), 'locked: the refusal ended with the key change');

		// The withdrawal is tried again an hour on and is refused again: the key can be replaced,
		// and the withdrawal still covers the text that left after the first refusal.
		$this->gateway->script[] = array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'brak_klucza'))));
		$this->cron(time() + 3700);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(self::KEY_B, $this->board->settings->api_key(), 'released by the refusal');
		$this->assertOldWithdrawalGoesOnToItsEnd(time() + 7400);
	}

	public function testATextSentAfterTheRefusalKeepsItsOwnWithdrawal(): void
	{
		$refusal = array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'brak_klucza'))));
		// W1: a text under key A, the consent off, refused as an unknown key.
		$this->relayAndRefuse($refusal);
		$now = time();
		// The consent on again, a second text leaves after that refusal, the consent off again: W2.
		$this->save(array('minos_consent' => '1'));
		// The second post is another member's: the author's request first, then the moderator's.
		$author = (int) $this->board->post($this->post)['poster_id'];
		$this->board->user->data['user_id'] = $author;
		$second = $this->judged('zablokowane');
		$this->board->user->data['user_id'] = self::MODERATOR;
		$this->restore($second);
		$this->cron($now + 100);
		self::assertCount(2, $this->sentReports());
		self::assertArrayHasKey('tekst', $this->sentReports()[1]['body']);
		$this->save(array('minos_consent' => '0'));
		self::assertCount(2, $this->board->report_queue->open_withdrawals());

		// Both are refused, days apart: W2's refusal is later than the second text.
		$this->gateway->script[] = $refusal;
		$this->gateway->script[] = $refusal;
		$this->cron($now + 2 * 86400);
		foreach ($this->board->report_queue->open_withdrawals() as $withdrawal)
		{
			self::assertSame(401, (int) $withdrawal['http_status']);
		}

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(self::KEY_B, $this->board->settings->api_key(), 'the gateway does not know the key');
		self::assertCount(2, $this->board->report_queue->open_withdrawals(), 'the second text has its own');
		$this->assertOldWithdrawalGoesOnToItsEnd($now + 2 * 86400 + 300);
	}

	/**
	 * A forum with a revoked key can enter a new one from the first refusal on, whatever was
	 * answered since: the old key's withdrawal goes on to its own end.
	 */
	public function testTheFirstRefusalReleasesTheLockWhateverWasAnsweredSince(): void
	{
		$this->relayAndRefuse(self::unknownKey());
		$this->gateway->refuse(503, 'magazyn_niedostepny', 30);
		$this->cron(time() + 3700);
		self::assertSame('magazyn_niedostepny', array_values($this->board->report_queue->open_withdrawals())[0]['error_code']);

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
		$this->cron(time() + 7400);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
	}

	/**
	 * With the consent on there is no withdrawal to be refused: the refusal of a post says that the
	 * key is unknown, and the new one is accepted at once. What the old one relayed is withdrawn
	 * under it, and the consent stands for the new one.
	 */
	public function testAKeyRefusedForAPostIsReplacedAtOnceWithTheConsentOn(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$save = array('minos_api_key' => self::KEY_B, 'minos_consent' => '1');
		$this->gateway->refuse(403, 'brak_webhooka');
		$this->board->posting('Wpis przed odmową.');
		$this->save($save);
		self::assertSame(Board::KEY, $this->board->settings->api_key(), 'only an unknown key is released');

		$this->gateway->refuse(401, 'brak_klucza');
		$this->board->posting('Wpis po unieważnieniu klucza.');
		$this->save($save);
		self::assertSame(self::KEY_B, $this->board->settings->api_key());

		$this->cron(time() + 300);
		self::assertSame(array(hash('sha256', Board::KEY)), array_column($this->board->report_queue->open_withdrawals(), 'key_fp'));
		self::assertTrue($this->board->settings->consent());
	}

	public function testAnAcceptanceAfterTheRefusalLocksTheKeyAgain(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		$this->gateway->refuse(401, 'brak_klucza');
		$this->board->posting('Odrzucony wpis.');
		$this->board->posting('Przyjęty wpis.');

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '1'));

		self::assertSame(Board::KEY, $this->board->settings->api_key(), 'the key works: it can take the texts back');
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function answersBetweenTwoRefusals(): array
	{
		return array(
			'a 503'                     => array(array('status' => 503, 'body' => json_encode(array('blad' => array('kod' => 'magazyn_niedostepny'))))),
			'no answer'                 => array(null),
			'a 403 nie_ta_powierzchnia' => array(array('status' => 403, 'body' => json_encode(array('blad' => array('kod' => 'nie_ta_powierzchnia'))))),
			'a 401 that is HTML'        => array(array('status' => 401, 'body' => '<html>Unauthorized</html>')),
		);
	}

	/**
	 * @dataProvider answersBetweenTwoRefusals
	 * @param mixed $between An answer (null: none) between two `brak_klucza`.
	 */
	public function testTheFirstRefusalSurvivesAnyAnswerBetweenTwoRefusals($between): void
	{
		$refusal = array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'brak_klucza'))));
		$this->relayAndRefuse($refusal);
		$first = array_values($this->board->report_queue->open_withdrawals())[0]['refused_at'];
		// A text leaves under the key after the first refusal.
		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $this->post))[0];
		$this->board->report_queue->mark_relayed((int) $report['report_id'], time() + 60, hash('sha256', Board::KEY));

		$this->gateway->script[] = $between;
		$this->cron(time() + 2 * 86400);
		$this->gateway->script[] = $refusal;
		$this->cron(time() + 4 * 86400);

		$withdrawal = array_values($this->board->report_queue->open_withdrawals())[0];
		self::assertSame(401, (int) $withdrawal['http_status'], 'refused as an unknown key again');
		self::assertSame($first, $withdrawal['refused_at'], 'the 30 days count from the first refusal');
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '0'));
		self::assertSame(self::KEY_B, $this->board->settings->api_key(), 'whatever was answered since the first refusal');
		$this->assertOldWithdrawalGoesOnToItsEnd(time() + 4 * 86400 + 300);
	}

	/**
	 * What protects a relayed text once its key was replaced: the record and the withdrawal stay
	 * under the old key, are told on every ACP page, and end, once and told, 30 days after the
	 * replacement was found - although the refusal came earlier.
	 *
	 * @param int $found When the next run comes.
	 * @return void
	 */
	private function assertOldWithdrawalGoesOnToItsEnd(int $found): void
	{
		$queue = $this->board->report_queue;
		$old = hash('sha256', Board::KEY);
		$sent = count($this->sentWithdrawals());
		$this->cron($found);
		$this->cron($found + 30 * 86400 - 60);
		self::assertSame(array($old), array_keys(array_flip(array_column($queue->open_withdrawals(), 'key_fp'))));
		self::assertArrayHasKey($old, $queue->relayed());
		self::assertGreaterThan(0, $queue->withdrawal_troubles($this->board->settings->key_fingerprint())['refused']);
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));

		$this->cron($found + 30 * 86400 + 60);
		self::assertSame(array(), $queue->open_withdrawals());
		self::assertSame(array(), $queue->relayed());
		$this->cron($found + 70 * 86400);
		self::assertSame(array(), $queue->open_withdrawals());
		self::assertCount(1, $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'), 'told once');
		self::assertGreaterThan(0, $this->board->settings->withdrawal_ended());
		self::assertCount($sent, $this->sentWithdrawals(), 'never under another key');
	}

	/**
	 * What may follow the first `brak_klucza` with the consent on and says nothing about the key.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function whatFollowsTheRefusal(): array
	{
		return array(
			'a report with a text answered 503'     => array('report 503'),
			'a report with a text not answered'     => array('report lost'),
			'a 200 that is not the gateway\'s'      => array('report page'),
			'a post answered 401 by a proxy'        => array('proxy'),
			'another profile saved with the old key' => array('profile'),
			'the page saved as it is'               => array('save'),
			'the consent switched off and on, then a report not answered' => array('consent'),
		);
	}

	/**
	 * A forum with a revoked key can enter a new one at once, and it stays so until the gateway
	 * accepts something under the old one.
	 *
	 * @dataProvider whatFollowsTheRefusal
	 */
	public function testARevokedKeyCanBeReplacedWhateverFollowsItsFirstRefusal(string $then): void
	{
		$this->consent(true);
		$this->post = $this->judged('zablokowane');
		$second = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($this->post);
		if ($then !== 'consent')
		{
			// Its report waits from the first run on: it is answered 503.
			$this->restore($second);
			$this->gateway->script[] = self::counted();
			$this->gateway->refuse(503, 'magazyn_niedostepny');
		}
		$this->cron();
		$this->gateway->refuse(401, 'brak_klucza');
		if ($then === 'consent')
		{
			$this->save(array('minos_consent' => '0'));
			$this->cron(time() + 5);
			$this->save(array('minos_consent' => '1'));
			$this->restore($second);
		}
		else
		{
			$this->board->posting('Wpis po unieważnieniu klucza.');
		}
		$now = time() + 400;
		$answers = array('report 503' => array('status' => 503, 'body' => '{"blad":{"kod":"magazyn_niedostepny"}}'),
			'report page' => array('status' => 200, 'body' => '<html>Zaloguj się</html>'), 'report lost' => null, 'consent' => null);
		if (array_key_exists($then, $answers))
		{
			$this->gateway->script[] = $answers[$then];
			$reports = count($this->sentReports());
			$this->cron($now);
			self::assertCount($reports + 1, $this->sentReports());
			self::assertArrayHasKey('tekst', $this->sentReports()[$reports]['body']);
		}
		else if ($then === 'proxy')
		{
			$this->gateway->script[] = array('status' => 401, 'body' => '<html>Unauthorized</html>');
			$this->board->posting('Kolejny wpis.');
			self::assertSame('http_401', $this->board->settings->last_error()['code'], 'shown to the administrator');
		}
		else
		{
			$this->save($then === 'profile' ? array('minos_profile' => 'forum_teen') : array());
		}
		self::assertNotSame(array(), $this->board->report_queue->relayed());

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_consent' => '1'));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
		$this->cron($now + 7200);
		self::assertSame(hash('sha256', Board::KEY), array_values($this->board->report_queue->open_withdrawals())[0]['key_fp'], 'its texts are not forgotten');
	}

	/**
	 * The gateway knows the key after all: whatever it accepts ends the release.
	 *
	 * @testWith ["post"]
	 *           ["report"]
	 *           ["withdrawal"]
	 */
	public function testAnythingTheGatewayAcceptsUnderTheKeyEndsTheRelease(string $what): void
	{
		$fingerprint = hash('sha256', Board::KEY);
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->gateway->refuse(503, 'magazyn_niedostepny');
		$this->cron();
		$this->gateway->refuse(401, 'brak_klucza');
		$this->board->posting('Odrzucony wpis.');
		self::assertGreaterThan(0, $this->board->settings->key_unknown_since($fingerprint));
		if ($what === 'post')
		{
			$this->board->posting('Przyjęty wpis.');
		}
		else if ($what === 'report')
		{
			$reports = count($this->sentReports());
			$this->cron(time() + 400);
			self::assertCount($reports + 1, $this->sentReports());
		}
		else
		{
			$this->board->reporter->withdraw_one('phpbb:' . $id, time());
			$this->cron();
			self::assertCount(1, $this->sentWithdrawals());
		}

		self::assertSame(0, $this->board->settings->key_unknown_since($fingerprint));
		self::assertNull($this->board->settings->last_error(), 'and so does the refusal shown');
	}

	/** @var int */
	private $post = 0;

	/**
	 * A text relayed under the key, the consent switched off, and the gateway's answer to the
	 * withdrawal scripted.
	 *
	 * @param array<string,mixed> $answer The answer.
	 * @return void
	 */
	private function relayAndRefuse(array $answer): void
	{
		$this->consent(true);
		$this->post = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($this->post);
		$this->cron();
		$this->save(array('minos_consent' => '0'));
		$this->gateway->script[] = $answer;
		$this->cron(time() + 5);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
	}

	public function testAKeyWithNoTextRelayedUnderItIsReplacedFreely(): void
	{
		$this->consent(false);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->cron();
		self::assertArrayNotHasKey('tekst', $this->sentReports()[0]['body']);

		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	public function testAWholeTopicSoftDeletedIsNoReportPerPost(): void
	{
		$first = $this->judged('bezpieczne');
		$topic = (int) $this->board->post($first)['topic_id'];
		$ids = array($first);
		for ($i = 0; $i < 2; $i++)
		{
			$reply = $this->board->posting('Odpowiedź numer ' . $i . ' o pogodzie.', 'reply', array('topic_id' => $topic))['post_id'];
			self::assertSame(200, $this->board->deliver(array('id' => 'phpbb:' . $reply, 'status' => 'ocenione', 'kwalifikacja' => 'bezpieczne',
				'kategorie' => array(), 'wsparcie' => false, 'wersja' => '3f0c9a41d2b7e8c5')));
			$ids[] = $reply;
		}
		$this->asModerator();
		$post = $this->board->post($first);

		$this->board->visibility->set_post_visibility(ITEM_DELETED, false, $topic, (int) $post['forum_id'], self::MODERATOR, time(), 'duplikat', true, true);

		foreach ($ids as $post_id)
		{
			self::assertSame(array(), $this->reports($post_id));
		}
		// A post hidden by itself still is a report.
		$this->hide($first);
		self::assertCount(1, $this->reports($first));
	}

	public function testASinglePostTopicHiddenByAModeratorIsAReport(): void
	{
		$id = $this->judged('bezpieczne');
		$post = $this->board->post($id);
		$this->asModerator();

		// phpBB hides the only post of a topic through `set_topic_visibility()`: no post ids.
		$this->board->visibility->set_post_visibility(ITEM_DELETED, false, (int) $post['topic_id'], (int) $post['forum_id'], self::MODERATOR, time(), 'spam', true, true);

		self::assertCount(1, $this->reports($id));
		self::assertSame('zablokowane', $this->reports($id)[0]['to_label']);
	}

	public function testTheConsentStaysOnWhenItsWithdrawalCannotBeQueued(): void
	{
		$this->consent(true);
		$this->board->db->pdo->exec('ALTER TABLE ' . Board::PREFIX . 'minos_withdrawals RENAME TO w_tmp');
		$failed = false;
		try
		{
			$this->save(array('minos_consent' => '0'));
		}
		catch (\Throwable $e)
		{
			$failed = true;
		}
		$this->board->db->pdo->exec('ALTER TABLE w_tmp RENAME TO ' . Board::PREFIX . 'minos_withdrawals');

		self::assertTrue($failed);
		self::assertTrue($this->board->settings->consent(), 'not switched off without its withdrawal');

		// The administrator saves again: the withdrawal is queued and the consent goes off.
		$this->save(array('minos_consent' => '0'));
		self::assertFalse($this->board->settings->consent());
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
	}

	public function testAFailingPruneNeverHoldsBackTheWithdrawals(): void
	{
		$this->board->reporter->withdraw_all(time());
		$store = new class($this->board->db, Board::PREFIX . 'minos_reports', Board::PREFIX . 'minos_withdrawals', Board::PREFIX . 'minos_relayed') extends report_store {
			public function prune($cutoff, $key_fp = "")
			{
				throw new \RuntimeException('prune');
			}
		};
		$sender = new report_sender($this->board->settings, $store, $this->gateway, $this->board->settings_reader, $this->board->forum);
		$sweeper = new sweeper($this->board->config, $this->board->settings, $this->board->store, $this->board->submitter, $this->board->applier,
			$this->board->forum, $store, $sender);

		$sweeper->sweep(time());

		self::assertCount(1, $this->sentWithdrawals());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertNotSame(array(), $this->board->log->of('LOG_MINOS_ROW_FAILED'), 'the failure is logged');
	}

	public function testUninstallingSendsTheWithdrawalEvenWhileATextIsInFlight(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->onItsWay($id, time());
		$gateway = new RecordingTransport();
		$extension = new Extension($this->board, $gateway);

		$extension->purge_step(false);

		self::assertCount(1, $gateway->to('/api/v1/b2b/zgloszenia/wycofanie'));
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'a confirmation does not cover the text on its way');
		self::assertCount(1, $this->board->log->of('LOG_GENERAL_ERROR'), 'so the administrator is told');
	}

	/**
	 * Nothing waits for the cron task of an extension that is disabled: the withdrawal is asked
	 * for at once, and stays open - loudly - because the text on its way may come after it.
	 */
	public function testDisablingAsksAtOnceAlsoWhileATextIsInFlight(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->onItsWay($id, time());
		$gateway = new RecordingTransport();
		$extension = new Extension($this->board, $gateway);

		self::assertFalse($extension->disable_step(false));

		self::assertCount(1, $gateway->to('/api/v1/b2b/zgloszenia/wycofanie'));
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		self::assertCount(1, $this->board->log->of('LOG_GENERAL_ERROR'));
		self::assertCount(1, $extension->console);
	}

	public function testTheConsentTextHasNoRawMarkup(): void
	{
		foreach (array('pl', 'en') as $lang)
		{
			$strings = (function ($file) {
				$lang = array();
				include $file;
				return $lang;
			})(__DIR__ . '/../../language/' . $lang . '/acp.php');
			self::assertStringNotContainsString('<', $strings['MINOS_CONSENT_INTRO'], $lang);
			self::assertStringContainsString('phpbb:NUMER', $strings['MINOS_CONSENT_INTRO'], $lang);
		}
	}

	/** @var MemoryTemplate */
	private $template;

	private function display(): MemoryTemplate
	{
		return $this->form(array());
	}

	private function save(array $fields): void
	{
		$this->form($fields + array('submit' => '1'));
	}

	private function form(array $fields): MemoryTemplate
	{
		$fields += array(
			'minos_enabled'     => '1',
			'minos_gateway_url' => Board::GATEWAY,
			'minos_profile'     => 'forum_adult',
			'minos_fail_mode'   => 'fail-closed',
			'minos_timeout_min' => '20',
			'minos_censored'    => 'publish',
			'minos_blocked'     => 'hold',
		);
		if (!isset($fields['minos_consent']))
		{
			$fields['minos_consent'] = $this->board->settings->consent() ? '1' : '0';
		}
		$this->template = new MemoryTemplate();
		$controller = new acp($this->board->settings, $this->board->store, $this->board->forum, $this->board->reporter, $this->board->report_queue,
			new FormRequest($fields), $this->template, $this->board->language, $this->board->log, $this->board->user, new \phpbb\controller\helper(), './', 'php');
		$controller->display('index.php?i=1');
		return $this->template;
	}
}
