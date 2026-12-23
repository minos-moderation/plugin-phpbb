<?php

namespace minos\moderation\tests\EndToEnd;

use minos\moderation\service\curl_transport;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use Minos\Mock\Config;
use PHPUnit\Framework\TestCase;

/**
 * The report and withdrawal routes of the shared rules R1-R7 and F11, over HTTP with real
 * processes: the extension's cURL transport talks to the mock gateway of
 * `minos-moderation/client-php` v0.3.0 (as Composer installs it), through a forwarder that adds
 * the mock-only `X-Minos-Mock-Error` header the plugin's requests cannot carry.
 *
 * Only the mock and fakes: no real key, no real gateway. The texts the mock's stand-in for the
 * review keeps are in `relayed.json` of its data directory.
 */
final class ReportRoutesTest extends TestCase
{
	private const MOCK = __DIR__ . '/../../vendor/minos-moderation/client-php/mock-gateway';

	/** The moderator of the board's fake. */
	private const MODERATOR = 5;

	/** @var string */
	private $dir;

	/** @var array<int,array{0:resource,1:int}> Started servers and their ports. */
	private $servers = array();

	/** @var Board */
	private $board;

	/** @var int The mock's port. */
	private $mock_port = 0;

	protected function setUp(): void
	{
		self::assertFileExists(self::MOCK . '/public/index.php', 'the mock gateway comes with minos-moderation/client-php');
		$this->dir = sys_get_temp_dir() . '/minos-phpbb-e2e-' . bin2hex(random_bytes(6));
		mkdir($this->dir, 0700, true);
	}

	protected function tearDown(): void
	{
		foreach ($this->servers as $server)
		{
			proc_terminate($server[0]);
			proc_close($server[0]);
			$socket = @fsockopen('127.0.0.1', $server[1], $errno, $errstr, 0.2);
			self::assertFalse($socket, "the server on port {$server[1]} is still running");
		}
		self::remove($this->dir);
	}

	/**
	 * @param string $path A file or a directory of the test's own.
	 * @return void
	 */
	private static function remove(string $path): void
	{
		if (is_dir($path))
		{
			foreach (scandir($path) ?: array() as $entry)
			{
				if ($entry !== '.' && $entry !== '..')
				{
					self::remove($path . '/' . $entry);
				}
			}
			rmdir($path);
			return;
		}
		unlink($path);
	}

	public function testAReportCarriesItsConsentedTextAndAWithdrawalTakesItBackForOneItemOrForAll(): void
	{
		$this->start();
		$first = $this->reported(true);
		$second = $this->reported(true);

		$this->sweep(0);

		// `200` with `przekazanie: przekazane`: counted, and the review holds the text.
		foreach (array($first, $second) as $id)
		{
			$report = array_values($this->board->report_queue->reports_of('phpbb:' . $id))[0];
			self::assertSame(array('sent', 'przekazane', ''), array($report['status'], $report['outcome'], $report['assessed_text']));
		}
		self::assertCount(2, $this->forwarded('/api/v1/b2b/zgloszenia'));
		$relayed = $this->relayed();
		self::assertSame(array('phpbb:' . $first, 'phpbb:' . $second), array_keys($relayed));
		self::assertStringContainsString('Testowy wpis', $relayed['phpbb:' . $first]);

		// One item: `{"id": ...}`.
		$this->board->reporter->withdraw_one('phpbb:' . $first, time());
		$this->sweep(5);
		self::assertSame(array('phpbb:' . $second), array_keys($this->relayed()), 'the first text is gone, the second stays');
		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'confirmed by a 200');

