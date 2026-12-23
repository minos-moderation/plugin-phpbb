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

/**
 * The administrator's settings, read defensively.
 *
 * Plain settings live in phpBB's `config` table. The API key, the webhook secret, the forum
 * list and the group list live in `config_text`, which phpBB does not load into every page nor into its
 * global cache file. A stored value this class does not recognise reads as the setting that
 * publishes nothing by itself (hold, fail-closed): a damaged row must never publish posts.
 */
class settings
{
	/** The public gateway. */
	const DEFAULT_GATEWAY_URL = 'https://gateway.wergiliusz.app';

	/** The forum profiles a key may ask for (wire values); the first is the default. */
	const PROFILES = array('forum_adult', 'forum_teen');

	/** Failure mode: an unassessed post is published. */
	const FAIL_OPEN = 'fail-open';

	/** Failure mode: an unassessed post stays in the approval queue. */
	const FAIL_CLOSED = 'fail-closed';

	/** The failure mode of a new installation: an unassessed post waits for a human. */
	const DEFAULT_FAIL_MODE = self::FAIL_CLOSED;

	/** `ocenzurowane`: publish the masked text. */
	const CENSORED_PUBLISH = 'publish';

	/** `ocenzurowane` or `zablokowane`: keep the post in the approval queue. */
	const HOLD = 'hold';

	/** `zablokowane`: soft-delete the post. */
	const BLOCKED_DELETE = 'delete';

	/** Minutes to wait for a verdict: the gateway's 15-minute TTL plus grace. */
	const DEFAULT_TIMEOUT_MIN = 20;

	/** The gateway's 15-minute TTL and its last delivery attempts, with room to spare. */
	const MIN_TIMEOUT_MIN = 20;

	/** One day. */
	const MAX_TIMEOUT_MIN = 1440;

	/** The gateway's pause: the key's daily limit is spent (`limit_dobowy_klucza`). */
	const PAUSE_LIMIT = 'limit';

	/** The gateway's pause: it is overloaded (`limit_globalny_b2b`, `kolejka_pelna`). */
	const PAUSE_OVERLOAD = 'overload';

	/** The gateway's pause: the key's minute or in-flight limit (`limit_minutowy_klucza`, `limit_w_locie_klucza`, another `429`). */
	const PAUSE_KEY = 'key';

	/** The gateway's pause: it is unavailable (`503`, no answer at all). */
	const PAUSE_UNAVAILABLE = 'unavailable';

	/**
	 * The gateway's pause: something other than the gateway answered (a `2xx` other than
	 * `202`, such as a proxy's login page), so the gateway did not take the posts.
	 */
	const PAUSE_FOREIGN = 'foreign';

	/**
	 * The gateway's three `503`s of its key store (shared rule F11): the key's record is being
	 * restored, the store is not reconciled yet, the store is unavailable. They are transient
	 * and never say the key is refused (only a `401` does); the pause they start is shown with
	 * its code and never as an invalid key.
	 */
	const KEYSTORE_CODES = array('klucz_odtwarzany', 'magazyn_kluczy_nieuzgodniony', 'magazyn_niedostepny');

	/** Every kind of the gateway's pause. */
	const PAUSE_KINDS = array(self::PAUSE_LIMIT, self::PAUSE_OVERLOAD, self::PAUSE_KEY, self::PAUSE_UNAVAILABLE, self::PAUSE_FOREIGN);

	/**
	 * Why the webhook refused a delivery's signature, as the bundled client's
	 * `Signature::check` names it: a header that is not `t=…,v1=…`, a timestamp further than
	 * five minutes from the forum's clock, a MAC another secret (or another body) made.
	 */
	const REJECTION_REASONS = array('malformed', 'stale', 'mismatch');

	/** Characters of the key shown back to the administrator (`wgb2b_` and four more). */
	const KEY_HINT_LENGTH = 10;

	/** Characters of the webhook secret shown back to the administrator. */
	const SECRET_HINT_LENGTH = 4;

