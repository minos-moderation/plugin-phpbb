<?php

namespace minos\moderation\tests\Report;

use minos\moderation\migrations\report_queue;
use minos\moderation\service\pending_store;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;

/**
 * Rules R1 (what is reported, once, when a moderator decides against a verdict), R2 (what the
 * report carries) and R5 (one report per decision), and R3's default: the consent is off.
 */
final class ReportDecisionTest extends ReportCase
{
	public function testAModeratorRestoringABlockedPostReportsItOnce(): void
	{
		$id = $this->judged('zablokowane', array('kategorie' => array('spam', 'obraza')));
		self::assertSame(pending_store::HELD, $this->board->row($id)['status']);
		$this->asModerator();

		$this->restore($id);

		$reports = $this->reports($id);
		self::assertCount(1, $reports);
		self::assertSame(array(
			'item_id'       => 'phpbb:' . $id,
			'wersja'        => '3f0c9a41d2b7e8c5',
			'from_label'    => 'zablokowane',
			'from_category' => 'obraza',
			'to_label'      => 'bezpieczne',
			'profile'       => 'forum_adult',
			'status'        => report_store::QUEUED,
		), array_intersect_key($reports[0], array_flip(array('item_id', 'wersja', 'from_label', 'from_category', 'to_label', 'profile', 'status'))),
			'R2: the id as sent, the verdict\'s wersja, the first category of the sorted list, the profile');
		self::assertSame('', $reports[0]['assessed_text'], 'R3: no consent, no text');
		self::assertSame(array(), $this->sentReports(), 'queued; the cron task sends it');
	}

	public function testTheProfileIsTheOneThePostWasAssessedOn(): void
	{
		$this->board->configure(array(settings::PROFILE => 'forum_teen'));
		$id = $this->judged('zablokowane');
		$this->board->configure(array(settings::PROFILE => 'forum_adult'));
		$this->asModerator();

		$this->restore($id);

		self::assertSame('forum_teen', $this->reports($id)[0]['profile']);
	}

	public function testTheItemIdIsTheRevisionTheVerdictWasGivenFor(): void
	{
		$id = $this->board->posting('Pierwsza wersja wpisu.')['post_id'];
		$this->board->edit($id, 'Druga wersja wpisu.');
		self::assertSame('1', $this->board->row($id)['revision']);
		$this->board->deliver(array('id' => 'phpbb:' . $id . '.1', 'status' => 'ocenione', 'kwalifikacja' => 'zablokowane',
			'kategorie' => array(), 'wsparcie' => false, 'wersja' => null));
		$this->asModerator();

		$this->restore($id);

		$reports = $this->board->report_queue->reports_of('phpbb:' . $id . '.1');
		self::assertCount(1, $reports);
		self::assertSame('', array_values($reports)[0]['wersja'], 'a verdict without wersja: none');
	}

	public function testHidingAPublishedPostTheGatewayLetThroughIsAReportToBlocked(): void
	{
		$id = $this->judged('bezpieczne');
		self::assertSame(pending_store::PUBLISHED, $this->board->row($id)['status']);
		$this->asModerator();

		$this->hide($id);

		$reports = $this->reports($id);
		self::assertCount(1, $reports);
		self::assertSame(array('bezpieczne', '', 'zablokowane'), array($reports[0]['from_label'], $reports[0]['from_category'], $reports[0]['to_label']));
	}

	public function testAWholeTopicRestoredByAModeratorIsReadPostByPost(): void
	{
		$id = $this->judged('zablokowane');
		$other = $this->judged('zablokowane');
		$this->asModerator();
		$post = $this->board->post($id);

		// `set_topic_visibility()`: no post ids; phpBB stamps what it changed with user and time.
		$this->board->visibility->set_post_visibility(ITEM_APPROVED, false, (int) $post['topic_id'], (int) $post['forum_id'], self::MODERATOR, time(), '', true, true);

		self::assertCount(1, $this->reports($id));
		self::assertSame(array(), $this->reports($other), 'another topic is not touched');
	}

	public function testHidingAMaskedPostReportsTheCensoredLabel(): void
	{
		$id = $this->judged('ocenzurowane', array('kategorie' => array('wulgarnosc')));
		self::assertSame(pending_store::MASKED, $this->board->row($id)['status']);
		$this->asModerator();

		$this->hide($id);

		self::assertSame(array('ocenzurowane', 'wulgarnosc', 'zablokowane'),
			array($this->reports($id)[0]['from_label'], $this->reports($id)[0]['from_category'], $this->reports($id)[0]['to_label']));
	}

	public function testApprovingAPostHeldAfterABlockUnderTheDeleteSettingIsAReportToo(): void
	{
		$this->board->configure(array(settings::BLOCKED => settings::BLOCKED_DELETE));
		$id = $this->judged('zablokowane');
		self::assertSame(pending_store::DELETED, $this->board->row($id)['status']);
		$this->asModerator();

		$this->restore($id);

		self::assertCount(1, $this->reports($id));
	}