		// Everything: `{"wszystkie": true}`.
		$this->board->reporter->withdraw_all(time());
		$this->sweep(10);
		self::assertSame(array(), $this->relayed());
		self::assertSame(array(), $this->board->report_queue->open_withdrawals());
		self::assertCount(2, $this->forwarded('/api/v1/b2b/zgloszenia/wycofanie'));
	}

	public function testAReportWithoutConsentLeavesNoTextAndAnswersBezTresci(): void
	{
		$this->start();
		$id = $this->reported(false);

		$this->sweep(0);

		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $id))[0];
		self::assertSame(array('sent', 'bez_tresci'), array($report['status'], $report['outcome']));
		self::assertSame(array(), $this->relayed(), 'no consent, no text at the review');
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function relays(): array
	{
		return array(
			'relayed to the review'   => array('przekazane', false),
			'the review is switched off' => array('wylaczone', false),
			'the review refused it'   => array('odrzucone', true),
		);
	}

	/**
	 * @dataProvider relays
	 */
	public function testEveryPrzekazanieIsHandled(string $relay, bool $text_lost): void
	{
		$this->start(array('MINOS_MOCK_RELAY' => $relay));
		$id = $this->reported(true);

		$this->sweep(0);

		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $id))[0];
		self::assertSame(array('sent', $relay), array($report['status'], $report['outcome']), 'counted whatever the review did');
		self::assertSame($text_lost, $this->board->settings->text_lost() > 0, 'only a refused text is told to the administrator');
		self::assertNull($this->board->settings->last_error(), 'none of them is a configuration error');
		self::assertSame($relay === 'przekazane', array_key_exists('phpbb:' . $id, $this->relayed()));
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function keyStoreCodes(): array
	{
		return array(
			'the key is being restored'       => array('klucz_odtwarzany'),
			'the key store is not reconciled' => array('magazyn_kluczy_nieuzgodniony'),
			'the key store is unavailable'    => array('magazyn_niedostepny'),
		);
	}

	/**
	 * Shared rule F11 on a report: a transient refusal, the same report sent again after the wait
	 * the gateway named, the key untouched.
	 *
	 * @dataProvider keyStoreCodes
	 */
	public function testAKeyStoreRefusalOfAReportIsWaitedForAndTheSameReportIsSentAgain(string $code): void
	{
		$this->start();
		$id = $this->reported(true);
		$key = $this->board->settings->api_key();
		$this->ask($code);

		$this->sweep(0);

		$answered = $this->forwarded('/api/v1/b2b/zgloszenia');
		self::assertSame(array(503, $code), array($answered[0]['status'], $answered[0]['code']));
		$wait = (int) $answered[0]['retry_after'];
		self::assertGreaterThan(0, $wait, 'the mock names the wait in a Retry-After header too');
		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $id))[0];
		self::assertSame(array('queued', $code, '1'), array($report['status'], $report['error_code'], $report['attempts']));
		self::assertSame($this->now + $wait, (int) $report['retry_at'], 'resent after ponow_za_s');
		self::assertNotSame('', $report['assessed_text'], 'the consented text waits with the report');
		self::assertNull($this->board->settings->last_error(), 'not a configuration error');
		self::assertSame($key, $this->board->settings->api_key(), 'the key is not invalidated');
		self::assertSame(array(), $this->relayed());

		// Before the wait is over nothing is sent; after it, with the store back, the same report is.
		$this->sweep($wait - 1);
		self::assertCount(1, $this->forwarded('/api/v1/b2b/zgloszenia'));
		$this->ask('');
		$this->sweep($wait + 1);
		$report = array_values($this->board->report_queue->reports_of('phpbb:' . $id))[0];
		self::assertSame(array('sent', 'przekazane'), array($report['status'], $report['outcome']));
		self::assertCount(2, $this->forwarded('/api/v1/b2b/zgloszenia'));
		self::assertArrayHasKey('phpbb:' . $id, $this->relayed());
	}

	/**
	 * Shared rules F11 and R6 on a withdrawal: it stays queued and is sent again, never dropped.
	 *
	 * @dataProvider keyStoreCodes
	 */
	public function testAKeyStoreRefusalOfAWithdrawalKeepsItQueuedUntilItIsConfirmed(string $code): void
	{
		$this->start();
		$id = $this->reported(true);
		$this->sweep(0);
		self::assertArrayHasKey('phpbb:' . $id, $this->relayed());
		$this->ask($code);
		$key = $this->board->settings->api_key();
		$fingerprint = $this->board->settings->key_fingerprint();
		$this->board->reporter->withdraw_all($this->now);

		$this->sweep(5);

		$answered = $this->forwarded('/api/v1/b2b/zgloszenia/wycofanie');
		self::assertSame(array(503, $code), array($answered[0]['status'], $answered[0]['code']));
		$wait = (int) $answered[0]['retry_after'];
		self::assertGreaterThan(0, $wait);
		$open = array_values($this->board->report_queue->open_withdrawals());
		self::assertCount(1, $open, 'still queued');
		self::assertSame(array($code, '1'), array($open[0]['error_code'], $open[0]['attempts']));
		self::assertSame($this->now + 5 + $wait, (int) $open[0]['retry_at']);
		self::assertArrayHasKey('phpbb:' . $id, $this->relayed(), 'the text is still at the review');
		self::assertNull($this->board->settings->last_error());
		self::assertSame($key, $this->board->settings->api_key(), 'the key is not invalidated');
		self::assertTrue($this->board->report_queue->texts_relayed_under($fingerprint), 'the key-change lock still holds');

		$this->ask('');
		$this->sweep(5 + $wait + 1);

		self::assertSame(array(), $this->board->report_queue->open_withdrawals(), 'confirmed by a 200');
		self::assertSame(array(), $this->relayed());
	}

	public function testAKeyTheGatewayDoesNotKnowReleasesTheKeyChangeLockAndOnlyThen(): void
	{
		// The key sent a text; its withdrawal waits, so the key must not be replaced.
		$this->start();
		$id = $this->reported(true);
		$this->sweep(0);
		self::assertArrayHasKey('phpbb:' . $id, $this->relayed());
		$fingerprint = $this->board->settings->key_fingerprint();
		self::assertTrue($this->board->report_queue->texts_relayed_under($fingerprint), 'a text left under this key');
		$this->board->reporter->withdraw_all($this->now);

		// A gateway that does not know this key: the mock answers 401 brak_klucza, as the real one.
		$other = $this->serve(array(PHP_BINARY, '-S', '127.0.0.1:%d', '-t', self::MOCK . '/public'), array(
			'MINOS_MOCK_KEY'      => 'wgb2b_atrapa_inny_klucz_00000000000000',
			'MINOS_MOCK_DATA_DIR' => $this->dir . '/other',
			'MINOS_MOCK_WEBHOOK_URL' => 'http://127.0.0.1:9/minos/webhook',
		));
		$this->board->configure(array(settings::GATEWAY_URL => "http://127.0.0.1:{$other}"), array(settings::API_KEY => Config::DEFAULT_KEY));
		self::assertSame(0, $this->board->settings->key_unknown_since($fingerprint), 'locked until the 401');
		$this->sweep(5);

		$open = array_values($this->board->report_queue->open_withdrawals());
		self::assertCount(1, $open);
		self::assertSame(array(401, 'brak_klucza'), array((int) $open[0]['http_status'], $open[0]['error_code']));
		self::assertGreaterThan(0, $this->board->settings->key_unknown_since($fingerprint),
			'the gateway does not know the key: nothing else can confirm the withdrawal, so the key may be replaced');
	}

	/** @var int The moment the test's sweeps count from. */
	private $now = 0;

	/**
	 * Starts the mock, the forwarder in front of it and the board that talks to them.
	 *
	 * @param array<string,string> $mock_env More of the mock's environment.
	 * @return void
	 */
	private function start(array $mock_env = array()): void
	{
		require_once self::MOCK . '/autoload.php';
		$this->now = time() + 60;
		$this->mock_port = $this->serve(array(PHP_BINARY, '-S', '127.0.0.1:%d', '-t', self::MOCK . '/public'), $mock_env + array(
			'MINOS_MOCK_DATA_DIR'    => $this->dir,
			'MINOS_MOCK_WEBHOOK_URL' => 'http://127.0.0.1:9/minos/webhook',
			'MINOS_MOCK_DELAY_S'     => '0',
		));
		$proxy = $this->serve(array(PHP_BINARY, '-S', '127.0.0.1:%d', __DIR__ . '/mock_error_router.php'), array(
			'MINOS_E2E_TARGET'     => "http://127.0.0.1:{$this->mock_port}",
			'MINOS_E2E_ERROR_FILE' => $this->dir . '/error.code',
			'MINOS_E2E_LOG'        => $this->dir . '/forwarded.jsonl',
		));
		$this->board = Board::open($this->dir . '/board.sqlite', new curl_transport());
		$this->board->configure(array(settings::GATEWAY_URL => "http://127.0.0.1:{$proxy}"), array(settings::API_KEY => Config::DEFAULT_KEY));
	}

	/**
	 * A post the gateway judged `zablokowane` and a moderator then restored: a wrong-verdict
	 * report is queued, with its text when the consent is on.
	 *
	 * @param bool $consent Whether the forum consents to the text going with the report.
	 * @return int The post id.
	 */
	private function reported(bool $consent): int
	{
		$this->board->settings->set_consent($consent);
		static $number = 0;
		$number++;
		$id = $this->board->posting('Testowy wpis numer ' . $number . ' o pogodzie.')['post_id'];
		self::assertSame(200, $this->board->deliver(array(
			'id'           => 'phpbb:' . $id,
			'status'       => 'ocenione',
			'kwalifikacja' => 'zablokowane',
			'kategorie'    => array(),
			'wsparcie'     => false,
			'wersja'       => '3f0c9a41d2b7e8c5',
		)));
		$this->board->user->data['user_id'] = self::MODERATOR;
		$this->board->auth->global['m_approve'] = true;
		$post = $this->board->post($id);
		$this->board->visibility->set_post_visibility(ITEM_APPROVED, array($id), (int) $post['topic_id'], (int) $post['forum_id'],
			self::MODERATOR, time(), '', true, true);
		$this->board->user->data['user_id'] = 1;
		return $id;
	}

	/**
	 * The cron task, this many seconds after the test began.
	 *
	 * @param int $after Seconds.
	 * @return void
	 */
	private function sweep(int $after): void
	{
		$this->board->sweeper()->sweep($this->now + $after);
	}

	/**
	 * Makes the forwarder ask the mock for a refusal ('' for none).
	 *
	 * @param string $code The mock's `X-Minos-Mock-Error` value.
	 * @return void
	 */
	private function ask(string $code): void
	{
		file_put_contents($this->dir . '/error.code', $code);
	}

	/**
	 * What the forwarder saw on a route, in order.
	 *
	 * @param string $path The route.
	 * @return array<int,array{path:string,code:string,status:int,retry_after:string}>
	 */
	private function forwarded(string $path): array
	{
		$lines = is_file($this->dir . '/forwarded.jsonl') ? (file($this->dir . '/forwarded.jsonl', FILE_IGNORE_NEW_LINES) ?: array()) : array();
		$seen = array();
		foreach ($lines as $line)
		{
			$entry = json_decode($line, true);
			if ($entry['path'] === $path)
			{
				$seen[] = $entry;
			}
		}
		return $seen;
	}

	/**
	 * The texts the mock's stand-in for the review holds.
	 *
	 * @return array<string,string>
	 */
	private function relayed(): array
	{
		$file = $this->dir . '/relayed.json';
		$all = is_file($file) ? json_decode((string) file_get_contents($file), true) : array();
		return is_array($all) ? $all : array();
	}

	/**
	 * Starts PHP's built-in server on a free port and waits until it answers.
	 *
	 * @param array<int,string>    $command With `%d` where the port goes.
	 * @param array<string,string> $env
	 * @return int The port.
	 */
	private function serve(array $command, array $env): int
	{
		for ($try = 0; $try < 5; $try++)
		{
			$port = random_int(20000, 40000);
			$argv = array_map(static function ($part) use ($port) {
				return str_replace('%d', (string) $port, $part);
			}, $command);
			// An array, not a string: a string runs through `sh -c`, and terminating the shell
			// would leave PHP's server running.
			$server = proc_open($argv, array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')),
				$pipes, null, $env + (is_array(getenv()) ? getenv() : array()));
			self::assertIsResource($server);
			for ($wait = 0; $wait < 50; $wait++)
			{
				$socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
				if ($socket !== false)
				{
					fclose($socket);
					$this->servers[] = array($server, $port);
					return $port;
				}
				usleep(100000);
			}
			proc_terminate($server);
			proc_close($server);
		}
		self::fail('the built-in server did not start');
	}
}