	/** `config` keys. */
	const ENABLED = 'minos_moderation_enabled';
	const GATEWAY_URL = 'minos_moderation_gateway_url';
	const PROFILE = 'minos_moderation_profile';
	const FAIL_MODE = 'minos_moderation_fail_mode';
	const TIMEOUT_MIN = 'minos_moderation_timeout_min';
	const CENSORED = 'minos_moderation_censored';
	const BLOCKED = 'minos_moderation_blocked';
	const LAST_ERROR = 'minos_moderation_last_error';
	const LAST_ERROR_TIME = 'minos_moderation_last_error_time';
	const LAST_SWEEP = 'minos_moderation_last_sweep';
	const PAUSE_KIND = 'minos_moderation_pause_kind';
	const PAUSE_UNTIL = 'minos_moderation_pause_until';
	const PAUSE_CODE = 'minos_moderation_pause_code';
	const SIGNATURE_REJECTED = 'minos_moderation_signature_rejected';
	const CONSENT = 'minos_moderation_consent';
	const TEXT_LOST = 'minos_moderation_text_lost';
	const LEAVING = 'minos_moderation_leaving';
	const WITHDRAWAL_ENDED = 'minos_moderation_withdrawal_ended';
	const KEY_REFUSED = 'minos_moderation_key_refused';

	/** The gateway's route a refusal answered ({@see record_error}): posts, reports, withdrawals. */
	const ROUTE_POSTS = 'oceny';
	const ROUTE_REPORTS = 'zgloszenia';
	const ROUTE_WITHDRAWALS = 'wycofanie';

	/** phpBB's own `config` key, read only. */
	const NEW_MEMBER_LIMIT = 'new_member_post_limit';

	/**
	 * Seconds after which a disabling that has not finished was interrupted: it takes at most two
	 * requests of ten seconds.
	 */
	const LEAVING_S = 120;

	/** `config_text` keys. */
	const API_KEY = 'minos_moderation_api_key';
	const WEBHOOK_SECRET = 'minos_moderation_webhook_secret';
	const FORUMS = 'minos_moderation_forums';
	const GROUPS = 'minos_moderation_groups';

	/** @var \phpbb\config\config */
	protected $config;

	/** @var \phpbb\config\db_text */
	protected $config_text;

	/** @var array<string,string> `config_text` values already read in this request. */
	protected $text_cache = array();

	/**
	 * @param \phpbb\config\config  $config      phpBB's configuration.
	 * @param \phpbb\config\db_text $config_text phpBB's large-value configuration.
	 */
	public function __construct(\phpbb\config\config $config, \phpbb\config\db_text $config_text)
	{
		$this->config = $config;
		$this->config_text = $config_text;
	}

	/**
	 * Whether the administrator switched the assessment of new posts on.
	 *
	 * @return bool
	 */
	public function enabled()
	{
		return !empty($this->config[self::ENABLED]);
	}

	/**
	 * Switches the consent on or off (the caller queues the withdrawal first, R6).
	 *
	 * @param bool $on Whether the forum consents.
	 * @return void
	 */
	public function set_consent($on)
	{
		$this->config->set(self::CONSENT, $on ? 1 : 0);
	}

	/**
	 * When the extension manager began to disable the extension: from then on no report leaves
	 * the forum, also from a cron run that was already going. Enabling the extension ends it;
	 * left behind by a disabling that was interrupted - phpBB then still counts the extension as
	 * enabled - it holds the reports back until the settings are saved or the extension is
	 * disabled again, and every ACP page says so ({@see \minos\moderation\event\acp_notice}).
	 *
	 * @return int Unix seconds, 0 for not.
	 */
	public function leaving()
	{
		return (int) $this->config[self::LEAVING];
	}

	/**
	 * Whether a disabling began and never finished.
	 *
	 * @param int $now Unix seconds.
	 * @return bool
	 */
	public function leaving_interrupted($now)
	{
		return $this->leaving() > 0 && $this->leaving() <= (int) $now - self::LEAVING_S;
	}

	/**
	 * Records that the extension is being disabled, or (0) that it is not any more.
	 *
	 * @param int $now Unix seconds, or 0.
	 * @return void
	 */
	public function set_leaving($now)
	{
		if ((int) $now !== $this->leaving())
		{
			$this->config->set(self::LEAVING, (int) $now, false);
		}
	}

	/**
	 * A fingerprint of the key (SHA-256 of it, never the key): what tells which key a text was
	 * relayed under, because a key withdraws only its own reports.
	 *
	 * @return string '' for no key.
	 */
	public function key_fingerprint()
	{
		$key = $this->api_key();
		return ($key !== '') ? hash('sha256', $key) : '';
	}

	/**
	 * Whether the forum consented to the text of a wrong-verdict report going to the gateway's
	 * human review (shared rule R3). Off unless a person switched it on.
	 *
	 * @return bool
	 */
	public function consent()
	{
		return !empty($this->config[self::CONSENT]);
	}

