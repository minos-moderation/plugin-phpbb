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

use minos\moderation\cron\sweeper;
use minos\moderation\service\curl_transport;
use minos\moderation\service\report_sender;
use minos\moderation\service\report_store;
use minos\moderation\service\settings;
use minos\moderation\service\settings_reader;

/**
 * The extension's entry point for phpBB's extension manager.
 */
class ext extends \phpbb\extension\base
{
	/** The oldest phpBB the extension supports. */
	const PHPBB_MIN = '3.3.0';

	/** The oldest PHP the extension supports. */
	const PHP_MIN = '7.4.0';

	/** The state phpBB keeps between the steps of a deletion: everything is withdrawn. */
	const WITHDRAWN = 'minos_withdrawn';

	/** The same: the withdrawal was tried, and something may be left at the review. */
	const LEFT = 'minos_left';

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
	 * Enabling: once the migrations have run, the extension is not leaving any more
	 * ({@see disable_step}), and the reports may leave the forum again.
	 *
	 * @param mixed $old_state The state the last step left.
	 * @return mixed False when done.
	 */
	public function enable_step($old_state)
	{
		$state = parent::enable_step($old_state);
		if ($state === false)
		{
			$this->settings()->set_leaving(0);
		}
		return $state;
	}

	/**
	 * Disabling: the consent is taken back first (shared rule R7), in at most two requests with a
	 * short time limit. The order matters, because phpBB counts the extension as enabled until
	 * this returns and has no switch for its cron task: first {@see settings::LEAVING} holds back
	 * the reports of a cron run that is already going, only then the withdrawal is queued and
	 * sent, so no text leaves after it. Never blocks: a withdrawal the gateway does not confirm
	 * stays queued for when the extension is enabled again, and the administrator is told
	 * ({@see tell}).
	 *
	 * @param mixed $old_state The state the last step left.
	 * @return mixed False when done.
	 */
	public function disable_step($old_state)
	{
		if (!$this->take_consent_back(false))
		{
			$this->log_left('MINOS_DISABLED_NOT_WITHDRAWN');
			$this->tell('EXTENSION_DISABLE_SUCCESS', 'MINOS_DISABLED_NOT_WITHDRAWN');
		}
		return parent::disable_step($old_state);
	}

