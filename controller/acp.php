<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation\controller;

use minos\moderation\platform\forum;
use minos\moderation\service\pending_store;
use minos\moderation\service\report_store;
use minos\moderation\service\reporter;
use minos\moderation\service\settings;
use minos\moderation\service\settings_reader;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The ACP page "Minos": the settings, the webhook URL to register with the key, the
 * gateway's pause of sending (the key's limits, an overload, an unavailable gateway) until
 * its next acceptance, the last refusal of the gateway, the deliveries whose signature the
 * webhook refused (a wrong secret, a drifting clock), how long the gateway's verdicts took
 * and how many of each it gave in the last 7 days, and the posts the extension handled lately.
 *
 * The key and the secret are write-only here: the form never carries them back, the page
 * shows a prefix of each, and an empty field keeps the stored value.
 */
class acp
{
	/** The form key. */
	const FORM_KEY = 'minos_moderation_acp';

	/** Rows in the list of recent posts. */
	const RECENT = 50;

	/** Days the verdict times and counts cover. */
	const STATS_DAYS = 7;

	/** Waiting posts whose moderators are e-mailed when the assessment is switched off. */
	const NOTIFY_LIMIT = 1000;

	/** The webhook route's name. */
	const WEBHOOK_ROUTE = 'minos_moderation_webhook';

	/** @var settings */
	protected $settings;

	/** @var pending_store */
	protected $store;

	/** @var forum */
	protected $forum;

	/** @var reporter */
	protected $reporter;

	/** @var report_store */
	protected $reports;

	/** @var settings_reader */
	protected $reader;

	/** @var \phpbb\request\request_interface */
	protected $request;

	/** @var \phpbb\template\template */
	protected $template;

	/** @var \phpbb\language\language */
	protected $language;

	/** @var \phpbb\log\log_interface */
	protected $log;

	/** @var \phpbb\user */
	protected $user;

	/** @var \phpbb\controller\helper */
	protected $helper;

	/** @var string */
	protected $root_path;

	/** @var string */
	protected $php_ext;

	/**
	 * @param settings                         $settings  The administrator's settings.
	 * @param pending_store                    $store     The pending rows.
	 * @param forum                            $forum     The board's user groups; the queue's notices.
	 * @param reporter                         $reporter  Takes the consent back (R6).
	 * @param report_store                     $reports   What waits to be sent.
	 * @param settings_reader                  $reader    The settings as they are now.
	 * @param \phpbb\request\request_interface $request   The form.
	 * @param \phpbb\template\template         $template  The page.
	 * @param \phpbb\language\language         $language  The texts.
	 * @param \phpbb\log\log_interface         $log       The admin log.
	 * @param \phpbb\user                      $user      The administrator.
	 * @param \phpbb\controller\helper         $helper    The webhook URL.
	 * @param string                           $root_path phpBB's root path.
	 * @param string                           $php_ext   `php`.
	 */
	public function __construct(settings $settings, pending_store $store, forum $forum, reporter $reporter, report_store $reports, settings_reader $reader, \phpbb\request\request_interface $request,
		\phpbb\template\template $template, \phpbb\language\language $language, \phpbb\log\log_interface $log,
		\phpbb\user $user, \phpbb\controller\helper $helper, $root_path, $php_ext)
	{
		$this->settings = $settings;
		$this->store = $store;
		$this->forum = $forum;
		$this->reporter = $reporter;
		$this->reports = $reports;
		$this->reader = $reader;
		$this->request = $request;
		$this->template = $template;
		$this->language = $language;
		$this->log = $log;
		$this->user = $user;
		$this->helper = $helper;
		$this->root_path = $root_path;
		$this->php_ext = $php_ext;
	}