	/**
	 * Whether a request that carries the key can be made at all: a key and a usable gateway
	 * address. A withdrawal needs no more (shared rule R6), not the webhook secret and not the
	 * switch.
	 *
	 * @return bool
	 */
	public function can_call()
	{
		return $this->api_key() !== '' && $this->gateway_url() !== '';
	}

	/**
	 * Remembers that the review refused a consented text for good (`odrzucone`): the report
	 * was counted, the text is lost and is not sent again (shared rule R4).
	 *
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function record_text_lost($now)
	{
		$this->config->set(self::TEXT_LOST, (int) $now, false);
	}

	/**
	 * When the review last refused a consented text for good.
	 *
	 * @return int Unix seconds, 0 for never.
	 */
	public function text_lost()
	{
		return (int) $this->config[self::TEXT_LOST];
	}

	/**
	 * Remembers that a withdrawal of the consent ended unconfirmed, until the administrator has
	 * seen it ({@see forget_withdrawal_ended}).
	 *
	 * @param int $now Unix seconds.
	 * @return void
	 */
	public function record_withdrawal_ended($now)
	{
		$this->config->set(self::WITHDRAWAL_ENDED, (int) $now, false);
	}

	/**
	 * When a withdrawal last ended unconfirmed.
	 *
	 * @return int Unix seconds, 0 for never, or seen since.
	 */
	public function withdrawal_ended()
	{
		return (int) $this->config[self::WITHDRAWAL_ENDED];
	}

	/**
	 * The administrator saved the settings on a page that told it.
	 *
	 * @param int $told The moment that page told of; one that ended later is still to be told.
	 * @return void
	 */
	public function forget_withdrawal_ended($told)
	{
		if ($told > 0 && $told === $this->withdrawal_ended())
		{
			$this->config->set(self::WITHDRAWAL_ENDED, 0, false);
		}
	}

	/**
	 * phpBB's own limit of posts under which an account is a new member's: by phpBB's defaults its
	 * posts go to the approval queue by themselves, and the extension does not assess them.
	 *
	 * @return int 0 when the board does not use it.
	 */
	public function new_member_limit()
	{
		return max(0, (int) $this->config[self::NEW_MEMBER_LIMIT]);
	}

	/**
	 * The gateway's base URL, without a trailing slash.
	 *
	 * @return string The URL, or '' when the stored one is not acceptable.
	 */
	public function gateway_url()
	{
		$url = rtrim((string) $this->config[self::GATEWAY_URL], '/');
		return self::valid_url($url) ? $url : '';
	}

	/**
	 * The B2B key sent in `X-Gateway-Key`. Never log it, show it or put it in an error.
	 *
	 * @return string The key, or '' when none is stored.
	 */
	public function api_key()
	{
		return $this->text(self::API_KEY);
	}

	/**
	 * The secret the gateway signs webhook deliveries with. Never log it or show it.
	 *
	 * @return string The secret, or '' when none is stored.
	 */
	public function webhook_secret()
	{
		return $this->text(self::WEBHOOK_SECRET);
	}

	/**
	 * The profile the posts are assessed with.
	 *
	 * @return string One of {@see PROFILES}.
	 */
	public function profile()
	{
		$profile = (string) $this->config[self::PROFILE];
		return in_array($profile, self::PROFILES, true) ? $profile : self::PROFILES[0];
	}

	/**
	 * What happens to a post without a verdict (`nieocenione`, no answer in time, a refusal).
	 *
	 * @return string {@see FAIL_OPEN} or {@see FAIL_CLOSED}; an unknown value is fail-closed.
	 */
	public function fail_mode()
	{
		return ((string) $this->config[self::FAIL_MODE] === self::FAIL_OPEN) ? self::FAIL_OPEN : self::FAIL_CLOSED;
	}

	/**
	 * How long a post may wait for its verdict.
	 *
	 * @return int Seconds.
	 */
	public function timeout_seconds()
	{
		return self::clamp_timeout((int) $this->config[self::TIMEOUT_MIN]) * 60;
	}

	/**
	 * What happens to an `ocenzurowane` post.
	 *
	 * @return string {@see CENSORED_PUBLISH} or {@see HOLD}.
	 */
	public function censored_mode()
	{
		return ((string) $this->config[self::CENSORED] === self::CENSORED_PUBLISH) ? self::CENSORED_PUBLISH : self::HOLD;
	}

