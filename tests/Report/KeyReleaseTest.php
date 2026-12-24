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
	const OTHER_GATEWAY = 'https://inna-brama.example';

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
	 * A wrong address answered that it does not know the key. That says nothing about the gateway
	 * the texts went to: once its address is back, the key is locked until that one refuses it.
	 */
	public function testARefusalHoldsAtTheAddressItCameFromOnly(): void
	{
		$this->relayedAndRefused(self::OTHER_GATEWAY);

		// The address and the key in one form: the key may be the right one there.
		$this->save(array('minos_api_key' => self::KEY_B));
		self::assertSame(array(Board::KEY, self::OTHER_GATEWAY), $this->keyAndAddress(), 'nothing is saved');
		self::assertStringContainsString($this->board->language->lang('MINOS_ERROR_KEY_RELAYED'), $this->template->vars['ERROR_MSG']);

		$this->save(array());
		$this->save(array('minos_api_key' => self::KEY_B));
		self::assertSame(array(Board::KEY, Board::GATEWAY), $this->keyAndAddress(), 'only the address');

		// The gateway at this address does not know the key either: the administrator is not locked out.
		$this->refusedPost();
		$this->save(array('minos_api_key' => self::KEY_B));
		self::assertSame(array(self::KEY_B, Board::GATEWAY), $this->keyAndAddress());
	}

	public function testAtTheAddressThatRefusedItTheKeyCanBeReplaced(): void
	{
		$this->relayedAndRefused(self::OTHER_GATEWAY);

		// An address that cannot be saved is told as that, not as a locked key.
		$this->save(array('minos_api_key' => self::KEY_B, 'minos_gateway_url' => 'http://inna-brama.example'));
		self::assertStringContainsString($this->board->language->lang('MINOS_ERROR_GATEWAY_URL'), $this->template->vars['ERROR_MSG']);
		self::assertStringNotContainsString($this->board->language->lang('MINOS_ERROR_KEY_RELAYED'), $this->template->vars['ERROR_MSG']);

		$this->save(array('minos_api_key' => self::KEY_B, 'minos_gateway_url' => self::OTHER_GATEWAY . '/'));
		self::assertSame(array(self::KEY_B, self::OTHER_GATEWAY), $this->keyAndAddress());
	}

	/**
	 * A refusal recorded by an earlier version, or carried over by the migration, names no address:
	 * an update locks nobody out.
	 */
	public function testARefusalRecordedWithoutAnAddressStillReleasesTheKey(): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron();
		$this->board->config->set(settings::KEY_REFUSED, hash('sha256', Board::KEY) . ' 1700000000', false);

		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	/**
	 * A key that was replaced or cleared in the database and set back there is as good as new: its
	 * earlier refusal is over, and the next one releases it again.
	 *
	 * @testWith ["wgb2b_nowy-klucz-B-0123456789abcdef0123456789"]
	 *           [""]
	 */
	public function testAKeySetBackInTheDatabaseIsLockedUntilItIsRefusedAnew(string $between): void
	{
		$this->relayedAndRefused();
		$now = time();
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => $between));
		$this->cron($now + 300);
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => Board::KEY));

		$this->save(array('minos_api_key' => self::KEY_C));
		self::assertSame(Board::KEY, $this->board->settings->api_key());

		$this->refusedPost();
		$this->save(array('minos_api_key' => self::KEY_C));
		self::assertSame(self::KEY_C, $this->board->settings->api_key());
	}

	/**
	 * A run of the cron task under way when another request is refused has the configuration of
	 * before the refusal: what the gateway accepts from it afterwards still locks the key.
	 *
	 * @testWith ["post"]
	 *           ["report"]
	 *           ["withdrawal"]
	 */
	public function testAnAcceptanceInARunOlderThanTheRefusalLocksTheKeyAgain(string $what): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron();
		$answer = array('report' => self::counted(), 'withdrawal' => self::confirmed());
		if ($what === 'post')
		{
			// Not taken, and no pause of sending: it goes again with the run.
			$this->gateway->answer(202, array('przyjete' => array()));
			$this->board->user->data['user_id'] = Board::USER;
			$this->board->posting('Wpis, który czeka na przebieg.');
		}
		else if ($what === 'report')
		{
			$this->wronglyBlocked('Drugi testowy wpis o pogodzie.');
		}
		else
		{
			$this->board->reporter->withdraw_one('phpbb:7', time());
		}
		$sent = count($this->gateway->requests);
		$this->gateway->script[] = function (array $ids) use ($what, $answer) {
			$this->refusedPost($this->board->another_process());
			return isset($answer[$what]) ? $answer[$what] : array('status' => 202, 'body' => json_encode(array('przyjete' => $ids)));
		};
		$this->cron(time() + 400);
		self::assertCount($sent + 2, $this->gateway->requests, 'the run\'s request and the refused one');

		$this->board = $this->board->another_process();
		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(Board::KEY, $this->board->settings->api_key(), 'the key works: it can take the text back');
	}

	/**
	 * The settings page saved by a request that loaded its configuration before the acceptance: the
	 * key field is locked by what the database says now.
	 */
	public function testASettingsPageOlderThanTheAcceptanceDoesNotReplaceTheKey(): void
	{
		$this->relayedAndRefused();
		$page = $this->board->another_process();
		$this->board->posting('Przyjęty wpis.');

		$this->board = $page;
		$this->save(array('minos_api_key' => self::KEY_B));

		self::assertSame(array(Board::KEY, Board::GATEWAY), $this->keyAndAddress(), 'the key works: it can take the text back');
		self::assertStringContainsString($this->board->language->lang('MINOS_ERROR_KEY_RELAYED'), $this->template->vars['ERROR_MSG']);
	}

	/**
	 * The other way round: a request that still has an earlier refusal in its configuration records
	 * the new one, so a key that is gone does not lock the administrator out.
	 */
	public function testARefusalAfterAnAcceptanceAnotherRequestSawIsRecorded(): void
	{
		$this->relayedAndRefused();
		$older = $this->board->another_process();
		$this->board->posting('Przyjęty wpis.');
		self::assertSame(0, $this->board->another_process()->settings->key_unknown_since(hash('sha256', Board::KEY)));

		$this->refusedPost($older);

		$this->board = $this->board->another_process();
		$this->save(array('minos_api_key' => self::KEY_B));
		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	/**
	 * What a request that began before a change of the key is answered says nothing about the new
	 * key: its refusal stays, and it can be replaced.
	 *
	 * @testWith ["refused"]
	 *           ["accepted"]
	 */
	public function testALateAnswerUnderTheOldKeyLeavesTheRefusalOfTheNewOne(string $answer): void
	{
		$this->relayedAndRefused();
		$older = $this->board->another_process();
		$older->settings->api_key();
		$this->save(array('minos_api_key' => self::KEY_B));
		$this->board->report_queue->mark_relayed(99, time(), hash('sha256', self::KEY_B));
		$this->refusedPost();

		if ($answer === 'refused')
		{
			$this->refusedPost($older);
		}
		else
		{
			$older->posting('Przyjęty wpis.');
		}
		$last = end($this->gateway->requests);
		self::assertSame(Board::KEY, $last['headers']['X-Gateway-Key'], 'the older request went under the old key');

		$this->board = $this->board->another_process();
		$this->save(array('minos_api_key' => self::KEY_C));
		self::assertSame(self::KEY_C, $this->board->settings->api_key());
	}

	/**
	 * The same of an address: a late refusal from the earlier one does not take the place of the
	 * refusal at the forum's own.
	 */
	public function testALateRefusalFromTheEarlierAddressLeavesTheRefusalAtTheNewOne(): void
	{
		$this->relayedAndRefused(self::OTHER_GATEWAY);
		$older = $this->board->another_process();
		$this->save(array());
		$this->refusedPost();
		$this->refusedPost($older);
		$last = end($this->gateway->requests);
		self::assertStringStartsWith(self::OTHER_GATEWAY, $last['url'], 'the older request went to the earlier address');

		$this->board = $this->board->another_process();
		$this->save(array('minos_api_key' => self::KEY_B));
		self::assertSame(self::KEY_B, $this->board->settings->api_key());
	}

	/**
	 * A run that began under an earlier key sends its reports and withdrawals under the forum's key
	 * of now: the refusal it gets is about that one.
	 *
	 * @testWith ["report"]
	 *           ["withdrawal"]
	 */
	public function testARefusalInARunOlderThanTheKeyIsAboutTheKeyItSent(string $what): void
	{
		$this->consent(true);
		$older = $this->board->another_process();
		$older->settings->api_key();
		$this->board->configure(array(settings::CONSENT => 1), array(settings::API_KEY => self::KEY_B));
		$this->board->report_queue->mark_relayed(99, time(), hash('sha256', self::KEY_B));
		if ($what === 'report')
		{
			$this->wronglyBlocked();
		}
		else
		{
			$this->board->reporter->withdraw_one('phpbb:7', time());
		}
		$this->gateway->script[] = self::unknownKey();
		$older->sweeper()->sweep(time());
		self::assertSame(self::KEY_B, end($this->gateway->requests)['headers']['X-Gateway-Key']);

		$this->board = $this->board->another_process();
		$this->save(array('minos_api_key' => self::KEY_C));
		self::assertSame(self::KEY_C, $this->board->settings->api_key());
	}

	/**
	 * A refusal another request recorded between the reading and the writing is not lost.
	 */
	public function testForgettingARefusalLeavesOneRecordedMeanwhile(): void
	{
		$this->relayedAndRefused();
		$live = $this->board->settings_reader->read();
		$other = $this->board->another_process();
		$newer = hash('sha256', self::KEY_B) . ' ' . time() . ' ' . hash('sha256', Board::GATEWAY);
		$other->config->set(settings::KEY_REFUSED, $newer, false);

		$this->board->settings->key_accepted($live);

		self::assertSame($newer, $this->board->another_process()->config[settings::KEY_REFUSED]);
	}

	/**
	 * The same of recording: a refusal another request recorded after the reading stands.
	 */
	public function testRecordingARefusalLeavesOneRecordedMeanwhile(): void
	{
		$live = $this->board->settings_reader->read();
		$newer = hash('sha256', self::KEY_B) . ' ' . time() . ' ' . hash('sha256', Board::GATEWAY);
		$this->board->another_process()->config->set(settings::KEY_REFUSED, $newer, false);

		$this->board->settings->record_error(401, 'brak_klucza', time(), settings::ROUTE_POSTS, $live);

		self::assertSame($newer, $this->board->another_process()->config[settings::KEY_REFUSED]);

		// Nothing recorded in between: it is recorded.
		$this->board->settings->record_error(401, 'brak_klucza', time(), settings::ROUTE_POSTS, $this->board->settings_reader->read());
		self::assertGreaterThan(0, $this->board->another_process()->settings->key_unknown_since(hash('sha256', Board::KEY)));
	}

	/**
	 * @return array{0:string,1:string} The key and the address as another request finds them.
	 */
	private function keyAndAddress(): array
	{
		$stored = $this->board->another_process()->settings;
		return array($stored->api_key(), $stored->gateway_url());
	}

	/**
	 * A post the gateway answers with its `401 brak_klucza`.
	 *
	 * @param Board|null $board The request it comes from; the test's own by default.
	 * @return void
	 */
	private function refusedPost(?Board $board = null): void
	{
		$board = $board ?: $this->board;
		array_unshift($this->gateway->script, self::unknownKey());
		$board->user->data['user_id'] = Board::USER;
		$board->posting('Odrzucony wpis.');
	}

	/**
	 * A text relayed under the forum's key with the consent on, and then a post the gateway answers
	 * with its `401 brak_klucza`.
	 *
	 * @param string $address The gateway's address the post goes to.
	 * @return void
	 */
	private function relayedAndRefused(string $address = Board::GATEWAY): void
	{
		$this->consent(true);
		$this->wronglyBlocked();
		$this->cron();
		$this->board->configure(array(settings::CONSENT => 1, settings::GATEWAY_URL => $address));
		$this->refusedPost();
		$fingerprint = hash('sha256', Board::KEY);
		self::assertTrue($this->board->report_queue->texts_relayed_under($fingerprint));
		self::assertGreaterThan(0, $this->board->settings->key_unknown_since($fingerprint));
	}
}