	/**
	 * Handles the form and fills the page.
	 *
	 * @param string $u_action The page's URL.
	 * @return void
	 */
	public function display($u_action)
	{
		$this->language->add_lang('acp', 'minos/moderation');
		add_form_key(self::FORM_KEY);

		$errors = array();
		$saved = false;
		$groups = $this->forum->groups();
		if ($this->request->is_set_post('submit'))
		{
			if (!check_form_key(self::FORM_KEY))
			{
				$errors[] = 'FORM_INVALID';
			}
			else
			{
				$was_enabled = $this->settings->enabled();
				$had_consent = $this->settings->consent();
				$form = $this->read_form();
				$consent_off = ($had_consent && empty($form['consent']));
				if ($consent_off)
				{
					// The consent is switched off only after its withdrawal is queued (below): a
					// failure in between leaves it on, and the next save tries again.
					unset($form['consent']);
				}
				if ($this->key_is_replaced($form['api_key'], $form['gateway_url']))
				{
					// Texts were relayed under this key and no withdrawal was confirmed under it:
					// only this key can take them back at the review.
					$errors = array('MINOS_ERROR_KEY_RELAYED');
				}
				else
				{
					$errors = $this->settings->save($form, array_column($groups, 'group_id'));
				}
				if (!$errors)
				{
					$saved = true;
					$this->settings->forget_withdrawal_ended((int) $this->request->variable('minos_withdrawal_ended', 0));
					if ($this->settings->leaving_interrupted(time()))
					{
						// The administrator goes on using the extension: the reports may leave again.
						$this->settings->set_leaving(0);
					}
					if (!$was_enabled && $this->settings->enabled())
					{
						// Switched on again: what waited is sent again, with a fresh time-out.
						$this->store->restart_waiting(time());
					}
					else if ($was_enabled && !$this->settings->enabled())
					{
						// Switched off: what waits is the moderators' alone now.
						$this->notify_waiting();
					}
					if ($consent_off)
					{
						// The consent is taken back: queued first (with the deletion of the text any
						// waiting report holds), and kept and sent until the gateway confirms (R6);
						// only then is it switched off.
						$this->reporter->withdraw_all(time());
						$this->settings->set_consent(false);
					}
					$this->log->add('admin', $this->user->data['user_id'], $this->user->ip, 'LOG_MINOS_SETTINGS_UPDATED');
				}
			}
		}

		$messages = array();
		foreach ($errors as $key)
		{
			$messages[] = $this->language->lang($key);
		}

		$last_error = $this->settings->last_error();
		$pause = $this->settings->pause(time());
		$rejections = $this->settings->rejections();
		$waiting_reports = $this->reports->waiting();
		$text_lost = $this->settings->text_lost();
		$counts = $this->store->counts() + array_fill_keys(pending_store::UNSETTLED, 0) + array(pending_store::HELD => 0);
		$waiting = $counts[pending_store::QUEUED] + $counts[pending_store::PENDING] + $counts[pending_store::RECEIVED];
		$stats = $this->store->verdict_stats(time() - self::STATS_DAYS * 86400);
		$verdicts = $stats['verdicts'];
		$this->template->assign_vars(array(
			'U_ACTION'              => $u_action,
			'S_MINOS_SAVED'         => $saved,
			'S_MINOS_ERROR'         => (bool) $messages,
			'ERROR_MSG'             => self::escape(implode('<br>', $messages), true),
			'S_MINOS_READY'         => $this->settings->is_ready() && !$this->settings->refused(),
			'S_MINOS_REFUSED'       => $this->settings->is_ready() && $this->settings->refused(),
			'MINOS_REFUSED'         => ($last_error !== null) ? self::escape($this->language->lang('MINOS_ACP_REFUSED', $last_error['status'] . ' ' . $last_error['code'])) : '',
			'S_MINOS_ENABLED'       => $this->settings->enabled(),
			'MINOS_NOT_READY'       => self::escape($this->language->lang('MINOS_ACP_NOT_READY', $this->problems_text())),
			'S_MINOS_NEW_MEMBERS'   => $this->settings->new_member_limit() > 0,
			'MINOS_NEW_MEMBERS'     => self::escape($this->language->lang('MINOS_ACP_NEW_MEMBERS', $this->settings->new_member_limit())),
			'MINOS_GATEWAY_URL'     => self::escape($this->shown_url()),
			'MINOS_KEY_HINT'        => self::escape($this->settings->key_hint()),
			'MINOS_SECRET_HINT'     => self::escape($this->settings->secret_hint()),
			'MINOS_TIMEOUT_MIN'     => (int) ($this->settings->timeout_seconds() / 60),
			'MINOS_TIMEOUT_MIN_MIN' => settings::MIN_TIMEOUT_MIN,
			'MINOS_TIMEOUT_MIN_MAX' => settings::MAX_TIMEOUT_MIN,
			'MINOS_WEBHOOK_URL'     => self::escape($this->webhook_url()),
			'S_MINOS_PAUSE'         => $pause !== null,
			'MINOS_PAUSE'           => ($pause !== null) ? self::escape($this->pause_text($pause)) : '',
			'S_MINOS_LAST_ERROR'    => $last_error !== null,
			'MINOS_LAST_ERROR'      => ($last_error !== null) ? self::escape($last_error['status'] . ' ' . $last_error['code']) : '',
			'MINOS_LAST_ERROR_EXPLAIN' => ($last_error !== null) ? self::escape($this->language->lang('MINOS_LAST_ERROR_EXPLAIN_' . strtoupper($last_error['route']))) : '',
			'MINOS_LAST_ERROR_HELP' => ($last_error !== null) ? self::escape($this->error_help($last_error['code'])) : '',
			'MINOS_LAST_ERROR_TIME' => ($last_error !== null) ? $this->user->format_date($last_error['time']) : '',
			'MINOS_WITHDRAWAL_ENDED' => $this->settings->withdrawal_ended(),
			'S_MINOS_CONSENT'       => $this->settings->consent(),
			'S_MINOS_TEXT_LOST'     => $text_lost > 0,
			'MINOS_TEXT_LOST'       => ($text_lost > 0) ? self::escape($this->language->lang('MINOS_TEXT_LOST', $this->user->format_date($text_lost))) : '',
			'S_MINOS_WITHDRAWAL_OTHER_KEY' => $this->reports->withdrawals_for_other_key($this->settings->key_fingerprint(), false) > 0,
			'S_MINOS_WITHDRAWAL_KEY_REVOKED' => $this->reports->withdrawals_for_other_key($this->settings->key_fingerprint(), true) > 0,
			'MINOS_WITHDRAWAL_KEY_REVOKED'   => self::escape($this->language->lang('MINOS_WITHDRAWAL_KEY_REVOKED')),
			'MINOS_WITHDRAWAL_OTHER_KEY'   => self::escape($this->language->lang('MINOS_WITHDRAWAL_OTHER_KEY')),
			'S_MINOS_REPORTS_WAIT'  => ($waiting_reports['reports'] + $waiting_reports['withdrawals']) > 0,
			'MINOS_REPORTS_WAIT'    => self::escape($this->language->lang('MINOS_REPORTS_WAIT', $waiting_reports['reports'], $waiting_reports['withdrawals'])),
			'S_MINOS_REJECTED'      => $rejections !== null,
			'MINOS_REJECTED'        => ($rejections !== null) ? self::escape($this->language->lang('MINOS_SIGNATURE_REJECTED',
				$rejections['count'], $this->user->format_date($rejections['time']),
				$this->language->lang('MINOS_SIGNATURE_' . strtoupper($rejections['reason'])))) : '',
			'MINOS_RECENT_EXPLAIN'  => self::escape($this->language->lang('MINOS_RECENT_EXPLAIN', $waiting, $counts[pending_store::HELD])),
			'S_MINOS_STATS'         => ($stats['count'] + array_sum($verdicts) + $stats['timeouts']) > 0,
			'MINOS_STATS_WAIT'      => ($stats['count'] > 0) ? self::escape($this->language->lang('MINOS_STATS_WAIT',
				$this->duration((int) $stats['p50']), $this->duration((int) $stats['p95']), $stats['count'])) : '',
			'MINOS_STATS_VERDICTS'  => self::escape($this->language->lang('MINOS_STATS_VERDICTS', $verdicts['bezpieczne'],
				$verdicts['ocenzurowane'], $verdicts['zablokowane'], $verdicts['nieocenione'], $stats['timeouts'])),
			'S_FORUM_OPTIONS'       => make_forum_select($this->settings->forum_ids(), false, true, true, true, false, false),
			'S_MINOS_ALL_FORUMS'    => !$this->settings->forum_ids(),
			'S_MINOS_ALL_GROUPS'    => !$this->settings->group_ids(),
		));

		$chosen = $this->settings->group_ids();
		foreach ($groups as $group)
		{
			$this->template->assign_block_vars('minos_groups', array(
				'VALUE'      => $group['group_id'],
				'LABEL'      => self::escape($group['open'] ? $this->language->lang('MINOS_GROUP_OPEN', $this->group_name($group)) : $this->group_name($group)),
				'S_SELECTED' => in_array($group['group_id'], $chosen, true),
			));
		}

		$this->choices('minos_profiles', settings::PROFILES, $this->settings->profile(), 'MINOS_PROFILE_');
		$this->choices('minos_fail_modes', array(settings::FAIL_OPEN, settings::FAIL_CLOSED), $this->settings->fail_mode(), 'MINOS_FAIL_MODE_');
		$this->choices('minos_censored', array(settings::CENSORED_PUBLISH, settings::HOLD), $this->settings->censored_mode(), 'MINOS_CENSORED_');
		$this->choices('minos_blocked', array(settings::HOLD, settings::BLOCKED_DELETE), $this->settings->blocked_mode(), 'MINOS_BLOCKED_');

		foreach ($this->store->recent(self::RECENT) as $row)
		{
			$post_id = (int) $row['post_id'];
			$this->template->assign_block_vars('minos_rows', array(
				'POST_ID'    => $post_id,
				'U_POST'     => append_sid($this->root_path . 'viewtopic.' . $this->php_ext, 'p=' . $post_id) . '#p' . $post_id,
				'U_MCP'      => append_sid($this->root_path . 'mcp.' . $this->php_ext, 'i=queue&amp;mode=approve_details&amp;p=' . $post_id),
				'STATUS'     => self::escape($this->language->lang(($row['status'] === pending_store::PUBLISHED && (int) $row['approved_at'] > 0)
					? 'MINOS_STATUS_PUBLISHED_FAIL_OPEN' : 'MINOS_STATUS_' . strtoupper((string) $row['status']))),
				'VERDICT'    => self::escape((string) $row['verdict']),
				'CATEGORIES' => self::escape(str_replace(',', ', ', (string) $row['categories'])),
				'ERROR_CODE' => self::escape((string) $row['error_code']),
				'S_SUPPORT'  => !empty($row['support']),
				'S_TRUNCATED' => !empty($row['truncated']),
				'S_MASK_MANUAL' => in_array($row['error_code'], array('mask_manual', 'mask_failed'), true),
				'MASKED'     => ($row['status'] === pending_store::HELD && $row['masked_text'] !== '')
					? nl2br(self::escape((string) $row['masked_text'])) : '',
				'S_HELD'     => $row['status'] === pending_store::HELD,
				'TIME'       => $this->user->format_date((int) $row['submitted_at']),
			));
		}
	}