	public function testDisapprovingAHeldCensoredPostIsADecisionToBlocked(): void
	{
		$this->board->configure(array(settings::CENSORED => settings::HOLD));
		$id = $this->judged('ocenzurowane');
		self::assertSame(pending_store::HELD, $this->board->row($id)['status']);
		$this->asModerator();
		$post = $this->board->post($id);

		$this->board->decisions->posts_disapproved(new \phpbb\event\data(array('post_info' => array($id => $post))));

		self::assertSame(array('ocenzurowane', 'zablokowane'), array($this->reports($id)[0]['from_label'], $this->reports($id)[0]['to_label']));
	}

	public function testDisapprovingABlockedPostAgreesWithTheGateway(): void
	{
		$id = $this->judged('zablokowane');
		$this->asModerator();

		$this->board->decisions->posts_disapproved(new \phpbb\event\data(array('post_info' => array($id => $this->board->post($id)))));

		self::assertSame(array(), $this->reports($id));
	}

	public function testNothingIsReportedForAPostWithoutAVerdict(): void
	{
		// nieocenione: a gateway answer that is no verdict.
		$unassessed = $this->judged('nieocenione');
		// Still waiting for a verdict.
		$waiting = $this->board->posting('Wpis czekający na werdykt.')['post_id'];
		// A time-out: the failure mode's own outcome.
		$late = $this->board->posting('Wpis, na który werdykt nie nadszedł.')['post_id'];
		$this->board->db->sql_query('UPDATE phpbb_minos_pending SET submitted_at = submitted_at - 7200 WHERE post_id = ' . $late);
		$this->cron();
		self::assertSame(pending_store::VERDICT_TIMEOUT, $this->board->row($late)['verdict']);
		$this->asModerator();

		foreach (array($unassessed, $waiting, $late) as $id)
		{
			$this->restore($id);
			$this->hide($id);
			self::assertSame(array(), $this->reports($id), 'post ' . $id);
		}
	}

	public function testThePluginsOwnDecisionsAreNeverReported(): void
	{
		// A late verdict takes a fail-open publication back to the queue (A3): its own decision.
		$this->board->configure(array(settings::FAIL_MODE => settings::FAIL_OPEN));
		$id = $this->board->posting('Wpis opublikowany bez oceny.')['post_id'];
		$this->board->db->sql_query('UPDATE phpbb_minos_pending SET submitted_at = submitted_at - 7200 WHERE post_id = ' . $id);
		$this->cron();
		self::assertSame(ITEM_APPROVED, (int) $this->board->post($id)['post_visibility']);
		self::assertSame(200, $this->board->deliver(array('id' => 'phpbb:' . $id, 'status' => 'ocenione', 'kwalifikacja' => 'zablokowane',
			'kategorie' => array(), 'wsparcie' => false, 'wersja' => '3f0c9a41d2b7e8c5')));
		self::assertSame(ITEM_REAPPROVE, (int) $this->board->post($id)['post_visibility']);

		self::assertSame(array(), $this->reports($id));
		self::assertSame('', $this->board->row($id)['decided']);
	}

	public function testAnApprovalByTheExtensionItselfIsNeverReported(): void
	{
		// The same events, with the guest as the user: what forum::approve() and soft_delete() do.
		$id = $this->judged('bezpieczne');
		$this->asModerator();
		$post = $this->board->post($id);
		$this->board->visibility->set_post_visibility(ITEM_DELETED, array($id), (int) $post['topic_id'], (int) $post['forum_id'], ANONYMOUS, time(), '', true, true);

		self::assertSame(array(), $this->reports($id));
	}

	public function testTheGuestsOwnChangeIsNeverAModeratorsEvenInTheGuestsRequest(): void
	{
		// The webhook's and the cron task's request is the guest's; the extension acts as the guest.
		$id = $this->judged('bezpieczne');
		$this->board->user->data['user_id'] = ANONYMOUS;
		$this->board->auth->global['m_softdelete'] = true;
		$post = $this->board->post($id);

		$this->board->visibility->set_post_visibility(ITEM_DELETED, array($id), (int) $post['topic_id'], (int) $post['forum_id'], ANONYMOUS, time(), '', true, true);

		self::assertSame(array(), $this->reports($id));
	}

	public function testAPersonWhoIsNotAModeratorIsNotReported(): void
	{
		$id = $this->judged('bezpieczne');
		$this->board->user->data['user_id'] = 9;

		$this->hide($id);

		self::assertSame(array(), $this->reports($id));
	}

	public function testAnAuthorDeletingTheirOwnPostIsNotAModerationDecision(): void
	{
		$id = $this->judged('bezpieczne');
		// The moderator is also the author: the deletion is the author's.
		$this->board->db->sql_query('UPDATE phpbb_posts SET poster_id = ' . self::MODERATOR . ' WHERE post_id = ' . $id);
		$this->asModerator();

		$this->hide($id);

		self::assertSame(array(), $this->reports($id));
	}

