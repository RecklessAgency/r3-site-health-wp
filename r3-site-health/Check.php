<?php

namespace Reckless\SiteHealthWP;

use DateTimeImmutable;

interface Check {

	/**
	 * Short kebab-case name the agent passes as --check.
	 */
	public function name(): string;

	/**
	 * One line saying what the check counts, shown by --list.
	 */
	public function description(): string;

	/**
	 * Count what happened since the given time (UTC). Must only read: the
	 * command runs every check inside a read-only transaction that is always
	 * rolled back, and refuses any query that is not a read.
	 *
	 * Return counts, IDs and small numeric or status facts only. Never names,
	 * emails, addresses, option values or any other free text from the database.
	 */
	public function run( DateTimeImmutable $since ): Result;
}