	/**
	 * What keeps the extension from submitting posts, in the administrator's words.
	 *
	 * @return string
	 */
	protected function problems_text()
	{
		$problems = array();
		foreach ($this->settings->problems() as $key)
		{
			$problems[] = $this->language->lang($key);
		}
		return implode(', ', $problems);
	}

	/**
	 * The submitted form, read raw where phpBB's escaping would change the value (a secret
	 * with `&` or `<` in it would otherwise never verify a signature).
	 *
	 * @return array<string,mixed>
	 */
	protected function read_form()
	{
		return array(
			'enabled'        => $this->request->variable('minos_enabled', 0),
			'gateway_url'    => $this->raw('minos_gateway_url'),
			'api_key'        => $this->raw('minos_api_key'),
			'webhook_secret' => $this->raw('minos_webhook_secret'),
			'profile'        => $this->request->variable('minos_profile', ''),
			'fail_mode'      => $this->request->variable('minos_fail_mode', ''),
			'timeout_min'    => $this->request->variable('minos_timeout_min', 0),
			'censored'       => $this->request->variable('minos_censored', ''),
			'blocked'        => $this->request->variable('minos_blocked', ''),
			'forums'         => $this->request->variable('minos_forums', array(0)),
			'groups'         => $this->request->variable('minos_groups', array(0)),
			'consent'        => $this->request->variable('minos_consent', 0),
		);
	}

