<?php

namespace minos\moderation\tests\Report;

use minos\moderation\migrations\relayed_texts;
use minos\moderation\migrations\replaced_keys;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;

/**
 * The record that a text left under a key (`minos_relayed`): what locks the key field, what makes
 * the cron task withdraw a consent that went off without the settings page, when a withdrawal can
 * end without a confirmation, and how an installation of version 0.2.0 gets its record.
 */
final class RelayedRecordTest extends ReportCase
{
	const KEY_B = 'wgb2b_nowy-klucz-B-0123456789abcdef0123456789';
	const DAY = 86400;

	private function locked(string $key = Board::KEY): bool
	{
		return $this->board->report_queue->texts_relayed_under(hash('sha256', $key));
	}

	/**
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function answersThatRelayedNothing(): array
	{
		return array(
			'401 brak_klucza'          => array(self::unknownKey()),
			'403 profil_niedozwolony'  => array(array('status' => 403, 'body' => '{"blad":{"kod":"profil_niedozwolony"}}')),
			'429 limit_zgloszen_klucza' => array(array('status' => 429, 'body' => '{"blad":{"kod":"limit_zgloszen_klucza","ponow_za_s":60}}')),
			'odrzucone'                => array(array('status' => 200, 'body' => '{"zliczone":true,"przekazanie":"odrzucone"}')),
			'wylaczone'                => array(array('status' => 200, 'body' => '{"zliczone":true,"przekazanie":"wylaczone"}')),
		);
	}

	/**
	 * @dataProvider answersThatRelayedNothing
	 * @param array<string,mixed> $answer
	 */
	public function testAReportTheGatewayRefusedDoesNotLockTheKey(array $answer): void
	{
		$this->consent(true);
		$id = $this->wronglyBlocked();
		$this->gateway->requests = array();
		$this->gateway->script[] = $answer;

		$this->cron();

		self::assertSame(array("REP(phpbb:{$id}+TEXT)"), $this->trace());
		self::assertFalse($this->locked());
		self::assertSame(array('', '0'), array($this->reports($id)[0]['key_fp'], $this->reports($id)[0]['text_at']));
	}

	public function testARefusalAfterATryWithoutAnAnswerForgetsNothing(): void
	{
		$this->consent(true);
		$id = $this->wronglyBlocked();
		$now = time();
		$this->gateway->script[] = null;
		$this->cron($now);
		$this->gateway->script[] = self::unknownKey();

		$this->cron($now + 61);

		self::assertSame('refused', $this->reports($id)[0]['status']);
		self::assertTrue($this->locked(), 'the first try may have reached the review');
		self::assertSame((string) $now, $this->reports($id)[0]['text_at']);
	}