	/**
	 * What happens to a `zablokowane` post.
	 *
	 * @return string {@see BLOCKED_DELETE} or {@see HOLD}.
	 */
	public function blocked_mode()
	{
		return ((string) $this->config[self::BLOCKED] === self::BLOCKED_DELETE) ? self::BLOCKED_DELETE : self::HOLD;
	}

	/**
	 * The forums the extension works in.
	 *
	 * @return array<int,int> Forum ids; empty means every forum.
	 */
	public function forum_ids()
	{
		return self::id_list($this->text(self::FORUMS));
	}

	/**
	 * Whether new posts in a forum are assessed.
	 *
	 * @param int $forum_id The forum.
	 * @return bool
	 */
	public function applies_to_forum($forum_id)
	{
		$ids = $this->forum_ids();
		return empty($ids) || in_array((int) $forum_id, $ids, true);
	}

	/**
	 * The user groups whose members' posts the extension assesses.
	 *
	 * A stored value that is not a list of group ids reads as every group: a damaged row must
	 * never switch the assessment off unseen.
	 *
	 * @return array<int,int> Group ids; empty means every group (also the default).
	 */
	public function group_ids()
	{
		return self::id_list($this->text(self::GROUPS));
	}

	/**
	 * Whether the extension can submit posts: switched on, with a gateway, a key and a secret.
	 * Switched on without them, it holds new posts and gives them the failure mode at once
	 * (the plugins' shared rule F8), and every ACP page says why ({@see problems}).
	 *
	 * @return bool
	 */
	public function is_ready()
	{
		return $this->enabled() && !$this->problems();
	}

	/**
	 * What keeps the extension from submitting posts, whether it is switched on or not.
	 *
	 * @return array<int,string> Language keys; empty when the gateway, the key and the secret
	 *     are usable.
	 */
	public function problems()
	{
		$problems = array();
		if ($this->gateway_url() === '')
		{
			$problems[] = 'MINOS_PROBLEM_GATEWAY_URL';
		}
		if (!self::valid_key($this->api_key()))
		{
			$problems[] = 'MINOS_PROBLEM_API_KEY';
		}
		if (!self::valid_secret($this->webhook_secret()))
		{
			$problems[] = 'MINOS_PROBLEM_WEBHOOK_SECRET';
		}
		return $problems;
	}

	/**
	 * The part of the key the ACP may show, so the administrator can tell keys apart.
	 *
	 * @return string A prefix followed by an ellipsis, or '' when no key is stored.
	 */
	public function key_hint()
	{
		return self::hint($this->api_key(), self::KEY_HINT_LENGTH);
	}

	/**
	 * The part of the webhook secret the ACP may show.
	 *
	 * @return string A prefix followed by an ellipsis, or '' when no secret is stored.
	 */
	public function secret_hint()
	{
		return self::hint($this->webhook_secret(), self::SECRET_HINT_LENGTH);
	}

	/**
	 * Remembers the last refusal the gateway gave, for the ACP, until its cause is gone
	 * ({@see accepted}, {@see save}). Only the status, the code and the route: a response body is
	 * never stored.
	 *
	 * @param int           $status The HTTP status.
	 * @param string        $code   The refusal's `kod`, already reduced to a safe label.
	 * @param int           $now    Unix seconds.
	 * @param string        $route  The route that refused: {@see ROUTE_POSTS}, {@see ROUTE_REPORTS}
	 *     or {@see ROUTE_WITHDRAWALS}.
	 * @param settings|null $live   The settings as the database holds them now; null for these.
	 * @param settings|null $used   The settings the request went under; null for these.
	 * @return void
	 */
	public function record_error($status, $code, $now, $route = self::ROUTE_POSTS, ?settings $live = null, ?settings $used = null)
	{
		if ((int) $status === 401 && $code === report_store::REVOKED)
		{
			$this->record_unknown_key($used ?: $this, $live ?: $this, $now);
		}
		$this->config->set(self::LAST_ERROR, (int) $status . ' ' . $code . ' ' . $route);
		$this->config->set(self::LAST_ERROR_TIME, (int) $now, false);
	}

	/**
	 * The gateway accepted a request: a refusal of the same route is over, and so is any `401`,
	 * which was about the key. Another route's refusal says something this answer does not.
	 *
	 * @param string $route The route that accepted.
	 * @return void
	 */
	public function accepted($route)
	{
		$error = $this->last_error();
		if ($error !== null && ($error['route'] === $route || $error['status'] === 401))
		{
			$this->forget_error();
		}
	}

