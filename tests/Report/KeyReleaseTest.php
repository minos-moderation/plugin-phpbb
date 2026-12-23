<?php

namespace minos\moderation\tests\Report;

use minos\moderation\service\pending_store;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\service\submitter;
use minos\moderation\tests\Fake\Board;

/**
 * What releases the key field of a key that relayed a text, and for how long: the gateway's own
 * `401 brak_klucza` (`settings::KEY_REFUSED`). Both sides matter: a key that works is the only one
 * that can take its texts back, and a key that is gone must not lock the administrator out. And
 * how the withdrawals of a key that was replaced end.
 */
final class KeyReleaseTest extends ReportCase
{
	const KEY_B = 'wgb2b_nowy-klucz-B-0123456789abcdef0123456789';
	const KEY_C = 'wgb2b_nowy-klucz-C-0123456789abcdef0123456789';
	const DAY = 86400;

	/**
	 * A refusal is about the key it answered: another one, set in the database, is locked by the
	 * text it relayed.
	 */
	public function testTheRefusalOfOneKeyDoesNotReleaseAnother(): void
	{
		$this->relayedAndRefused();
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));
		$this->board->report_queue->mark_relayed(99, time(), hash('sha256', self::KEY_B));

		$this->save(array('minos_api_key' => self::KEY_C));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
		self::assertStringContainsString($this->board->language->lang('MINOS_ERROR_KEY_RELAYED'), $this->template->vars['ERROR_MSG']);
	}

	/**
	 * A `202` that names no item is not the gateway's word about the key.
	 *
	 * @testWith ["{\"przyjete\":[]}"]
	 *           ["{}"]
	 *           ["<html>Zaloguj się</html>"]
	 */
	public function testA202ThatNamesNoItemDoesNotLockTheKeyAgain(string $body): void
	{
		$this->relayedAndRefused();
		$this->gateway->script[] = array('status' => 202, 'body' => $body);
		$this->board->user->data['user_id'] = Board::USER;
		$id = $this->board->posting('Kolejny wpis.')['post_id'];
		$row = $this->board->row($id);
		self::assertSame(array(pending_store::QUEUED, submitter::ERROR_ANSWER), array($row['status'], $row['error_code']), 'not accepted');

		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	/**
	 * A withdrawal of a replaced key that was found later ends with the key's first one: the end is
	 * told once, and the record of the texts goes with both.
	 */
	public function testAllWithdrawalsOfAReplacedKeyEndTogether(): void
	{
		$queue = $this->board->report_queue;
		$old = hash('sha256', Board::KEY);
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron($start = time());
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));
		$this->cron($start + 300);
		// Another one of the same key, found gone ten days after the first.
		$queue->queue_withdrawal(report_store::ONE, 'phpbb:7', $start + 10 * self::DAY, $old);
		$this->cron($start + 10 * self::DAY);
		self::assertCount(2, array_unique(array_column($queue->open_withdrawals(), 'key_gone_at')), 'dated apart');

		$this->cron($start + 30 * self::DAY);
		self::assertCount(2, $queue->open_withdrawals(), 'neither ends before the first one\'s 30 days');
		$this->cron($start + 30 * self::DAY + 600);

		self::assertSame(array(), $queue->open_withdrawals());
		self::assertSame(array(), $queue->relayed());
		$this->cron($start + 41 * self::DAY);
		self::assertSame(array(array(1, 'wszystkie'), array(1, 'id')), array_column($this->board->log->of('LOG_MINOS_WITHDRAWALS_DROPPED'), 'data'), 'told in one run');
	}

	/**
	 * A text relayed under the forum's key with the consent on, and then a post the gateway answers
	 * with its `401 brak_klucza`.
	 *
	 * @return void
	 */
	private function relayedAndRefused(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron();
		$this->gateway->refuse(401, 'brak_klucza');
		$this->board->user->data['user_id'] = Board::USER;
		$this->board->posting('Odrzucony wpis.');
		$fingerprint = hash('sha256', Board::KEY);
		self::assertTrue($this->board->report_queue->texts_relayed_under($fingerprint));
		self::assertGreaterThan(0, $this->board->settings->key_unknown_since($fingerprint));
	}
}