	public function testManyTextsLeaveOneRecordOfTheKeyWhichOutlivesTheReports(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$now = time();
		$this->cron($now);
		self::assertSame(1, (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_minos_relayed')->fetchColumn());

		$this->cron($now + 40 * self::DAY);

		self::assertSame(0, (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_minos_reports')->fetchColumn());
		self::assertTrue($this->locked());
	}

	/**
	 * The consent switched off in the database (`config:set`, a restored backup), not on the
	 * settings page: the next run takes it back, whatever the switch, and once.
	 */
	public function testAConsentOffWithoutTheSettingsPageIsWithdrawnByTheNextRun(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$now = time();
		$this->cron($now);
		$waiting = $this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		$this->gateway->requests = array();
		$this->board->configure(array(settings::CONSENT => 0, settings::ENABLED => 0));

		$this->gateway->script[] = null;
		$this->cron($now + 300);
		self::assertSame(array('WD(all)'), $this->trace());
		self::assertSame('', $this->reports($waiting)[0]['assessed_text'], 'no waiting report keeps a text');
		$this->cron($now + 600);
		self::assertSame(array('WD(all)', 'WD(all)'), $this->trace(), 'the same withdrawal, sent again');
		self::assertSame(1, (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_minos_withdrawals')->fetchColumn());

		$this->cron($now + 900);
		self::assertCount(2, $this->trace(), 'confirmed: nothing more');
	}

	public function testWithTheConsentOffAndNothingRelayedNothingIsAsked(): void
	{
		$this->wronglyBlocked();
		$this->gateway->requests = array();

		$this->cron();

		self::assertCount(1, $this->trace());
		self::assertStringStartsWith('REP(', $this->trace()[0]);
	}

	public function testSwitchingTheConsentOffWithdrawsUnderEveryKeyATextLeftUnder(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron();
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));

		$this->board->reporter->withdraw_all(time());

		self::assertEqualsCanonicalizing(array(hash('sha256', Board::KEY), hash('sha256', self::KEY_B)),
			array_column($this->board->report_queue->open_withdrawals(), 'key_fp'));
	}

	/**
	 * The thirty days of an unknown key count from the gateway's FIRST such answer: a gateway
	 * that was down for a month must not make the first refusal the last.
	 */
	public function testTheThirtyDaysOfAnUnknownKeyCountFromItsFirstRefusal(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$first = time() + 31 * self::DAY;
		$this->cron($first - 31 * self::DAY);
		$this->consent(false);
		$this->gateway->script = array_fill(0, 3, array('status' => 503, 'body' => '{"blad":{"kod":"magazyn_niedostepny"}}'));
		$this->cron($first - 31 * self::DAY + 5);
		$this->cron($first - 15 * self::DAY);
		$this->cron($first - self::DAY);
		$this->gateway->script = array_fill(0, 2, self::unknownKey());

		$this->cron($first);
		$this->cron($first + 300);
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'queued 31 days ago, refused now');
		$this->cron($first + 30 * self::DAY - 60);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));

		// While the forum has the key, only a refusal received once they have passed ends it: after
		// any other answer a `200` may still come.
		$this->gateway->refuse(503, 'magazyn_niedostepny');
		$this->cron($first + 31 * self::DAY);
		self::assertCount(1, $this->board->report_queue->open_withdrawals());
		self::assertSame(0, $this->board->settings->withdrawal_ended());
		$this->gateway->refuse(403, 'nie_ta_powierzchnia');
		$this->cron($first + 31 * self::DAY + 7200);
		self::assertCount(1, $this->board->report_queue->open_withdrawals(), 'the gateway knows the key');
		$this->gateway->script[] = self::unknownKey();
		$this->cron($first + 32 * self::DAY);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertCount(1, $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
		self::assertGreaterThan(0, $this->board->settings->withdrawal_ended(), 'told to the administrator');
		$this->cron($first + 33 * self::DAY);
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'and is not queued anew');
	}

	public function testAWithdrawalThatCoversNothingEndsWithItsKey(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->board->reporter->withdraw_one('phpbb:7', time());
		$this->gateway->script[] = null;
		$this->cron();
		self::assertCount(2, $this->board->report_queue->open_withdrawals(), 'its key is still the forum\'s');

		$this->board->configure(array(), array(settings::API_KEY => self::KEY_B));
		$this->cron();

		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(array(2), $this->board->log->of('LOG_MINOS_WITHDRAWALS_VOID')[0]['data']);
	}

	public function testAWithdrawalThatCoversNothingEndsWithAClearedKeyToo(): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->board->configure(array(), array(settings::API_KEY => ''));

		$this->cron();

		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertSame(0, $this->board->settings->withdrawal_ended(), 'nothing is left at the review');
	}

	/**
	 * How the forum's key goes away without the settings page.
	 *
	 * @return array<string,array{0:string,1:bool}> The new key, and whether the consent is on.
	 */
	public static function lostKeys(): array
	{
		return array(
			'replaced, the consent on'  => array(self::KEY_B, true),
			'replaced, the consent off' => array(self::KEY_B, false),
			'cleared, the consent on'   => array('', true),
			'cleared, the consent off'  => array('', false),
		);
	}

