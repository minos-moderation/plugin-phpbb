<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace minos\moderation;

use minos\moderation\service\curl_transport;
use minos\moderation\service\report_sender;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;

/**
 * The extension's entry point for phpBB's extension manager.
 */
class ext extends \phpbb\extension\base
{
	/** The oldest phpBB the extension supports. */
	const PHPBB_MIN = '3.3.0';

	/** The oldest PHP the extension supports. */
	const PHP_MIN = '7.4.0';

	/**
	 * Refuses to be enabled where it could not work: an older phpBB or PHP, no cURL, or a
	 * package without its bundled client (a copy of the repository instead of the release).
	 *
	 * @return bool|array<int,string> True, or the reasons in the administrator's language.
	 */
	public function is_enableable()
	{
		$problems = array();
		if (!defined('PHPBB_VERSION') || version_compare(PHPBB_VERSION, self::PHPBB_MIN, '<'))
		{
			$problems[] = 'MINOS_INSTALL_PHPBB';
		}
		if (version_compare(PHP_VERSION, self::PHP_MIN, '<'))
		{
			$problems[] = 'MINOS_INSTALL_PHP';
		}
		if (!function_exists('curl_init'))
		{
			$problems[] = 'MINOS_INSTALL_CURL';
		}
		if (!is_file(client_loader::path('Minos\Client\Signature')))
		{
			$problems[] = 'MINOS_INSTALL_VENDOR';
		}
		if (!$problems)
		{
			return true;
		}

		/** @var \phpbb\language\language $language */
		$language = $this->container->get('language');
		$language->add_lang('install', 'minos/moderation');
		$messages = array();
		foreach ($problems as $key)
		{
			$messages[] = $language->lang($key);
		}
		return $messages;
	}

	/**
	 * Disabling: the consent is taken back first (shared rule R7), once, before anything is
	 * switched off. Never blocks: a withdrawal the gateway does not confirm now stays queued.
	 *
	 * @param mixed $old_state The state the last step left.
	 * @return mixed False when done.
	 */
	public function disable_step($old_state)
	{
		if ($old_state === false)
		{
			$this->withdraw_everything();
		}
		return parent::disable_step($old_state);
	}

	/**
	 * Deleting the extension's data: the consent is taken back first (shared rule R7), once,
	 * while the tables still exist. Never blocks the uninstall on the network: one request
	 * with a short time limit, even while a report with a text is in flight; when it does not
	 * come back with the gateway's `200`, the withdrawal dies with the table, and the README says what that leaves at the review.
	 *
	 * @param mixed $old_state The state the last step left.
	 * @return mixed False when done.
	 */
	public function purge_step($old_state)
	{
		if ($old_state === false)
		{
			// Sent even while a report with a text is in flight: there is no later run.
			$this->withdraw_everything(true);
		}
		return parent::purge_step($old_state);
	}

	/**
	 * The request's transport (a seam for tests).
	 *
	 * @return \minos\moderation\service\transport_interface
	 */
	protected function transport()
	{
		return new curl_transport();
	}

	/**
	 * Queues the withdrawal of everything (`wszystkie: true`) and tries to send it once, with
	 * phpBB's own services only: the extension's are not in the container of a disabled
	 * extension. Whatever goes wrong - no key, no table, no network - is left behind.
	 *
	 * @param bool $force Send even while a report with a text is in flight.
	 * @return void
	 */
	protected function withdraw_everything($force = false)
	{
		try
		{
			$prefix = (string) $this->container->getParameter('core.table_prefix');
			$settings = new settings($this->container->get('config'), $this->container->get('config_text'));
			if (!$settings->can_call())
			{
				return;
			}
			$store = new report_store($this->container->get('dbal.conn'), $prefix . 'minos_reports', $prefix . 'minos_withdrawals');
			$now = time();
			$store->queue_withdrawal(report_store::ALL, '', $now, $settings->key_fingerprint());
			$sender = new report_sender($settings, $store, $this->transport());
			$sender->send_withdrawals($now, $force);
		}
		catch (\Throwable $e)
		{
			// Not blocking: the withdrawal that was queued stays queued, or is gone with its table.
		}
	}
}