	/**
	 * Remembers when the gateway FIRST said that it does not know the forum's key (`401` with its
	 * own `brak_klucza`), apart from the last refusal: from then on the administrator can enter a
	 * new key at once, whatever is answered or shown since. It ends when the gateway accepts
	 * something under the key ({@see key_accepted}) or the forum has another key ({@see save},
	 * {@see forget_refusal_of_another_key}), and it holds at the gateway address that refused only.
	 * Two fingerprints and the time, never the key.
	 *
	 * @param settings $used The settings the request went under.
	 * @param settings $live The settings as the database holds them now.
	 * @param int      $now  Unix seconds.
	 * @return void
	 */
	protected function record_unknown_key(settings $used, settings $live, $now)
	{
		$key_fp = $used->key_fingerprint();
		// Not of a key that is not the forum's any more, not over a refusal that holds, and not in
		// the tables of an earlier version, whose removal would leave the setting behind.
		if ($key_fp !== '' && $key_fp === $live->key_fingerprint()
			&& isset($this->config[self::KEY_REFUSED]) && $live->key_unknown_since($key_fp) === 0)
		{
			$this->config->set_atomic(self::KEY_REFUSED, (string) $live->config[self::KEY_REFUSED],
				$key_fp . ' ' . (int) $now . ' ' . hash('sha256', $used->gateway_url()), false);
		}
	}

	/**
	 * When the gateway first said that it does not know a key.
	 *
	 * @param string      $key_fp  The key's fingerprint.
	 * @param string|null $address The gateway's address the key is for; null for the forum's.
	 * @return int Unix seconds; 0 when the gateway at that address did not, or has accepted
	 *     something under the key since. A refusal recorded by an earlier version names no address:
	 *     it holds for any.
	 */
	public function key_unknown_since($key_fp, $address = null)
	{
		$refusal = $this->key_refusal();
		if ($key_fp === '' || $refusal['key_fp'] !== (string) $key_fp)
		{
			return 0;
		}
		$address = ($address === null) ? $this->gateway_url() : (string) $address;
		return ($refusal['address'] === '' || $refusal['address'] === hash('sha256', $address)) ? $refusal['time'] : 0;
	}

	/**
	 * The gateway itself accepted posts, a report or a withdrawal under a key: it knows the key.
	 *
	 * @param settings      $live The settings as the database holds them now: the refusal may have
	 *     been recorded by another request after this one began.
	 * @param settings|null $used The settings the request went under; null for these.
	 * @return void
	 */
	public function key_accepted(settings $live, ?settings $used = null)
	{
		$refusal = $live->key_refusal();
		if ($refusal['key_fp'] !== '' && $refusal['key_fp'] === ($used ?: $this)->key_fingerprint())
		{
			$this->forget_refusal($live);
		}
	}

	/**
	 * Forgets the refusal of a key that is not the forum's any more, also when it went without the
	 * settings page: a key set back later is to be refused anew before it can be replaced.
	 *
	 * @param settings $live The settings as the database holds them now.
	 * @return void
	 */
	public function forget_refusal_of_another_key(settings $live)
	{
		$refusal = $live->key_refusal();
		if ($refusal['key_fp'] !== '' && $refusal['key_fp'] !== $live->key_fingerprint())
		{
			$this->forget_refusal($live);
		}
	}

	/**
	 * Forgets the refusal of the key, unless another request has changed it meanwhile.
	 *
	 * @param settings $live The settings the refusal was read from.
	 * @return void
	 */
	protected function forget_refusal(settings $live)
	{
		if (isset($this->config[self::KEY_REFUSED]))
		{
			$this->config->set_atomic(self::KEY_REFUSED, (string) $live->config[self::KEY_REFUSED], '', false);
		}
	}

	/**
	 * The stored refusal of a key: `<key's SHA-256> <unix seconds> <address's SHA-256>`.
	 *
	 * @return array{key_fp:string,time:int,address:string} Empty strings and 0 for none; an empty
	 *     address for one recorded by an earlier version.
	 */
	protected function key_refusal()
	{
		if (!preg_match('/^([0-9a-f]{64}) ([0-9]{1,12})(?: ([0-9a-f]{64}))?$/', (string) $this->config[self::KEY_REFUSED], $m))
		{
			return array('key_fp' => '', 'time' => 0, 'address' => '');
		}
		return array('key_fp' => $m[1], 'time' => (int) $m[2], 'address' => isset($m[3]) ? $m[3] : '');
	}