	/**
	 * A key changed in the database: what it relayed is withdrawn under it, whatever the consent
	 * says about the new one. It is told at once, and ends, unconfirmed and told, 30 days after
	 * the run that found the key gone - not after the withdrawal was queued, and with no request
	 * under another key. The record of the texts lasts until then.
	 *
	 * @dataProvider lostKeys
	 */
	public function testAReplacedKeysWithdrawalEndsThirtyDaysAfterItWasFoundGone(string $new_key, bool $consent): void
	{
		$queue = $this->board->report_queue;
		$old = hash('sha256', Board::KEY);
		$this->consent(true);
		$this->wronglyBlocked();
		$start = time();
		$this->cron($start);
		$this->board->configure(array(settings::CONSENT => $consent ? 1 : 0), array(settings::API_KEY => $new_key));

		$found = $start + 45 * self::DAY;
		$this->cron($found);
		self::assertSame(array($old), array_column($queue->open_withdrawals(), 'key_fp'));
		self::assertSame(array(1), $this->board->log->of('LOG_MINOS_WITHDRAWALS_WAITING')[0]['data']);
		self::assertSame(1, $queue->withdrawal_troubles($this->board->settings->key_fingerprint())['waiting']);

		$this->cron($found + 30 * self::DAY - 60);
		self::assertCount(1, $queue->open_withdrawals());
		self::assertArrayHasKey($old, $queue->relayed(), 'the record outlives the 30 days of the reports');
		self::assertCount(1, $this->board->log->of('LOG_MINOS_WITHDRAWALS_WAITING'), 'said once, not at every run');
		self::assertSame(0, $this->board->settings->withdrawal_ended());

		$this->cron($found + 30 * self::DAY + 60);
		self::assertSame(array(), $queue->open_withdrawals());
		self::assertSame(array(), $queue->relayed());
		self::assertSame(array(1, 'wszystkie'), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED')[0]['data']);
		self::assertGreaterThan(0, $this->board->settings->withdrawal_ended());
		$this->cron($found + 31 * self::DAY);
		self::assertSame(array(), $queue->open_withdrawals(), 'and is not queued anew');
		self::assertSame(array(), $this->sentWithdrawals(), 'never under another key');
	}

	public function testAKeyThatComesBackSendsItsWithdrawalAndTheDaysStartAnew(): void
	{
		$queue = $this->board->report_queue;
		$this->consent(true);
		$this->wronglyBlocked();
		$now = time();
		$this->cron($now);
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));
		$this->cron($now + self::DAY);

