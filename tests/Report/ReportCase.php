<?php

namespace minos\moderation\tests\Report;

use minos\moderation\controller\acp;
use minos\moderation\service\pending_store;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\FormRequest;
use minos\moderation\tests\Fake\MemoryTemplate;
use minos\moderation\tests\Fake\RecordingTransport;
use PHPUnit\Framework\TestCase;

/**
 * A board with a moderator, and the posts a verdict was delivered for.
 */
abstract class ReportCase extends TestCase
{
	/** The moderator. */
	const MODERATOR = 5;

	/** @var Board */
	protected $board;

	/** @var RecordingTransport */
	protected $gateway;

	protected function setUp(): void
	{
		$this->gateway = new RecordingTransport();
		$this->board = Board::open(':memory:', $this->gateway);
	}

	/**
	 * A post the gateway judged: sent, its verdict delivered through the webhook.
	 *
	 * @param string              $qualification `bezpieczne`, `ocenzurowane`, `zablokowane` or `nieocenione`.
	 * @param array<string,mixed> $extra         More of the payload (`kategorie`, `wersja`, ...).
	 * @param string              $text          The post's text.
	 * @return int The post id.
	 */
	protected function judged(string $qualification, array $extra = array(), string $text = 'Zwykły testowy wpis o pogodzie.'): int
	{
		$id = $this->board->posting($text)['post_id'];
		$payload = $extra + array(
			'id'           => 'phpbb:' . $id,
			'status'       => ($qualification === 'nieocenione') ? 'nieocenione' : 'ocenione',
			'kwalifikacja' => $qualification,
			'kategorie'    => array(),
			'wsparcie'     => false,
			'wersja'       => '3f0c9a41d2b7e8c5',
		);
		if ($qualification === 'ocenzurowane' && !isset($payload['ocenzurowany']))
		{
			// The title and the blank line stay; every letter of the text is masked.
			$payload['ocenzurowany'] = $this->board->title($id) . "\n\n" . preg_replace('/\S/u', '█', $text);
		}
		self::assertSame(200, $this->board->deliver($payload));
		return $id;
	}

	/**
	 * What phpBB does when a moderator acts: the request's user is theirs, with the
	 * permissions the test grants.
	 *
	 * @param array<int,string> $permissions Their grants.
	 * @return void
	 */
	protected function asModerator(array $permissions = array('m_approve', 'm_softdelete')): void
	{
		$this->board->user->data['user_id'] = self::MODERATOR;
		foreach ($permissions as $permission)
		{
			$this->board->auth->global[$permission] = true;
		}
	}

	/**
	 * A moderator makes a post visible (the MCP queue's approval, or a restoration).
	 *
	 * @param int $post_id The post.
	 * @return void
	 */
	protected function restore(int $post_id): void
	{
		$this->visibility(ITEM_APPROVED, $post_id);
	}

	/**
	 * A moderator soft-deletes a post.
	 *
	 * @param int $post_id The post.
	 * @return void
	 */
	protected function hide(int $post_id): void
	{
		$this->visibility(ITEM_DELETED, $post_id);
	}

	/**
	 * `content_visibility::set_post_visibility()` as the request's user.
	 *
	 * @param int $visibility The new visibility.
	 * @param int $post_id    The post.
	 * @return void
	 */
	protected function visibility(int $visibility, int $post_id): void
	{
		$post = $this->board->post($post_id);
		$this->board->visibility->set_post_visibility($visibility, array($post_id), (int) $post['topic_id'], (int) $post['forum_id'],
			(int) $this->board->user->data['user_id'], time(), '', true, true);
	}

	/**
	 * The queued reports of a post, oldest first.
	 *
	 * @param int $post_id The post.
	 * @return array<int,array<string,mixed>>
	 */
	protected function reports(int $post_id): array
	{
		return array_values($this->board->report_queue->reports_of('phpbb:' . $post_id));
	}

