<?php

namespace phpbb\extension;

/**
 * Stub of phpBB's extension base class.
 */
class base
{
	/** @var mixed The service container. */
	protected $container;

	public function __construct($container)
	{
		$this->container = $container;
	}

	public function is_enableable()
	{
		return true;
	}

	/**
	 * phpBB's (running the migrations): the stub finishes at once.
	 *
	 * @param mixed $old_state
	 * @return bool
	 */
	public function enable_step($old_state)
	{
		return false;
	}

	/**
	 * phpBB's: nothing to do, finished.
	 *
	 * @param mixed $old_state
	 * @return bool
	 */
	public function disable_step($old_state)
	{
		return false;
	}

	/**
	 * phpBB's (reverting the migrations, one a step): the stub finishes at once.
	 *
	 * @param mixed $old_state
	 * @return bool
	 */
	public function purge_step($old_state)
	{
		return false;
	}
}