	/**
	 * Deleting the extension's data: everything is withdrawn first (shared rule R7), once, while
	 * the key and the tables still exist - whenever a key is set, also with the consent off and
	 * nothing on record (a restored database may have lost the record, and no later run comes).
	 * Never blocks: what the gateway does not confirm dies with the tables, and the administrator
	 * is told by the step that ends the deletion ({@see tell}), in whichever request that is.
	 *
	 * @param mixed $old_state The state the last step left: {@see WITHDRAWN} or {@see LEFT} once
	 *     the withdrawal was tried; anything else (also what an enabling that was interrupted left)
	 *     is the first step.
	 * @return mixed False when done.
	 */
	public function purge_step($old_state)
	{
		if ($old_state !== self::WITHDRAWN && $old_state !== self::LEFT)
		{
			$old_state = $this->take_consent_back(true) ? self::WITHDRAWN : self::LEFT;
			if ($old_state === self::LEFT)
			{
				$this->log_left('MINOS_DELETED_NOT_WITHDRAWN');
			}
		}
		if (parent::purge_step($old_state) !== false)
		{
			return $old_state;
		}
		if ($old_state === self::LEFT)
		{
			$this->tell('EXTENSION_DELETE_DATA_SUCCESS', 'MINOS_DELETED_NOT_WITHDRAWN');
		}
		// The migration that added it removes it, unless it never ran (files replaced, then deleted).
		$this->container->get('config')->delete(settings::LEAVING, false);
		return false;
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
	 * Stops the reports, then withdraws everything (`wszystkie: true`) and asks the gateway now,
	 * with phpBB's own services only: the extension's are not in the container of a disabled
	 * extension.
	 *
	 * @param bool $deleting Whether the data goes too: then it is always asked. Disabling asks
	 *     only when the consent is on or something is on record.
	 * @return bool False when something may be left at the review.
	 */
	protected function take_consent_back($deleting)
	{
		$sender = null;
		$live = null;
		try
		{
			$now = time();
			$settings = $this->settings();
			$settings->set_leaving($now);

			$db = $this->container->get('dbal.conn');
			$tools = $this->container->get('dbal.tools');
			$prefix = (string) $this->container->getParameter('core.table_prefix');
			$reader = new settings_reader($db, $this->container->get('config_text'), $prefix . 'config');
			$live = $reader->read();
			// Files replaced while the extension was enabled: the tables are of an earlier version
			// until it is enabled again (0.2.0 had no record of the relayed texts, earlier ones no
			// queue). An SQL error would end phpBB's request, so it is asked first.
			$queue = $tools->sql_table_exists($prefix . 'minos_reports') && $tools->sql_table_exists($prefix . 'minos_withdrawals');
			$record = $tools->sql_table_exists($prefix . 'minos_relayed');
			$store = new report_store($db, $prefix . 'minos_reports', $prefix . 'minos_withdrawals', $record ? $prefix . 'minos_relayed' : '');
			$sender = new report_sender($settings, $store, $this->transport(), $reader);
			$sender->start($now);

			if ($live->api_key() === '')
			{
				// Nothing to ask with; what waits for an earlier key is left.
				return !$queue || !$store->anything_to_withdraw();
			}
			if (!$live->can_call())
			{
				return !$deleting && (!$queue || !$store->anything_to_withdraw());
			}
			if (!$queue)
			{
				return !$deleting || $sender->withdraw_unrecorded($live);
			}
			$sender->prepare_withdrawals(sweeper::RETENTION_S);
			if (!$deleting && $record && !$live->consent() && !$store->anything_to_withdraw())
			{
				return true;
			}
			$store->withdraw_everything($live->key_fingerprint(), $now);
			$sender->withdraw_now();
			return !$store->anything_to_withdraw();
		}
		catch (\Throwable $e)
		{
			// Never blocking, and never silent. The queue failed, so a deletion asks without it.
			try
			{
				if ($deleting && $sender !== null && $live->can_call())
				{
					$sender->withdraw_unrecorded($live);
				}
			}
			catch (\Throwable $ignored)
			{
				// The administrator is told that it was not confirmed.
			}
			return false;
		}
	}

	/**
	 * @return settings The settings, over phpBB's own services.
	 */
	protected function settings()
	{
		return new settings($this->container->get('config'), $this->container->get('config_text'));
	}

	/**
	 * Writes into phpBB's error log that the withdrawal was not confirmed, under phpBB's own entry:
	 * the extension's texts are not loaded once it is disabled. Where even that fails, into PHP's.
	 * On the console (`bin/phpbbcli.php`) it is said too, once.
	 *
	 * @param string $message A language key of `install.php`.
	 * @return void
	 */
	protected function log_left($message)
	{
		try
		{
			$text = $this->text($message);
			$this->container->get('log')->add('critical', ANONYMOUS, '', 'LOG_GENERAL_ERROR', false, array('Minos', $text));
			if (PHP_SAPI === 'cli')
			{
				$this->console($text);
			}
		}
		catch (\Throwable $e)
		{
			error_log('Minos: the withdrawal of the consent was not confirmed (' . $message . ')');
		}
	}

	/**
	 * Says it where the administrator looks: in the message the extension manager ends with (its
	 * template prints a language string, which a template variable `L_...` replaces; phpBB has no
	 * event there for an extension that is gone).
	 *
	 * @param string $page    phpBB's language key of that message.
	 * @param string $message A language key of `install.php`.
	 * @return void
	 */
	protected function tell($page, $message)
	{
		try
		{
			$this->container->get('template')->assign_vars(array(
				// The step after which nothing is left to do. Past half of `max_execution_time` - at
				// once where that is 0 - phpBB has already asked the browser to come back for the next
				// step, although it runs them all in this request: the message would be gone, with no
				// extension left to say it again.
				'S_NEXT_STEP' => false,
				'META'        => '',
				'L_' . $page  => $this->container->get('language')->lang($page) . '<br><br><strong>' . htmlspecialchars($this->text($message), ENT_COMPAT, 'UTF-8') . '</strong>',
			));
		}
		catch (\Throwable $e)
		{
			// It is in the error log.
		}
	}

	/**
	 * @param string $text A line for `bin/phpbbcli.php` (a seam for tests).
	 * @return void
	 */
	protected function console($text)
	{
		fwrite(STDERR, $text . "\n");
	}

	/**
	 * @param string $key A language key of `install.php`.
	 * @return string
	 */
	protected function text($key)
	{
		$language = $this->container->get('language');
		$language->add_lang('install', 'minos/moderation');
		return (string) $language->lang($key);
	}
}
