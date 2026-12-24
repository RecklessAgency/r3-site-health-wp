<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\Roles;

/**
 * Accounts registered in the window that already hold an administrator-level
 * role. An existing account promoted in the window is not seen here: the
 * capabilities row has no timestamp. The privileged-roles snapshot covers that.
 */
class AdminCreated implements Check {

	public function name(): string {
		return 'admin-created';
	}

	public function description(): string {
		return 'Accounts registered in the window that hold administrator or shop manager.';
	}

	public function run( DateTimeImmutable $since ): Result {
		$wpdb        = Db::wpdb();
		$definitions = Roles::definitions();
		$wanted      = Roles::admin_roles();

		$rows = Db::rows(
			"SELECT u.ID, m.meta_value
			FROM {$wpdb->users} u
			JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s
			WHERE u.user_registered >= %s
			ORDER BY u.ID",
			array( Roles::capabilities_key(), Db::utc( $since ) )
		);

		$ids     = array();
		$by_role = array();
		foreach ( $wanted as $role ) {
			$by_role[ Roles::token( $role ) ] = 0;
		}

		foreach ( $rows as $row ) {
			$held = Roles::held( $row['meta_value'], $definitions );
			foreach ( array_intersect( $wanted, null === $held ? array() : $held['roles'] ) as $role ) {
				$ids[] = (int) $row['ID'];
				++$by_role[ Roles::token( $role ) ];
			}
		}

		$super_admins = Roles::super_admin_ids();
		if ( array() !== $super_admins ) {
			$new = Db::rows_in(
				"SELECT ID FROM {$wpdb->users} WHERE user_registered >= %s AND ID IN ({in}) ORDER BY ID",
				$super_admins,
				'%d',
				array( Db::utc( $since ) )
			);

			$by_role[ PrivilegedRoles::SUPER_ADMIN ] = count( $new );
			$ids                                     = array_merge( $ids, array_map( 'intval', array_column( $new, 'ID' ) ) );
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return new Result(
			count( $ids ),
			$ids,
			array(
				'by_role'                 => $by_role,
				// Fixed text, not data: why promotions of existing accounts are not counted.
				'role_changes_detectable' => false,
				'role_changes_note'       => 'capabilities usermeta has no timestamp; compare the privileged-roles snapshot',
			)
		);
	}
}
