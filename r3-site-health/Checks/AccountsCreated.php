<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Report;
use Reckless\SiteHealthWP\Result;

class AccountsCreated implements Check {

	public function name(): string {
		return 'accounts-created';
	}

	public function description(): string {
		return 'User accounts registered in the window, with the busiest hour.';
	}

	public function run( DateTimeImmutable $since ): Result {
		$wpdb = Db::wpdb();
		$from = Db::utc( $since );

		$count = (int) Db::value( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s", array( $from ) );

		// One more than the cap is enough to say the list was cut.
		$ids = Db::column(
			"SELECT ID FROM {$wpdb->users} WHERE user_registered >= %s ORDER BY user_registered, ID LIMIT %d",
			array( $from, Report::max_ids() + 1 )
		);

		// user_registered is stored in UTC as "YYYY-MM-DD HH:MM:SS".
		$busiest = Db::rows(
			"SELECT LEFT(user_registered, 13) AS hour, COUNT(*) AS total
			FROM {$wpdb->users}
			WHERE user_registered >= %s
			GROUP BY hour
			ORDER BY total DESC, hour ASC
			LIMIT 1",
			array( $from )
		);

		return new Result(
			$count,
			array_map( 'intval', $ids ),
			array(
				'busiest_hour'       => array() === $busiest ? null : $busiest[0]['hour'] . ':00',
				'busiest_hour_count' => array() === $busiest ? 0 : (int) $busiest[0]['total'],
				// On multisite the users table is shared by every site in the network.
				'network_wide'       => is_multisite(),
			)
		);
	}
}
