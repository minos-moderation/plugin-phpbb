<?php

namespace phpbb\config;

/**
 * Stub of phpBB's configuration: an array with `set()`.
 */
class config implements \ArrayAccess
{
	/** @var array<string,mixed> */
	protected $values;

	/** @param array<string,mixed> $values */
	public function __construct(array $values = array())
	{
		$this->values = $values;
	}

	#[\ReturnTypeWillChange]
	public function offsetExists($key)
	{
		return isset($this->values[$key]);
	}

	#[\ReturnTypeWillChange]
	public function offsetGet($key)
	{
		return isset($this->values[$key]) ? $this->values[$key] : '';
	}

	#[\ReturnTypeWillChange]
	public function offsetSet($key, $value)
	{
		$this->values[$key] = $value;
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset($key)
	{
		unset($this->values[$key]);
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 * @param bool   $use_cache
	 * @return void
	 */
	public function set($key, $value, $use_cache = true)
	{
		$this->values[$key] = $value;
	}

	/**
	 * @param string $key
	 * @param mixed  $old_value False for any.
	 * @param mixed  $new_value
	 * @param bool   $use_cache
	 * @return bool Whether it was changed.
	 */
	public function set_atomic($key, $old_value, $new_value, $use_cache = true)
	{
		if ($old_value !== false && isset($this->values[$key]) && (string) $this->values[$key] !== (string) $old_value)
		{
			return false;
		}
		$this->values[$key] = $new_value;
		return true;
	}

	/**
	 * @param string $key
	 * @param bool   $use_cache
	 * @return void
	 */
	public function delete($key, $use_cache = true)
	{
		unset($this->values[$key]);
	}
}
