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

use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Says on every ACP page why the extension cannot submit posts while it is switched on
 * without a usable configuration (the plugins' shared rule F8): every new post gets the
 * failure mode until then. Only what is missing is named, never a stored value.
 *
 * It also says that a disabling was interrupted: phpBB still counts the extension as enabled,
 * but no report leaves the forum ({@see settings::leaving}).
 */
class acp_notice implements EventSubscriberInterface
{
	/** @var settings */
	protected $settings;

	/** @var report_store */
	protected $reports;

	/** @var \phpbb\template\template */
	protected $template;

	/** @var \phpbb\language\language */
	protected $language;

	/**
	 * @param settings                 $settings The administrator's settings.
	 * @param report_store             $reports  The withdrawals of consent still open.
	 * @param \phpbb\template\template $template The ACP page.
	 * @param \phpbb\language\language $language The notice (`info_acp_moderation`, which the
	 *     ACP loads on every page).
	 */
	public function __construct(settings $settings, report_store $reports, \phpbb\template\template $template, \phpbb\language\language $language)
	{
		$this->settings = $settings;
		$this->reports = $reports;
		$this->template = $template;
		$this->language = $language;
	}

	/**
	 * {@inheritdoc}
	 */
	public static function getSubscribedEvents()
	{
		return array(
			'core.adm_page_header' => 'show_problems',
		);
	}

	/**
	 * Fills the notices of `adm/style/event/acp_overall_header_body_before.html`.
	 *
	 * @param \phpbb\event\data $event `page_title`, `adm_page_header_override`.
	 * @return void
	 */
	public function show_problems($event)
	{
		if ($this->settings->leaving_interrupted(time()))
		{
			$this->template->assign_vars(array(
				'S_MINOS_LEAVING_NOTICE' => true,
				'MINOS_LEAVING_NOTICE'   => htmlspecialchars($this->language->lang('MINOS_LEAVING_NOTICE'), ENT_COMPAT, 'UTF-8'),
			));
		}
		$withdrawals = $this->withdrawal_messages();
		if ($withdrawals)
		{
			$this->template->assign_vars(array(
				'S_MINOS_WITHDRAWAL_NOTICE' => true,
				'MINOS_WITHDRAWAL_NOTICE'   => implode('<br>', $withdrawals),
			));
		}
		if (!$this->settings->enabled())
		{
			return;
		}
		$problems = array();
		foreach ($this->settings->problems() as $key)
		{
			$problems[] = $this->language->lang($key);
		}
		if (!$problems)
		{
			return;
		}
		$this->template->assign_vars(array(
			'S_MINOS_NOT_READY_NOTICE' => true,
			'MINOS_NOT_READY_NOTICE'   => htmlspecialchars($this->language->lang('MINOS_NOT_READY_NOTICE', implode(', ', $problems)), ENT_COMPAT, 'UTF-8'),
		));
	}

	/**
	 * What there is to say about the withdrawals of the consent, whatever the switch: one that
	 * fails, waits for a key the forum does not have, or ended unconfirmed (the plugins' shared
	 * rule R6). The gateway's code, never a key or a text.
	 *
	 * @return array<int,string> Escaped for the page.
	 */
	protected function withdrawal_messages()
	{
		$troubles = $this->reports->withdrawal_troubles($this->settings->key_fingerprint());
		$messages = array();
		if ($troubles['code'] !== '')
		{
			$messages[] = $this->language->lang('MINOS_NOTICE_WITHDRAWAL_FAILED', $troubles['code']);
		}
		if ($troubles['waiting'] > 0)
		{
			$messages[] = $this->language->lang('MINOS_NOTICE_WITHDRAWAL_WAITS');
		}
		if ($troubles['refused'] > 0)
		{
			$messages[] = $this->language->lang('MINOS_NOTICE_WITHDRAWAL_REFUSED');
		}
		if ($this->settings->withdrawal_ended() > 0)
		{
			$messages[] = $this->language->lang('MINOS_NOTICE_WITHDRAWAL_ENDED');
		}
		foreach ($messages as $i => $message)
		{
			$messages[$i] = htmlspecialchars($message, ENT_COMPAT, 'UTF-8');
		}
		return $messages;
	}
}
