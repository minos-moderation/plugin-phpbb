<?php

namespace minos\moderation\tests\Acp;

use minos\moderation\event\acp_notice;
use minos\moderation\service\settings;
use minos\moderation\tests\Fake\Board;
use minos\moderation\tests\Fake\MemoryTemplate;
use PHPUnit\Framework\TestCase;

/**
 * The notice on every ACP page while the extension is switched on but cannot submit posts
 * (the plugins' shared rule F8).
 */
final class AcpNoticeTest extends TestCase
{
	/** @var Board */
	private $board;

	/** @var MemoryTemplate */
	private $template;

	protected function setUp(): void
	{
		$this->board = Board::open();
		$this->template = new MemoryTemplate();
	}

	public function testItListensToEveryAcpPagesHeader(): void
	{
		self::assertSame(array('core.adm_page_header' => 'show_problems'), acp_notice::getSubscribedEvents());
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:array<string,string>,2:array<int,string>}>
	 */
	public function unusableConfigurations(): array
	{
		return array(
			'no key'            => array(array(), array(settings::API_KEY => ''), array('MINOS_PROBLEM_API_KEY')),
			'no secret'         => array(array(), array(settings::WEBHOOK_SECRET => ''), array('MINOS_PROBLEM_WEBHOOK_SECRET')),
			'a plain-http gateway' => array(array(settings::GATEWAY_URL => 'http://gateway.example'), array(), array('MINOS_PROBLEM_GATEWAY_URL')),
			'nothing at all'    => array(array(settings::GATEWAY_URL => ''), array(settings::API_KEY => '', settings::WEBHOOK_SECRET => ''),
				array('MINOS_PROBLEM_GATEWAY_URL', 'MINOS_PROBLEM_API_KEY', 'MINOS_PROBLEM_WEBHOOK_SECRET')),
		);
	}

	/**
	 * @dataProvider unusableConfigurations
	 * @param array<string,mixed>  $config
	 * @param array<string,string> $config_text
	 * @param array<int,string>    $problems
	 */
	public function testSwitchedOnWithoutAUsableConfigurationEveryAcpPageSaysWhy(array $config, array $config_text, array $problems): void
	{
		$this->board->configure($config, $config_text);

		$this->header();

		self::assertTrue($this->template->vars['S_MINOS_NOT_READY_NOTICE']);
		foreach ($problems as $key)
		{
			self::assertStringContainsString($this->board->language->lang($key), $this->template->vars['MINOS_NOT_READY_NOTICE']);
		}
		foreach (array(Board::KEY, Board::SECRET, 'gateway.example') as $stored)
		{
			self::assertStringNotContainsString($stored, $this->template->everything(), 'what is missing, never a stored value');
		}
	}

	public function testTheNoticeIsEscapedForThePage(): void
	{
		$this->board->configure(array(), array(settings::API_KEY => ''));
		$language = new class(__DIR__ . '/../../language/pl') extends \phpbb\language\language {
			public function lang()
			{
				$args = func_get_args();
				return ($args[0] === 'MINOS_PROBLEM_API_KEY') ? 'brak <b>klucza</b> & "API"' : parent::lang(...$args);
			}
		};
		$notice = new acp_notice($this->board->settings, $this->template, $language);

		$notice->show_problems(new \phpbb\event\data(array('page_title' => 'Panel administracji', 'adm_page_header_override' => false)));

		self::assertStringContainsString('brak &lt;b&gt;klucza&lt;/b&gt; &amp; &quot;API&quot;', $this->template->vars['MINOS_NOT_READY_NOTICE']);
		self::assertStringNotContainsString('<b>', $this->template->vars['MINOS_NOT_READY_NOTICE'], 'phpBB prints template variables as they are');
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:array<string,string>}>
	 */
	public function nothingToSay(): array
	{
		return array(
			'ready'                     => array(array(), array()),
			'switched off, unconfigured' => array(array(settings::ENABLED => 0), array(settings::API_KEY => '')),
		);
	}

	/**
	 * @dataProvider nothingToSay
	 * @param array<string,mixed>  $config
	 * @param array<string,string> $config_text
	 */
	public function testOtherwiseThePagesStayAsTheyAre(array $config, array $config_text): void
	{
		$this->board->configure($config, $config_text);

		$this->header();

		self::assertSame(array(), $this->template->vars);
	}

	/**
	 * Shared rule F11: a key-store `503` pauses sending but leaves the configuration usable,
	 * so the notice about what is missing (F8) says nothing: the key is not "invalid".
	 */
	public function testAKeyStoreRefusalIsNotAMissingConfiguration(): void
	{
		$this->board->settings->record_pause(settings::PAUSE_UNAVAILABLE, 'klucz_odtwarzany', time() + 300);

		$this->header();

		self::assertTrue($this->board->settings->is_ready());
		self::assertSame(array(), $this->template->vars);
	}

	/**
	 * A disabling that was interrupted leaves the extension enabled for phpBB with its reports held
	 * back: every ACP page says so, also with the assessment switched off.
	 */
	public function testAnInterruptedDisablingIsToldOnEveryAcpPage(): void
	{
		$this->board->settings->set_leaving(time());
		$this->header();
		self::assertSame(array(), $this->template->vars, 'a disabling that is going on');

		$this->board->configure(array(settings::ENABLED => 0));
		$this->board->settings->set_leaving(time() - settings::LEAVING_S);
		$this->header();
		self::assertSame(array('S_MINOS_LEAVING_NOTICE', 'MINOS_LEAVING_NOTICE'), array_keys($this->template->vars));
		self::assertStringContainsString('wyłączanie rozszerzenia zostało przerwane', $this->template->vars['MINOS_LEAVING_NOTICE']);
		$page = (string) file_get_contents(__DIR__ . '/../../adm/style/event/acp_overall_header_body_before.html');
		self::assertStringContainsString('{MINOS_LEAVING_NOTICE}', $page);
	}

	private function header(): void
	{
		$notice = new acp_notice($this->board->settings, $this->template, $this->board->language);
		$notice->show_problems(new \phpbb\event\data(array('page_title' => 'Panel administracji', 'adm_page_header_override' => false)));
	}
}
