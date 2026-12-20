<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\event;

use minos\moderation\platform\forum;
use minos\moderation\service\reporter;
use minos\moderation\service\settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Sees a MODERATOR's decision against a verdict the extension holds (the plugins' shared
 * rule R1 of client-php's `docs/plugin-behaviour.md`) and hands it to {@see reporter}.
 *
 * phpBB changes a post's visibility in one place, `content_visibility::set_post_visibility()`,
 * which every path of a moderator goes through - approving or restoring from the MCP queue
 * (`mcp_queue::approve_posts()`), restoring a soft-deleted post or topic, soft-deleting from
 * the posting form or the MCP - and which triggers `core.set_post_visibility_after` with the
 * user who acted. A disapproval from the queue deletes the post
 * (`core.disapprove_posts_after`). Verified against phpBB's source (see "phpBB APIs" in
 * `docs/development.md`).
 *
 * A decision counts only when a person made it: the extension's own changes carry the guest's
 * id (`forum::set_visibility`), so its failure mode and its late verdicts (A3, A6) are never
 * reported; the acting user must be the request's user and a moderator of the forum
 * (`m_approve` to make visible, `m_softdelete` or `m_delete` to hide), and not the post's own
 * author (a deletion the author asked for is no moderation decision). Switched off, the
 * extension does nothing (F3), so no decision is taken up.
 */
class decisions implements EventSubscriberInterface
{
	/** @var settings */
	protected $settings;

	/** @var reporter */
	protected $reporter;

	/** @var forum */
	protected $forum;

	/** @var \phpbb\auth\auth */
	protected $auth;

	/** @var \phpbb\user */
	protected $user;

	/**
	 * @param settings         $settings The administrator's settings.
	 * @param reporter         $reporter Queues the report.
	 * @param forum            $forum    phpBB's posts.
	 * @param \phpbb\auth\auth $auth     The request's permissions.
	 * @param \phpbb\user      $user     The request's user.
	 */
	public function __construct(settings $settings, reporter $reporter, forum $forum, \phpbb\auth\auth $auth, \phpbb\user $user)
	{
		$this->settings = $settings;
		$this->reporter = $reporter;
		$this->forum = $forum;
		$this->auth = $auth;
		$this->user = $user;
	}

	/**
	 * {@inheritdoc}
	 */
	public static function getSubscribedEvents()
	{
		return array(
			'core.set_post_visibility_after' => 'visibility_changed',
			'core.disapprove_posts_after'    => 'posts_disapproved',
		);
	}

	/**
	 * Posts were made visible or soft-deleted.
	 *
	 * @param \phpbb\event\data $event `visibility` (ITEM_APPROVED, ITEM_DELETED, ITEM_REAPPROVE),
	 *     `post_id` (the posts; empty for a whole topic), `topic_id`, `forum_id`, `user_id`, `time`.
	 * @return void
	 */
	public function visibility_changed($event)
	{
		if ((int) $event['visibility'] === ITEM_APPROVED)
		{
			$label = 'bezpieczne';
			$permissions = array('m_approve');
		}
		else if ((int) $event['visibility'] === ITEM_DELETED)
		{
			$label = 'zablokowane';
			$permissions = array('m_softdelete', 'm_delete');
		}
		else
		{
			return;
		}
		if (!$this->settings->enabled() || !$this->by_a_moderator((int) $event['user_id'], (int) $event['forum_id'], $permissions))
		{
			return;
		}
		$post_ids = array_filter((array) $event['post_id']);
		if (!$post_ids)
		{
			// A whole topic (`set_topic_visibility()`): phpBB passes no post ids.
			$post_ids = $this->forum->posts_changed_by((int) $event['topic_id'], (int) $event['visibility'], (int) $event['user_id'], (int) $event['time']);
			if ($label === 'zablokowane' && count($post_ids) !== 1)
			{
				// A topic soft-deleted whole is one decision about a topic, not one wrong verdict
				// per post (R1, R5): nothing is reported. A topic of one post - which phpBB also
				// hides this way - is the decision about that post.
				return;
			}
		}
		foreach ($post_ids as $post_id)
		{
			$this->guarded((int) $post_id, function () use ($post_id, $label) {
				$post = $this->forum->load_post((int) $post_id);
				if ($post !== null && (int) $post['poster_id'] !== (int) $this->user->data['user_id'])
				{
					$this->reporter->decided($post, $label, time());
				}
			});
		}
	}

	/**
	 * Posts were disapproved: phpBB deleted them from the queue. A post the gateway let through
	 * that a moderator rejects is a decision to `zablokowane`.
	 *
	 * @param \phpbb\event\data $event `post_info` (the posts, by id, with their data).
	 * @return void
	 */
	public function posts_disapproved($event)
	{
		if (!$this->settings->enabled())
		{
			return;
		}
		foreach ((array) $event['post_info'] as $post_id => $post)
		{
			if (!is_array($post) || !isset($post['forum_id'], $post['poster_id'])
				|| !$this->by_a_moderator((int) $this->user->data['user_id'], (int) $post['forum_id'], array('m_approve'))
				|| (int) $post['poster_id'] === (int) $this->user->data['user_id'])
			{
				continue;
			}
			$this->guarded((int) $post_id, function () use ($post_id, $post) {
				$this->reporter->decided(array('post_id' => (int) $post_id) + $post, 'zablokowane', time());
			});
		}
	}

	/**
	 * Whether a moderator acted: a real user (never the extension's own guest), the user of
	 * this request, with one of the permissions on the forum.
	 *
	 * @param int               $user_id     Who changed the post.
	 * @param int               $forum_id    Where.
	 * @param array<int,string> $permissions Any of them is enough.
	 * @return bool
	 */
	protected function by_a_moderator($user_id, $forum_id, array $permissions)
	{
		if ($user_id <= ANONYMOUS || $user_id !== (int) $this->user->data['user_id'])
		{
			return false;
		}
		foreach ($permissions as $permission)
		{
			if ($this->auth->acl_get($permission, $forum_id))
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * A report that cannot be queued never breaks the moderator's action: it is logged (step
	 * and post id) and the moderator's decision stands (F6).
	 *
	 * @param int      $post_id The post.
	 * @param callable $work    The step.
	 * @return void
	 */
	protected function guarded($post_id, callable $work)
	{
		try
		{
			$work();
		}
		catch (\Throwable $e)
		{
			$this->forum->log_failure('decision', (int) $post_id);
		}
	}
}