	/**
	 * Whether the gateway's last word was a refusal that holds for the posts too: the extension
	 * is configured, yet no post is assessed.
	 *
	 * @return bool
	 */
	public function refused()
	{
		$error = $this->last_error();
		return $error !== null && ($error['route'] === self::ROUTE_POSTS || $error['status'] === 401);
	}

	/**
	 * Forgets the last refusal.
	 *
	 * @return void
	 */
	protected function forget_error()
	{
		if ((string) $this->config[self::LAST_ERROR] !== '')
		{
			$this->config->set(self::LAST_ERROR, '');
			$this->config->set(self::LAST_ERROR_TIME, 0, false);
		}
	}

	/**
	 * The last refusal, for the ACP.
	 *
	 * @return array{status:int,code:string,time:int,route:string}|null Null when there was none.
	 *     One recorded by an earlier version names no route: it reads as the posts'.
	 */
	public function last_error()
	{
		$value = (string) $this->config[self::LAST_ERROR];
		if (!preg_match('/^(\d{3}) ([a-z0-9_]{1,40})(?: (oceny|zgloszenia|wycofanie))?$/', $value, $m))
		{
			return null;
		}
		return array('status' => (int) $m[1], 'code' => $m[2], 'time' => (int) $this->config[self::LAST_ERROR_TIME],
			'route' => isset($m[3]) ? $m[3] : self::ROUTE_POSTS);
	}

	/**
	 * Remembers that the gateway accepts no post before a moment: nothing is sent until then,
	 * neither from an author's request nor from the cron task (the shared pause of sending),
	 * and the ACP says why. Only the kind, the refusal's code and the moment: never the key, a
	 * request or a response.
	 *
	 * @param string $kind  One of {@see PAUSE_KINDS}; anything else reads as {@see PAUSE_UNAVAILABLE}.
	 * @param string $code  The refusal's `kod`, or the extension's own label (`network`, `http_503`).
	 * @param int    $until Unix seconds.
	 * @return void
	 */
	public function record_pause($kind, $code, $until)
	{
		$this->config->set(self::PAUSE_KIND, in_array($kind, self::PAUSE_KINDS, true) ? $kind : self::PAUSE_UNAVAILABLE);
		$this->config->set(self::PAUSE_CODE, preg_match('/^[a-z0-9_]{1,40}$/', (string) $code) ? (string) $code : '');
		$this->config->set(self::PAUSE_UNTIL, (int) $until, false);
	}

	/**
	 * Forgets the gateway's pause: it accepted a post again.
	 *
	 * @return void
	 */
	public function clear_pause()
	{
		if ((string) $this->config[self::PAUSE_KIND] !== '' || (int) $this->config[self::PAUSE_UNTIL] !== 0)
		{
			$this->config->set(self::PAUSE_KIND, '');
			$this->config->set(self::PAUSE_CODE, '');
			$this->config->set(self::PAUSE_UNTIL, 0, false);
		}
	}

	/**
	 * The gateway's pause, while it lasts.
	 *
	 * @param int $now Unix seconds.
	 * @return array{kind:string,code:string,until:int}|null Null when there is none, or it is over.
	 */
	public function pause($now)
	{
		$kind = (string) $this->config[self::PAUSE_KIND];
		$until = (int) $this->config[self::PAUSE_UNTIL];
		if ($until <= (int) $now || !in_array($kind, self::PAUSE_KINDS, true))
		{
			return null;
		}
		return array('kind' => $kind, 'code' => (string) $this->config[self::PAUSE_CODE], 'until' => $until);
	}

	/**
	 * Counts a delivery whose signature the webhook refused, for the ACP: the reason
	 * ({@see REJECTION_REASONS}) and the moment of the last one, and how many since a delivery
	 * last passed. Never the header, the body or the secret.
	 *
	 * One dynamic `config` value (not cached, so a refused request never empties phpBB's
	 * config cache): `<count> <reason> <unix seconds>`. Two refusals at the same moment may
	 * count once; it is a trace, not a ledger.
	 *
	 * @param string $reason One of {@see REJECTION_REASONS}; anything else is not recorded.
	 * @param int    $now    Unix seconds.
	 * @return void
	 */
	public function record_rejection($reason, $now)
	{
		if (!in_array($reason, self::REJECTION_REASONS, true))
		{
			return;
		}
		$last = $this->rejections();
		$count = ($last !== null) ? min(999999999, $last['count'] + 1) : 1;
		$this->config->set(self::SIGNATURE_REJECTED, $count . ' ' . $reason . ' ' . (int) $now, false);
	}