	/**
	 * Whether a key is being replaced that texts were relayed under, with no confirmed
	 * withdrawal of them yet. Not of a key the gateway said it does not know (`401` with its own
	 * `brak_klucza`), until it accepts something under it: the administrator of a revoked key
	 * can enter a new one at once, and the old key's withdrawal goes on to its end
	 * ({@see report_store::end_replaced}). Nothing else releases it - not a `403`, not a `401`
	 * that is not the gateway's (a proxy, a firewall, HTML), not a refusal from another address
	 * than the one being saved, where the key may be known: that fails closed.
	 *
	 * @param string $new_key The key the form carries ('' keeps the current one).
	 * @param string $address The gateway's address the form carries.
	 * @return bool
	 */
	protected function key_is_replaced($new_key, $address)
	{
		// As the database holds it now: the gateway may have accepted something under the key since
		// this request loaded its configuration, and then the key works.
		$live = $this->reader->read();
		$current = $live->key_fingerprint();
		// An address that cannot be saved is told as that, by the form's own validation.
		$address = rtrim($address, '/');
		$address = settings::valid_url($address) ? $address : null;
		return $new_key !== '' && $current !== '' && !hash_equals($current, hash('sha256', $new_key))
			&& $live->key_unknown_since($current, $address) === 0
			&& $this->reports->texts_relayed_under($current);
	}

	/**
	 * A POSTed string exactly as sent.
	 *
	 * @param string $name The field.
	 * @return string '' for a missing or non-string field.
	 */
	protected function raw($name)
	{
		$value = $this->request->raw_variable($name, '', \phpbb\request\request_interface::POST);
		return is_string($value) ? trim($value) : '';
	}

