<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\Roles;

/**
 * Who holds application passwords right now (snapshot). An application
 * password is a standing login to the REST API that survives a password reset.
 */
class ApplicationPasswords implements Check {

	public function name(): string {
		return 'application-passwords';
	}

	public function description(): string {
		return 'Users holding application passwords and how many there are (snapshot).';
	}

	public function run( DateTimeImmutable $since ): Result {
		$wpdb = Db::wpdb();

		$rows = Db::rows(
			"SELECT m.user_id, m.meta_value
			FROM {$wpdb->usermeta} m
			JOIN {$wpdb->users} u ON u.ID = m.user_id
			WHERE m.meta_key = %s AND m.meta_value NOT IN (%s, %s)
			ORDER BY m.user_id",
			array( '_application_passwords', '', 'a:0:{}' )
		);

		$ids        = array();
		$passwords  = 0;
		$recent     = 0;
		$unreadable = 0;
		$entries    = array();
		$from       = $since->getTimestamp();

		foreach ( $rows as $row ) {
			$id    = (int) $row['user_id'];
			$items = Roles::unserialise( $row['meta_value'] );
			if ( ! is_array( $items ) ) {
				++$unreadable;
				continue;
			}
			if ( array() === $items ) {
				continue;
			}

			$ids[] = $id;
			foreach ( $items as $item ) {
				++$passwords;
				$uuid      = is_array( $item ) && isset( $item['uuid'] ) && is_scalar( $item['uuid'] ) ? (string) $item['uuid'] : '';
				$entries[] = $id . ':' . $uuid;
				if ( is_array( $item ) && isset( $item['created'] ) && is_numeric( $item['created'] ) && (int) $item['created'] >= $from ) {
					++$recent;
				}
			}
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $entries );

		return new Result(
			count( $ids ),
			$ids,
			array(
				'passwords'         => $passwords,
				'created_in_window' => $recent,
				// Changes when any password is added or removed, including for a user who already has one.
				'hash'              => Roles::fingerprint( $entries ),
				'unreadable_rows'   => $unreadable,
			),
			true
		);
	}
}