	/**
	 * Forgets the refused signatures: a delivery passed, or the administrator entered a new
	 * secret.
	 *
	 * @return void
	 */
	public function forget_rejections()
	{
		if ((string) $this->config[self::SIGNATURE_REJECTED] !== '')
		{
			$this->config->set(self::SIGNATURE_REJECTED, '', false);
		}
	}

	/**
	 * The refused signatures since a delivery last passed, for the ACP.
	 *
	 * @return array{count:int,reason:string,time:int}|null Null when there were none.
	 */
	public function rejections()
	{
		if (!preg_match('/^([1-9][0-9]{0,8}) (malformed|stale|mismatch) ([0-9]{1,12})$/', (string) $this->config[self::SIGNATURE_REJECTED], $m))
		{
			return null;
		}
		return array('count' => (int) $m[1], 'reason' => $m[2], 'time' => (int) $m[3]);
	}

	/**
	 * Validates and stores the ACP form.
	 *
	 * An empty key or secret field keeps the stored value, so the page never needs to show
	 * either of them back. A save also ends the gateway's pause of sending ({@see clear_pause}):
	 * it is the administrator's own action - typically a new key or gateway address after a
	 * refusal - and the next post tries the gateway at once; a pause that still holds comes
	 * back with that one refused request. A new secret also forgets the refused signatures
	 * ({@see forget_rejections}): they were refused with the old one. The last refusal is forgotten
	 * when the key, the gateway or the profile changes, and when it was not about the posts (the
	 * page showed it); one of the posts whose cause may still be there stays ({@see accepted}).
	 *
	 * @param array<string,mixed> $values enabled (bool), gateway_url, api_key, webhook_secret,
	 *     profile, fail_mode, censored, blocked (strings), timeout_min (int), forums (int[]),
	 *     groups (int[], optional: none selected means every group), consent (bool, optional:
	 *     absent leaves the consent as it is).
	 * @param array<int,int>      $known_groups The board's group ids: a selected group must be one.
	 * @return array<int,string> Language keys of the problems; empty when everything was saved.
	 */
	public function save(array $values, array $known_groups = array())
	{
		$errors = array();
		$url = rtrim(trim((string) $values['gateway_url']), '/');
		if (!self::valid_url($url))
		{
			$errors[] = 'MINOS_ERROR_GATEWAY_URL';
		}
		$key = trim((string) $values['api_key']);
		if ($key !== '' && !self::valid_key($key))
		{
			$errors[] = 'MINOS_ERROR_API_KEY';
		}
		$secret = trim((string) $values['webhook_secret']);
		if ($secret !== '' && !self::valid_secret($secret))
		{
			$errors[] = 'MINOS_ERROR_WEBHOOK_SECRET';
		}
		$profile = (string) $values['profile'];
		$fail_mode = (string) $values['fail_mode'];
		$censored = (string) $values['censored'];
		$blocked = (string) $values['blocked'];
		$timeout = (int) $values['timeout_min'];
		if (!in_array($profile, self::PROFILES, true)
			|| !in_array($fail_mode, array(self::FAIL_OPEN, self::FAIL_CLOSED), true)
			|| !in_array($censored, array(self::CENSORED_PUBLISH, self::HOLD), true)
			|| !in_array($blocked, array(self::HOLD, self::BLOCKED_DELETE), true))
		{
			$errors[] = 'MINOS_ERROR_CHOICE';
		}
		if ($timeout !== self::clamp_timeout($timeout))
		{
			$errors[] = 'MINOS_ERROR_TIMEOUT';
		}
		$groups = array();
		foreach (isset($values['groups']) ? (array) $values['groups'] : array() as $id)
		{
			if ((int) $id > 0)
			{
				$groups[(int) $id] = (int) $id;
			}
		}
		if (array_diff($groups, array_map('intval', $known_groups)))
		{
			$errors[] = 'MINOS_ERROR_GROUPS';
		}
		if ($errors)
		{
			return $errors;
		}

		$forums = array();
		foreach ((array) $values['forums'] as $id)
		{
			if ((int) $id > 0)
			{
				$forums[(int) $id] = (int) $id;
			}
		}

		if (!$this->refused() || ($key !== '' && $key !== $this->api_key())
			|| $url !== $this->gateway_url() || $profile !== $this->profile())
		{
			$this->forget_error();
		}
		if ($key !== '' && $key !== $this->api_key() && isset($this->config[self::KEY_REFUSED]))
		{
			// It was about the key that goes.
			$this->config->set(self::KEY_REFUSED, '', false);
		}
		$this->config->set(self::ENABLED, empty($values['enabled']) ? 0 : 1);
		$this->config->set(self::GATEWAY_URL, $url);
		$this->config->set(self::PROFILE, $profile);
		$this->config->set(self::FAIL_MODE, $fail_mode);
		$this->config->set(self::TIMEOUT_MIN, $timeout);
		$this->config->set(self::CENSORED, $censored);
		$this->config->set(self::BLOCKED, $blocked);
		if (isset($values['consent']))
		{
			$this->config->set(self::CONSENT, empty($values['consent']) ? 0 : 1);
		}
		$this->set_text(self::FORUMS, $forums ? json_encode(array_values($forums)) : '');
		$this->set_text(self::GROUPS, $groups ? json_encode(array_values($groups)) : '');
		if ($key !== '')
		{
			$this->set_text(self::API_KEY, $key);
		}
		if ($secret !== '')
		{
			$this->set_text(self::WEBHOOK_SECRET, $secret);
			// The refusals were for the old secret; the next delivery tells about the new one.
			$this->forget_rejections();
		}
		$this->clear_pause();
		return array();
	}

