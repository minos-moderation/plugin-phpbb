<?php

namespace minos\moderation\tests\Fake;

/**
 * phpBB's `\phpbb\config\db`: loaded once from the `config` table, written through to it. Two
 * objects on one database are two requests: neither sees what the other set after it loaded.
 */
class StoredConfig extends \phpbb\config\config
{
	/** @var SqliteDriver */
	private $db;

	/** @var string */
	private $table;

	public function __construct(SqliteDriver $db, string $table)
	{
		$this->db = $db;
		$this->table = $table;
		$values = array();
		foreach ($db->pdo->query('SELECT config_name, config_value FROM ' . $table)->fetchAll(\PDO::FETCH_NUM) as $row)
		{
			$values[$row[0]] = (string) $row[1];
		}
		parent::__construct($values);
	}

	public function set($key, $value, $use_cache = true)
	{
		$statement = $this->db->pdo->prepare('INSERT OR REPLACE INTO ' . $this->table . ' (config_name, config_value, is_dynamic) VALUES (?, ?, ?)');
		$statement->execute(array($key, (string) $value, $use_cache ? 0 : 1));
		parent::set($key, $value, $use_cache);
	}

	/**
	 * phpBB compares with the row, not with this object's copy, and inserts a row only for a name
	 * the copy does not have.
	 */
	public function set_atomic($key, $old_value, $new_value, $use_cache = true)
	{
		if ($old_value === false || !isset($this[$key]))
		{
			$this->set($key, $new_value, $use_cache);
			return true;
		}
		$statement = $this->db->pdo->prepare('UPDATE ' . $this->table . ' SET config_value = ? WHERE config_name = ? AND config_value = ?');
		$statement->execute(array((string) $new_value, $key, (string) $old_value));
		if ($statement->rowCount() === 0)
		{
			return false;
		}
		parent::set($key, $new_value, $use_cache);
		return true;
	}

	public function delete($key, $use_cache = true)
	{
		$this->db->pdo->prepare('DELETE FROM ' . $this->table . ' WHERE config_name = ?')->execute(array($key));
		parent::delete($key, $use_cache);
	}
}
