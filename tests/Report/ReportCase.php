<?php

namespace minos\moderation\tests\Report;

use minos\moderation\service\pending_store;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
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
}