	/**
	 * A post's report taken by a run and on its way with its text under the current key, its
	 * answer still to come.
	 *
	 * @param int $post_id The post.
	 * @param int $now     Unix seconds.
	 * @return int The report's id.
	 */
	protected function onItsWay(int $post_id, int $now): int
	{
		$id = (int) $this->reports($post_id)[0]['report_id'];
		self::assertTrue($this->board->report_queue->claim_report($id, $now));
		$this->board->report_queue->mark_relayed($id, $now, $this->board->settings->key_fingerprint());
		return $id;
	}

	/**
	 * A reported post: blocked by the gateway, restored by a moderator.
	 *
	 * @param string $text The post's text.
	 * @return int The post id.
	 */
	protected function wronglyBlocked(string $text = 'Zwykły testowy wpis o pogodzie.'): int
	{
		$this->board->user->data['user_id'] = Board::USER;
		$id = $this->judged('zablokowane', array(), $text);
		$this->asModerator();
		$this->restore($id);
		return $id;
	}

	/**
	 * What the reports' requests were, in order: `REP(id)`, `REP(id+TEXT)`, `WD(all)`, `WD(id)`.
	 *
	 * @return array<int,string>
	 */
	protected function trace(): array
	{
		$trace = array();
		foreach ($this->gateway->requests as $request)
		{
			$body = json_decode($request['body'], true);
			if (substr($request['url'], -10) === '/wycofanie')
			{
				$trace[] = 'WD(' . (isset($body['wszystkie']) ? 'all' : $body['id']) . ')';
			}
			else if (substr($request['url'], -11) === '/zgloszenia')
			{
				$trace[] = 'REP(' . $body['id'] . (isset($body['tekst']) ? '+TEXT' : '') . ')';
			}
		}
		return $trace;
	}

	/** The gateway's confirmation of a withdrawal. */
	protected static function confirmed(): array
	{
		return array('status' => 200, 'body' => json_encode(array('wycofano' => true)));
	}

	/** The gateway's `200` for a report whose text the review took. */
	protected static function counted(): array
	{
		return array('status' => 200, 'body' => json_encode(array('zliczone' => true, 'przekazanie' => 'przekazane')));
	}

	/** The gateway's refusal of a key it does not know. */
	protected static function unknownKey(): array
	{
		return array('status' => 401, 'body' => json_encode(array('blad' => array('kod' => 'brak_klucza', 'komunikat' => 'Odmowa (test).'))));
	}

	/**
	 * The cron task at a moment.
	 *
	 * @param int|null $now Unix seconds; now by default.
	 * @return array<string,int>
	 */
	protected function cron(?int $now = null): array
	{
		return $this->board->sweeper()->sweep($now ?? time());
	}

	/**
	 * The requests sent to the report route.
	 *
	 * @return array<int,array{request:array,body:array<string,mixed>}>
	 */
	protected function sentReports(): array
	{
		return $this->gateway->to('/api/v1/b2b/zgloszenia');
	}

	/**
	 * The requests sent to the withdrawal route.
	 *
	 * @return array<int,array{request:array,body:array<string,mixed>}>
	 */
	protected function sentWithdrawals(): array
	{
		return $this->gateway->to('/api/v1/b2b/zgloszenia/wycofanie');
	}

	protected function consent(bool $on): void
	{
		$this->board->configure(array(settings::CONSENT => $on ? 1 : 0));
	}

	/** @var MemoryTemplate What the settings page last showed. */
	protected $template;

	/** The settings page, opened. */
	protected function display(): MemoryTemplate
	{
		return $this->form(array());
	}

	/**
	 * The settings page, saved: a ready extension's form, the consent as it is.
	 *
	 * @param array<string,string> $fields The fields that differ.
	 * @return void
	 */
	protected function save(array $fields): void
	{
		$this->form($fields + array('submit' => '1'));
	}

	/**
	 * @param array<string,string> $fields The form's fields.
	 * @return MemoryTemplate What the page shows.
	 */
	protected function form(array $fields): MemoryTemplate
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
		$controller = new acp($this->board->settings, $this->board->store, $this->board->forum, $this->board->reporter, $this->board->report_queue, $this->board->settings_reader,
			new FormRequest($fields), $this->template, $this->board->language, $this->board->log, $this->board->user, new \phpbb\controller\helper(), './', 'php');
		$controller->display('index.php?i=1');
		return $this->template;
	}
}
