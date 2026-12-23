<?php

namespace minos\moderation\tests\Fake;

use minos\moderation\service\report_sender;

/**
 * The sender, with a clock that stands still unless a test moves it on while a run lasts: a
 * second that passes in the middle of a test changes no expected time.
 */
class ClockedSender extends report_sender
{
	/** @var int Seconds the clock is ahead. */
	public static $ahead = 0;

	protected function clock()
	{
		return 1000000000 + self::$ahead;
	}
}