	/**
	 * The URL the administrator registers with the key, without any session id.
	 *
	 * @return string
	 */
	protected function webhook_url()
	{
		$url = (string) $this->helper->route(self::WEBHOOK_ROUTE, array(), false, '', UrlGeneratorInterface::ABSOLUTE_URL);
		// A session id in it would hand the administrator's session to whoever sees the URL.
		return rtrim((string) preg_replace('/([?&])sid=[^&#]*(&|$)/', '$1', $url), '?&');
	}

	/**
	 * The gateway URL as stored, for the form (even when it is not valid, so it can be fixed).
	 *
	 * @return string
	 */
	protected function shown_url()
	{
		$url = $this->settings->gateway_url();
		return ($url !== '') ? $url : settings::DEFAULT_GATEWAY_URL;
	}

	/**
	 * Gives the moderators the e-mail held back while the extension assessed a post
	 * ({@see forum::notify_queue}), for every post it still keeps in the queue: switched off,
	 * it decides nothing more about them.
	 *
	 * @return void
	 */
	protected function notify_waiting()
	{
		foreach ($this->store->unsettled(self::NOTIFY_LIMIT) as $row)
		{
			$post = $this->forum->load_post((int) $row['post_id']);
			if ($post !== null && $this->forum->awaits_approval($post) && $this->store->mark_announced((int) $row['post_id']))
			{
				$this->forum->notify_queue($post);
			}
		}
	}

	/**
	 * A time span as the administrator reads it: seconds, minutes and seconds, or hours and
	 * minutes.
	 *
	 * @param int $seconds The span.
	 * @return string
	 */
	protected function duration($seconds)
	{
		$seconds = max(0, (int) $seconds);
		if ($seconds < 60)
		{
			return $this->language->lang('MINOS_DURATION_S', $seconds);
		}
		if ($seconds < 3600)
		{
			return $this->language->lang('MINOS_DURATION_MIN', intdiv($seconds, 60), $seconds % 60);
		}
		return $this->language->lang('MINOS_DURATION_H', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
	}

	/**
	 * A group's name as phpBB's own lists show it: a group phpBB created under its name in the
	 * board's language (`G_` and the stored name, as `\phpbb\group\helper::get_name()`).
	 *
	 * @param array{group_id:int,group_name:string,special:bool,open:bool} $group The group.
	 * @return string
	 */
	protected function group_name(array $group)
	{
		$key = 'G_' . strtoupper($group['group_name']);
		$text = $group['special'] ? $this->language->lang($key) : $key;
		return ($text === $key) ? $group['group_name'] : $text;
	}

	/**
	 * The text of the gateway's pause. A pause the key store's `503` started (shared rule F11)
	 * says that the plugin waits, and the code - never that the key is invalid.
	 *
	 * @param array{kind:string,code:string,until:int} $pause The pause.
	 * @return string
	 */
	protected function pause_text(array $pause)
	{
		$hour = $this->user->format_date($pause['until'], 'H:i');
		if ($pause['kind'] === settings::PAUSE_UNAVAILABLE && in_array($pause['code'], settings::KEYSTORE_CODES, true))
		{
			return $this->language->lang('MINOS_PAUSE_KEYSTORE', $hour, $pause['code']);
		}
		return $this->language->lang('MINOS_PAUSE_' . strtoupper($pause['kind']), $hour);
	}

	/**
	 * An explanation of a refusal code, when the extension knows one.
	 *
	 * @param string $code The code.
	 * @return string
	 */
	protected function error_help($code)
	{
		$key = 'MINOS_REFUSAL_' . strtoupper($code);
		$text = $this->language->lang($key);
		return ($text === $key) ? $this->language->lang('MINOS_REFUSAL_OTHER') : $text;
	}

	/**
	 * Options of a select.
	 *
	 * @param string            $block    The template block.
	 * @param array<int,string> $values   The stored values.
	 * @param string            $current  The selected one.
	 * @param string            $lang_pre The language key prefix of their labels.
	 * @return void
	 */
	protected function choices($block, array $values, $current, $lang_pre)
	{
		foreach ($values as $value)
		{
			$this->template->assign_block_vars($block, array(
				'VALUE'      => self::escape($value),
				'LABEL'      => self::escape($this->language->lang($lang_pre . strtoupper(str_replace('-', '_', $value)))),
				'S_SELECTED' => $value === $current,
			));
		}
	}

	/**
	 * Escapes a value for the template (phpBB templates print variables as they are).
	 *
	 * @param string $value     The value.
	 * @param bool   $keep_html Whether the value is trusted HTML (language strings joined with `<br>`).
	 * @return string
	 */
	protected static function escape($value, $keep_html = false)
	{
		return $keep_html ? (string) $value : htmlspecialchars((string) $value, ENT_COMPAT, 'UTF-8');
	}
}
