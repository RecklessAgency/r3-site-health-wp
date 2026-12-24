<?php

namespace Reckless\SiteHealthWP;

use RuntimeException;

/**
 * A read query failed. Reported by class name only: the database error text
 * can echo data.
 */
final class QueryFailed extends RuntimeException {
}
