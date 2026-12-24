<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Report;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\Roles;

/**
 * Who holds each privileged role right now. The usermeta row has no
 * timestamp, so this is a snapshot: the agent compares it with yesterday's to
 * see new assignments.
 */
class PrivilegedRoles implements Check {

	public const SUPER_ADMIN = 'network-super-admin';

	public function name(): string {
		return 'privileged-roles';
	}

	public function description(): string {
		return 'Current holders of every role or capability beyond subscriber and customer (snapshot).';
	}

	public function run( DateTimeImmutable $since ): Result {
		$wpdb         = Db::wpdb();
		$definitions  = Roles::definitions();
		$unprivileged = Roles::unprivileged();

		// Leave ordinary users out in SQL: a shop can have hundreds of thousands.
		$plain = array( '', 'a:0:{}' );
		foreach ( $unprivileged as $role ) {
			$plain[] = Roles::sole_role_value( $role );
		}

		$rows = Db::rows(
			"SELECT m.user_id, m.meta_value
			FROM {$wpdb->usermeta} m
			JOIN {$wpdb->users} u ON u.ID = m.user_id
			WHERE m.meta_key = %s AND m.meta_value NOT IN (" . implode( ',', array_fill( 0, count( $plain ), '%s' ) ) . ')
			ORDER BY m.user_id',
			array_merge( array( Roles::capabilities_key() ), $plain )
		);

		$by_role    = array();
		$direct     = array();
		$unreadable = 0;

		foreach ( $rows as $row ) {
			$id   = (int) $row['user_id'];
			$held = Roles::held( $row['meta_value'], $definitions );
			if ( null === $held ) {
				++$unreadable;
				continue;
			}

			foreach ( array_diff( $held['roles'], $unprivileged ) as $role ) {
				$by_role[ Roles::token( $role ) ][] = $id;
			}
			// A role another plugin defines in code only (not stored with the role
			// definitions) looks like a direct capability; the filter can list it.
			foreach ( array_diff( $held['direct'], $unprivileged ) as $capability ) {
				$direct[ $id ][] = Roles::token( $capability );
			}
		}

		$super_admins = Roles::super_admin_ids();
		if ( array() !== $super_admins ) {
			$by_role[ self::SUPER_ADMIN ] = $super_admins;
		}

		ksort( $by_role );

		$grants = array();
		foreach ( $direct as $id => $capabilities ) {
			sort( $capabilities );
			foreach ( $capabilities as $capability ) {
				$grants[] = $id . ':' . $capability;
			}
		}

		$ids = array_keys( $direct );
		foreach ( $by_role as $holders ) {
			$ids = array_merge( $ids, $holders );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		$max_ids        = Report::max_ids();
		$administrators = isset( $by_role['administrator'] ) ? $by_role['administrator'] : array();

		return new Result(
			array_sum( array_map( 'count', $by_role ) ) + count( $direct ),
			$ids,
			array(
				'counts'                                    => array_map( 'count', $by_role ),
				// A stable fingerprint per role so the agent can spot a change without the full list.
				'hashes'                                    => array_map( array( Roles::class, 'fingerprint' ), $by_role ),
				'administrator_ids'                         => array_slice( $administrators, 0, $max_ids ),
				'administrator_ids_truncated'               => count( $administrators ) > $max_ids,
				// Capabilities granted to a user directly, outside any role.
				'direct_capability_holders'                 => count( $direct ),
				'direct_capabilities_hash'                  => Roles::fingerprint( $grants ),
				// Changes when a role is added, removed or given different capabilities.
				'role_definitions_hash'                     => hash( 'sha256', (string) Roles::definitions_raw() ),
				'unprivileged_roles_with_extra_capabilities' => Roles::elevated_unprivileged( $definitions ),
				'unreadable_rows'                           => $unreadable,
				'multisite'                                 => is_multisite(),
			),
			true
		);
	}
}
