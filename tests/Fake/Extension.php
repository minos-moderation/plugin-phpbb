<?php

namespace minos\moderation\tests\Fake;

use minos\moderation\ext;

/**
 * The extension as phpBB's extension manager runs its steps: over phpBB's own services only
 * (the extension's are not in the container once it is disabled), with a recording gateway.
 */
class Extension extends ext
{
	/** @var \minos\moderation\service\transport_interface */
	public $gateway;

	/** @var array<int,string> What it wrote on the console. */
	public $console = array();

	/** @var MemoryTemplate The extension manager's page. */
	public $template;

	/**
	 * @param Board                                              $board   The board: its database and configuration.
	 * @param \minos\moderation\service\transport_interface|null $gateway The gateway; the board's by default.
	 */
	public function __construct(Board $board, $gateway = null)
	{
		$this->gateway = $gateway ?: $board->transport;
		$this->template = new MemoryTemplate();
		parent::__construct(new class($board, $this->template) {
			/** @var array<string,object> */
			private $services;

			public function __construct(Board $board, MemoryTemplate $template)
			{
				$this->services = array(
					'config'      => $board->config,
					'config_text' => $board->config_text,
					'dbal.conn'   => $board->db,
					'dbal.tools'  => new class($board->db) {
						/** @var SqliteDriver */
						private $db;

						public function __construct(SqliteDriver $db)
						{
							$this->db = $db;
						}

						public function sql_table_exists($table)
						{
							return (bool) $this->db->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'")->fetchColumn();
						}
					},
					'log'         => $board->log,
					'template'    => $template,
					'language'    => $board->language,
				);
			}

			public function get($id)
			{
				if (!isset($this->services[$id]))
				{
					throw new \RuntimeException("no service {$id}: the extension's own are gone");
				}
				return $this->services[$id];
			}

			public function getParameter($name)
			{
				return ($name === 'core.table_prefix') ? Board::PREFIX : null;
			}
		});
	}

	protected function transport()
	{
		return $this->gateway;
	}

	protected function console($text)
	{
		$this->console[] = $text;
	}
}
