<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\service;

use minos\moderation\platform\forum;

/**
 * A moderator's decision against a verdict the extension holds becomes a report in the
 * durable queue (the plugins' shared rules R1, R2, R3 and R5 of client-php's
 * `docs/plugin-behaviour.md`); {@see report_sender} sends it.
 *
 * What counts (R1): a moderator makes visible a post the gateway blocked
 * (`zablokowane` -> `bezpieczne`), or hides - soft-deletes or disapproves - one it let
 * through (`bezpieczne` or `ocenzurowane` -> `zablokowane`). Nothing is reported for a post
 * without a verdict (a time-out, `nieocenione`, a refusal, a row not sent), for the extension's
 * own decisions (they carry no user: `ANONYMOUS`; the events listener drops them), for the
 * verdict of the first 3000 characters of a longer post when it is not a block (S4a: not a
 * verdict on the post), or for a person who is not a moderator (the listener checks).
 *
 * Once per decision (R5): the label the decision gave is recorded on the row (`decided`) in
 * the transaction that queues the report; the same label again - an event repeated - queues
 * nothing, and a reversal is a new decision with its own report.
 *
 * The text is the text that was assessed (A1): kept only when the consent is on, and only when
 * the post's text now is the text sent for the verdict (its digest). The consent is read again
 * when the report is sent.
 */
class reporter
{
	/** @var settings */
	protected $settings;

	/** @var pending_store */
	protected $store;

	/** @var report_store */
	protected $reports;

	/** @var forum */
	protected $forum;

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/**
	 * @param settings                          $settings The administrator's settings.
	 * @param pending_store                     $store    The verdicts held.
	 * @param report_store                      $reports  The queues.
	 * @param forum                             $forum    The post's text.
	 * @param \phpbb\db\driver\driver_interface $db       The database.
	 */
	public function __construct(settings $settings, pending_store $store, report_store $reports, forum $forum, \phpbb\db\driver\driver_interface $db)
	{
		$this->settings = $settings;
		$this->store = $store;
		$this->reports = $reports;
		$this->forum = $forum;
		$this->db = $db;
	}

	/**
	 * A moderator gave a post a label.
	 *
	 * @param array<string,mixed> $post  The post, as {@see forum::load_post} reads it (null
	 *     for a post phpBB deleted: pass `post_id` only).
	 * @param string              $label `bezpieczne` (made visible) or `zablokowane` (hidden).
	 * @param int                 $now   Unix seconds.
	 * @return bool Whether a report was queued.
	 */
	public function decided(array $post, $label, $now)
	{
		$row = $this->store->find((int) $post['post_id']);
		if ($row === null || !in_array($row['status'], array(pending_store::HELD, pending_store::PUBLISHED, pending_store::MASKED, pending_store::DELETED), true)
			|| (string) $row['sent_md5'] === ''
			|| !in_array($label, array('bezpieczne', 'zablokowane'), true))
		{
			return false;
		}
		$given = (string) $row['verdict'];
		if ($label === 'bezpieczne')
		{
			$reportable = ($given === 'zablokowane');
		}
		else
		{
			$reportable = (($given === 'bezpieczne' || $given === 'ocenzurowane') && (int) $row['truncated'] === 0);
		}

		$this->db->sql_transaction('begin');
		try
		{
			if (!$this->store->set_decided((int) $row['post_id'], (int) $row['revision'], $label))
			{
				// The same decision again (an event repeated), or another revision's verdict.
				$this->db->sql_transaction('rollback');
				return false;
			}
			if ($reportable)
			{
				$categories = array_values(array_filter(explode(',', (string) $row['categories']), 'strlen'));
				sort($categories, SORT_STRING);
				$text = $this->assessed_text($post, (string) $row['sent_md5']);
				$this->reports->queue_report(array(
					'post_id'       => (int) $row['post_id'],
					'item_id'       => submitter::item_id((int) $row['post_id'], (int) $row['revision']),
					'wersja'        => (string) $row['wersja'],
					'from_label'    => $given,
					'from_category' => $categories ? $categories[0] : '',
					'to_label'      => $label,
					'profile'       => (string) $row['sent_profile'],
					'assessed_text' => $text,
					'text_md5'      => ($text !== '') ? md5($text) : '',
				), $now);
			}
			$this->db->sql_transaction('commit');
		}
		catch (\Throwable $e)
		{
			$this->db->sql_transaction('rollback');
			throw $e;
		}
		return $reportable;
	}

	/**
	 * Takes the consent back for every report (R6), under the current key and every other key a
	 * text left under: queued until the gateway confirms, with the text every waiting report
	 * holds deleted.
	 *
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function withdraw_all($now)
	{
		$this->reports->withdraw_everything($this->settings->key_fingerprint(), $now);
	}

	/**
	 * Takes the consent back for one reported post (R6), by the item id its report used.
	 *
	 * @param string $item_id The item id.
	 * @param int    $now     Unix seconds.
	 * @return void
	 */
	public function withdraw_one($item_id, $now)
	{
		$this->reports->queue_withdrawal(report_store::ONE, $item_id, $now, $this->settings->key_fingerprint());
	}

	/**
	 * The text that was assessed, when the consent is on and the post still has it.
	 *
	 * @param array<string,mixed> $post     The post.
	 * @param string              $sent_md5 The digest of the text sent for the verdict.
	 * @return string '' for no text.
	 */
	protected function assessed_text(array $post, $sent_md5)
	{
		if (!$this->settings->consent() || !isset($post['post_text']))
		{
			return '';
		}
		try
		{
			$whole = $this->forum->text_of($post);
		}
		catch (\Throwable $e)
		{
			// A post phpBB passed us without what the text needs: no text, the report goes.
			return '';
		}
		if ($whole === null)
		{
			return '';
		}
		$text = forum::first_chars($whole);
		return ($text !== '' && hash_equals($sent_md5, md5($text))) ? $text : '';
	}
}