	/**
	 * Whether a gateway URL may receive the key: `https` with a host name and no credentials,
	 * query or fragment; plain `http` only on the loopback, for the mock gateway.
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	public static function valid_url($url)
	{
		$parts = parse_url((string) $url);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))
		{
			return false;
		}
		$scheme = strtolower($parts['scheme']);
		if ($scheme === 'https')
		{
			return true;
		}
		return $scheme === 'http' && in_array(strtolower($parts['host']), array('localhost', '127.0.0.1', '[::1]'), true);
	}

	/**
	 * Whether a string is shaped like a B2B key.
	 *
	 * @param string $key The key.
	 * @return bool
	 */
	public static function valid_key($key)
	{
		return (bool) preg_match('/^wgb2b_[A-Za-z0-9_-]{8,200}$/', (string) $key);
	}

	/**
	 * Whether a string can be a webhook secret: 16 to 255 visible ASCII characters.
	 *
	 * @param string $secret The secret.
	 * @return bool
	 */
	public static function valid_secret($secret)
	{
		return (bool) preg_match('/^[\x21-\x7e]{16,255}$/', (string) $secret);
	}

	/**
	 * A stored list of ids (JSON), read defensively.
	 *
	 * @param string $stored The stored value.
	 * @return array<int,int> The positive integer ids, each once; empty for anything else.
	 */
	protected static function id_list($stored)
	{
		$ids = json_decode((string) $stored, true);
		if (!is_array($ids))
		{
			return array();
		}
		$clean = array();
		foreach ($ids as $id)
		{
			if (is_int($id) && $id > 0)
			{
				$clean[$id] = $id;
			}
		}
		return array_values($clean);
	}

	/**
	 * A timeout within the accepted range.
	 *
	 * @param int $minutes The stored or submitted value; 0 means the default.
	 * @return int Minutes.
	 */
	protected static function clamp_timeout($minutes)
	{
		if ($minutes <= 0)
		{
			return self::DEFAULT_TIMEOUT_MIN;
		}
		return max(self::MIN_TIMEOUT_MIN, min(self::MAX_TIMEOUT_MIN, $minutes));
	}

	/**
	 * A visible prefix of a stored credential.
	 *
	 * @param string $value  The credential.
	 * @param int    $length Characters to show.
	 * @return string
	 */
	protected static function hint($value, $length)
	{
		if ($value === '')
		{
			return '';
		}
		return substr($value, 0, min($length, (int) floor(strlen($value) / 2))) . '…';
	}

	/**
	 * A `config_text` value, read once per request.
	 *
	 * @param string $name The key.
	 * @return string
	 */
	protected function text($name)
	{
		if (!array_key_exists($name, $this->text_cache))
		{
			$this->text_cache[$name] = (string) $this->config_text->get($name);
		}
		return $this->text_cache[$name];
	}

	/**
	 * Stores a `config_text` value.
	 *
	 * @param string $name  The key.
	 * @param string $value The value.
	 * @return void
	 */
	protected function set_text($name, $value)
	{
		$this->config_text->set($name, $value);
		$this->text_cache[$name] = $value;
	}
}