		// Back, but the gateway is away; then gone once more.
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => Board::KEY));
		$this->gateway->script[] = null;
		$this->cron($now + 20 * self::DAY);
		self::assertSame(array('WD(all)'), array_slice($this->trace(), 1), 'sent under its key, the consent on or not');
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));
		$this->cron($now + 21 * self::DAY);
		$this->cron($now + 50 * self::DAY);
		self::assertCount(1, $queue->open_withdrawals(), '30 days from the last time it was found gone');

		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => Board::KEY));
		$this->cron($now + 50 * self::DAY + 60);
		self::assertSame(array(), $queue->open_withdrawals());
		self::assertSame(array(), $queue->relayed());
		self::assertSame(array(), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'));
	}

	/**
	 * With the consent on, the withdrawal of a replaced key takes no text from the reports that
	 * wait: they are the new key's.
	 */
	public function testAReplacedKeysWithdrawalLeavesTheWaitingTextsOfAStandingConsent(): void
	{
		$this->consent(true);
		$this->board->report_queue->mark_relayed(99, time(), hash('sha256', self::KEY_B));
		$id = $this->wronglyBlocked();

		$this->cron();

		self::assertSame(array("REP(phpbb:{$id}+TEXT)"), $this->trace());
		self::assertSame(array(hash('sha256', self::KEY_B)), array_column($this->board->report_queue->open_withdrawals(), 'key_fp'));
	}

	/**
	 * A withdrawal of one item that ends says nothing about the key's other texts.
	 */
	public function testAnEndedWithdrawalOfOneItemKeepsTheRecordOfTheKey(): void
	{
		$queue = $this->board->report_queue;
		$old = hash('sha256', self::KEY_B);
		$queue->mark_relayed(99, 1000, $old);
		$queue->queue_withdrawal(report_store::ONE, 'phpbb:7', 1000, $old);
		$queue->mark_replaced($this->board->settings->key_fingerprint(), 2000);

		self::assertSame(array('all' => 0, 'id' => 1), $queue->end_replaced($this->board->settings->key_fingerprint(), 3000));
		self::assertArrayHasKey($old, $queue->relayed());
	}

	/**
	 * A `200` without the contract's `wycofano: true` is no confirmation.
	 *
	 * @testWith ["<html>Zaloguj się</html>"]
	 *           ["{}"]
	 *           ["{\"wycofano\":false}"]
	 *           ["{\"wycofano\":\"tak\"}"]
	 *           ["{\"wycofano\":1}"]
	 */
	public function testOnlyTheGatewaysOwnConfirmationEndsAWithdrawal(string $body): void
	{
		$this->board->reporter->withdraw_all(time());
		$this->gateway->script[] = array('status' => 200, 'body' => $body);

		$this->cron();

		self::assertCount(1, $this->board->report_queue->open_withdrawals());
	}

	/** A report as version 0.2.0 left it. */
	private function legacyReport(string $key, int $text_at, string $status = 'sent', string $outcome = 'przekazane', string $code = '', int $attempts = 1): void
	{
		$this->board->db->sql_query('INSERT INTO phpbb_minos_reports ' . $this->board->db->sql_build_array('INSERT', array(
			'key_fp' => hash('sha256', $key), 'text_at' => $text_at, 'status' => $status, 'outcome' => $outcome, 'error_code' => $code,
			'attempts' => $attempts, 'created_at' => $text_at,
		)));
	}

	private function migrate(): void
	{
		$migration = new relayed_texts($this->board->config, $this->board->db, null, './', 'php', Board::PREFIX);
		$migration->record_earlier_texts();
	}

	public function testAnUpdateFrom020RecordsWhatItsReportsAndOpenWithdrawalsSay(): void
	{
		$queue = $this->board->report_queue;
		$this->legacyReport('relayed', 1000);
		$this->legacyReport('relayed', 2000);
		$this->legacyReport('relayed, then withdrawn', 1000);
		$queue->queue_withdrawal(report_store::ALL, '', 1500, hash('sha256', 'relayed, then withdrawn'));
		$this->board->db->sql_query("UPDATE phpbb_minos_withdrawals SET status = 'done'");
		$this->legacyReport('refused at once', 1000, 'refused', '', 'brak_klucza');
		$this->legacyReport('refused after no answer', 1000, 'refused', '', 'brak_klucza', 2);
		$this->legacyReport('refused by a proxy', 1000, 'refused', '', 'http_401');
		$this->legacyReport('not taken', 1000, 'sent', 'odrzucone');
		$queue->queue_withdrawal(report_store::ALL, '', 3000, hash('sha256', 'its report is forgotten'));
		$queue->queue_withdrawal(report_store::ALL, '', 4000, hash('sha256', 'its report is forgotten'));

		$this->migrate();
		$expected = array(
			hash('sha256', 'relayed')                 => 2000,
			hash('sha256', 'refused after no answer') => 1000,
			hash('sha256', 'refused by a proxy')      => 1000,
			hash('sha256', 'its report is forgotten') => 3000,
		);
		self::assertEquals($expected, $queue->relayed());

		$this->migrate();
		self::assertSame(4, (int) $this->board->db->pdo->query('SELECT COUNT(*) FROM phpbb_minos_relayed')->fetchColumn(), 'run again, it changes nothing');
	}

	/**
	 * Version 0.2.0 dated a text by the beginning of its cron run: one that left after a
	 * withdrawal queued during the run looks older than it, and is not covered by it.
	 */
	public function testAnUpdateFrom020KeepsATextThatMayHaveLeftAfterTheConfirmedWithdrawal(): void
	{
		$queue = $this->board->report_queue;
		$run = 100000;
		$this->legacyReport('left after it, no answer', $run, 'queued', '', 'network');
		$this->legacyReport('still on its way', $run, 'sending');
		$this->legacyReport('counted at the second request', $run, 'sent', 'przekazane', '', 2);
		$this->legacyReport('counted at once', $run);
		foreach (array('left after it, no answer', 'still on its way', 'counted at the second request', 'counted at once') as $key)
		{
			$queue->queue_withdrawal(report_store::ALL, '', $run + 3, hash('sha256', $key));
		}
		$this->legacyReport('withdrawn by a later run', $run, 'queued', '', 'network');
		$queue->queue_withdrawal(report_store::ALL, '', $run + relayed_texts::RUN_S, hash('sha256', 'withdrawn by a later run'));
		$this->board->db->sql_query("UPDATE phpbb_minos_withdrawals SET status = 'done'");

		$this->migrate();

		self::assertEqualsCanonicalizing(array(
			hash('sha256', 'left after it, no answer'),
			hash('sha256', 'still on its way'),
			hash('sha256', 'counted at the second request'),
		), array_keys($queue->relayed()), '0.2.0 withdrew the one counted at once by itself');
		self::assertTrue($this->locked('left after it, no answer'));

		// Reopened for a key another one has replaced already: it ends by itself.
		$this->consent(false);
		$this->cron($now = time());
		self::assertCount(3, $queue->open_withdrawals());
		$this->cron($now + 31 * self::DAY);
		self::assertSame(array(), $queue->open_withdrawals());
		self::assertSame(array(), $queue->relayed());
		self::assertSame(array(3, 'wszystkie'), $this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED')[0]['data']);
	}

	public function testTheMigrationOfTheReplacedKeysFollowsTheRecordAndCanBeTakenBack(): void
	{
		$tools = new class {
			public function sql_column_exists($table, $column)
			{
				return array($table, $column) === array('phpbb_minos_withdrawals', 'key_gone_at');
			}
		};
		$config = new \phpbb\config\config();
		$migration = new replaced_keys($config, $this->board->db, $tools, './', 'php', Board::PREFIX);

		self::assertSame(array('\minos\moderation\migrations\relayed_texts'), replaced_keys::depends_on());
		self::assertFalse($migration->effectively_installed(), 'the column alone: the setting is still to come');
		$config->set(settings::WITHDRAWAL_ENDED, 0);
		self::assertFalse($migration->effectively_installed());
		$config->set(settings::KEY_REFUSED, '');
		self::assertTrue($migration->effectively_installed());
		self::assertSame(array(
			array('config.add', array(settings::WITHDRAWAL_ENDED, 0, true)),
			array('config.add', array(settings::KEY_REFUSED, '', true)),
			array('custom', array(array($migration, 'carry_refusal'))),
		), $migration->update_data());
		self::assertSame(array('phpbb_minos_withdrawals' => array_keys($migration->update_schema()['add_columns']['phpbb_minos_withdrawals'])),
			$migration->revert_schema()['drop_columns']);
	}

	/**
	 * An update that comes while the gateway refuses the forum's key as unknown: a new one can be
	 * entered at once, not only after the next refusal.
	 */
	public function testTheMigrationCarriesOverTheRefusalOfTheForumsKeyOnly(): void
	{
		$fingerprint = hash('sha256', Board::KEY);
		$this->board->db->pdo->exec('CREATE TABLE phpbb_config_text (config_name TEXT, config_value TEXT)');
		$config = new \phpbb\config\config(array(settings::KEY_REFUSED => ''));
		$migration = new replaced_keys($config, $this->board->db, null, './', 'php', Board::PREFIX);
		$queue = $this->board->report_queue;
		$queue->queue_withdrawal(report_store::ALL, '', 1000, $fingerprint);
		$queue->queue_withdrawal(report_store::ALL, '', 1000, hash('sha256', self::KEY_B));
		$queue->mark_withdrawal_retry(2, 9000, report_store::REVOKED, 401, 2000);
		$migration->carry_refusal();
		self::assertSame('', $config[settings::KEY_REFUSED], 'no key');
		$this->board->db->pdo->exec("INSERT INTO phpbb_config_text VALUES ('" . settings::API_KEY . "', '" . Board::KEY . "')");
		$migration->carry_refusal();
		self::assertSame('', $config[settings::KEY_REFUSED], 'another key was refused');

		$queue->mark_withdrawal_retry(1, 9000, report_store::REVOKED, 401, 3000);
		$migration->carry_refusal();
		self::assertSame($fingerprint . ' 3000', $config[settings::KEY_REFUSED]);
		$queue->mark_withdrawal_retry(1, 9000, 'nie_ta_powierzchnia', 403, 4000);
		$migration->carry_refusal();
		self::assertSame($fingerprint . ' 3000', $config[settings::KEY_REFUSED], 'again changes nothing');
		$config->set(settings::KEY_REFUSED, '');
		$migration->carry_refusal();
		self::assertSame('', $config[settings::KEY_REFUSED], 'the last answer was another');
	}

	public function testTheMigrationFollowsTheReportQueueAndSwitchesNothingOn(): void
	{
		$tools = new class {
			public $exists = true;

			public function sql_table_exists($table)
			{
				return $this->exists && $table === 'phpbb_minos_relayed';
			}
		};
		$config = new \phpbb\config\config();
		$migration = new relayed_texts($config, $this->board->db, $tools, './', 'php', Board::PREFIX);

		self::assertSame(array('\minos\moderation\migrations\report_queue'), relayed_texts::depends_on());
		self::assertFalse($migration->effectively_installed(), 'the table alone: the setting is still to come');
		$config->set(settings::LEAVING, 0);
		self::assertTrue($migration->effectively_installed());
		self::assertSame(array('custom', 'config.add'), array_column($migration->update_data(), 0));
		self::assertSame(array(settings::LEAVING, 0, true), $migration->update_data()[1][1], 'dynamic: never from phpBB\'s cache file');
		self::assertTrue(is_callable($migration->update_data()[0][1][0]));
		self::assertSame(array('phpbb_minos_relayed'), array_keys($migration->update_schema()['add_tables']));
		self::assertSame(array('phpbb_minos_relayed'), $migration->revert_schema()['drop_tables']);
	}
}