	public function testAChangeByAnotherUserThanTheRequestsIsNotTrusted(): void
	{
		$id = $this->judged('bezpieczne');
		$this->asModerator();
		$post = $this->board->post($id);

		$this->board->visibility->set_post_visibility(ITEM_DELETED, array($id), (int) $post['topic_id'], (int) $post['forum_id'], 8, time(), '', true, true);

		self::assertSame(array(), $this->reports($id));
	}

	public function testADecisionThatAgreesWithTheGatewayIsNoReport(): void
	{
		$blocked = $this->judged('zablokowane');
		$let_through = $this->judged('bezpieczne');
		$this->asModerator();

		$this->hide($blocked);
		$this->restore($let_through);

		self::assertSame(array(), $this->reports($blocked));
		self::assertSame(array(), $this->reports($let_through));
	}

	public function testTheBeginningOfALongerPostIsNoVerdictOnItToLetThrough(): void
	{
		// S4a: `bezpieczne` about the first 3000 characters is not a verdict on the post.
		$id = $this->judged('bezpieczne', array(), str_repeat('Słowo. ', 600));
		self::assertSame('1', $this->board->row($id)['truncated']);
		$this->asModerator();

		$this->hide($id);

		self::assertSame(array(), $this->reports($id));
	}

	public function testOneReportPerDecisionAndAReversalIsANewDecision(): void
	{
		$id = $this->judged('zablokowane');
		$this->asModerator();

		$this->restore($id);
		$this->board->decisions->visibility_changed(new \phpbb\event\data(array('visibility' => ITEM_APPROVED, 'post_id' => array($id),
			'forum_id' => Board::FORUM, 'user_id' => self::MODERATOR)));
		self::assertCount(1, $this->reports($id), 'the same decision, an event repeated: one report');

		$this->hide($id);
		self::assertCount(1, $this->reports($id), 'back to the gateway\'s label: nothing to report');

		$this->restore($id);
		self::assertCount(2, $this->reports($id), 'a new decision has its own report');
	}

	public function testARetryOfAReportIsNotASecondOne(): void
	{
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		$this->gateway->refuse(503, 'licznik_niedostepny', 30);

		$this->cron();
		$this->cron(time() + 31);

		self::assertCount(2, $this->sentReports(), 'sent twice: the same report');
		self::assertSame($this->sentReports()[0]['body'], $this->sentReports()[1]['body']);
		self::assertCount(1, $this->reports($id));
	}

	public function testSwitchedOffNoDecisionIsTakenUp(): void
	{
		$id = $this->judged('zablokowane');
		$this->board->configure(array(settings::ENABLED => 0));
		$this->asModerator();

		$this->restore($id);

		self::assertSame(array(), $this->reports($id));
	}

	public function testAnEditStartsAFreshDecisionForTheNewRevision(): void
	{
		$id = $this->judged('zablokowane');
		$this->asModerator();
		$this->restore($id);
		self::assertSame('bezpieczne', $this->board->row($id)['decided']);

		$this->board->db->sql_query('UPDATE phpbb_posts SET post_visibility = ' . ITEM_REAPPROVE . ' WHERE post_id = ' . $id);
		$this->board->db->sql_query('UPDATE phpbb_minos_pending SET verdict = \'timeout\', status = \'held\' WHERE post_id = ' . $id);
		$this->board->edit($id, 'Poprawiony tekst wpisu.');

		self::assertSame(array('1', ''), array($this->board->row($id)['revision'], $this->board->row($id)['decided']));
	}

	public function testTheConsentIsOffOnAFreshInstallAndAnUpgrade(): void
	{
		$migration = new report_queue(new \phpbb\config\config(), $this->board->db, null, './', 'php', 'phpbb_');
		$data = $migration->update_data();

		self::assertContains(array('config.add', array(settings::CONSENT, 0)), $data, 'never switched on by a migration');
		self::assertFalse($this->board->settings->consent(), 'a board without the setting reads it as off');
	}

	public function testTheTextIsKeptOnlyWithTheConsentAndOnlyAsAssessed(): void
	{
		$this->consent(true);
		$text = 'Tekst, który ocenił brama.';
		$id = $this->judged('zablokowane', array(), $text);
		$this->asModerator();

		$this->restore($id);

		$report = $this->reports($id)[0];
		self::assertSame($this->board->title($id) . "\n\n" . $text, $report['assessed_text'], 'A1: the text that was sent for the verdict');
		self::assertSame(md5($report['assessed_text']), $report['text_md5']);
		self::assertSame($report['text_md5'], $this->board->row($id)['sent_md5']);
	}

	public function testATextChangedSinceTheAssessmentIsNeverKept(): void
	{
		$this->consent(true);
		$id = $this->judged('zablokowane', array(), 'Tekst oceniony przez bramę.');
		// Changed other than through the posting form (which would start a new revision).
		$this->board->db->sql_query("UPDATE phpbb_posts SET post_text = '" . $this->board->xml('Zupełnie inny tekst.') . "' WHERE post_id = " . $id);
		$this->asModerator();

		$this->restore($id);

		self::assertCount(1, $this->reports($id), 'the labels are still reported');
		self::assertSame('', $this->reports($id)[0]['assessed_text'], 'without a text the gateway did not assess');
	}
}
