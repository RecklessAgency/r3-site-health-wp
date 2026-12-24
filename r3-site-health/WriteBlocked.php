<?php

namespace Reckless\SiteHealthWP;

use RuntimeException;

/**
 * A check tried to run a query that is not a read.
 */
final class WriteBlocked extends RuntimeException {
}
