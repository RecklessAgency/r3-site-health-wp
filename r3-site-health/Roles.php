<?php

namespace Reckless\SiteHealthWP;

/**
 * Reads roles and capabilities straight from the database. WordPress keeps a
 * user's roles in one serialised usermeta row per site, with no timestamp.
 */
final class Roles {

	// What a role can hold and still count as unprivileged.
	private const BASELINE_CAPABILITIES = array( 'read', 'level_0' );

	/**
	 * The usermeta key holding a user's roles and capabilities on this site.
	 */
	public static function capabilities_key(): string {
		return Db::wpdb()->get_blog_prefix() . 'capabilities';
	}

	/**
	 * Roles that are not privileged. Every other role is.
	 *
	 * @return array<int, string>
	 */
	public static function unprivileged(): array {
		$roles = apply_filters( 'r3_site_health_unprivileged_roles', array( 'subscriber', 'customer' ) );

		return array_values( array_filter( is_array( $roles ) ? $roles : array(), 'is_string' ) );
	}

	/**
	 * The roles whose new accounts the admin-created check reports.
	 *
	 * @return array<int, string>
	 */
	public static function admin_roles(): array {
		$roles = apply_filters( 'r3_site_health_admin_roles', array( 'administrator', 'shop_manager' ) );

		return array_values( array_filter( is_array( $roles ) ? $roles : array(), 'is_string' ) );
	}

	/**
	 * Role definitions as stored: role => capability => granted.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$stored = self::unserialise( self::definitions_raw() );

		$roles = array();
		foreach ( is_array( $stored ) ? $stored : array() as $role => $definition ) {
			$caps                    = is_array( $definition ) && isset( $definition['capabilities'] ) && is_array( $definition['capabilities'] )
				? $definition['capabilities']
				: array();
			$roles[ (string) $role ] = $caps;
		}

		return $roles;
	}

	/**
	 * The stored role definitions, untouched, for hashing only.
	 */
	public static function definitions_raw(): ?string {
		$wpdb = Db::wpdb();

		return Db::value(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			array( $wpdb->get_blog_prefix() . 'user_roles' )
		);
	}

	/**
	 * Unprivileged roles that have been given more than the right to read.
	 *
	 * @param array<string, array<string, mixed>> $definitions
	 * @return array<int, string> Role names as safe tokens.
	 */
	public static function elevated_unprivileged( array $definitions ): array {
		$elevated = array();
		foreach ( self::unprivileged() as $role ) {
			$granted = array_keys( array_filter( isset( $definitions[ $role ] ) ? $definitions[ $role ] : array() ) );
			if ( array() !== array_diff( array_map( 'strval', $granted ), self::BASELINE_CAPABILITIES ) ) {
				$elevated[] = self::token( $role );
			}
		}

		sort( $elevated );

		return $elevated;
	}

	/**
	 * Split one user's stored capabilities into the roles held and the
	 * capabilities granted directly, outside any role.
	 *
	 * @param array<string, array<string, mixed>> $definitions
	 * @return array{roles: array<int, string>, direct: array<int, string>}|null Null when the row cannot be read.
	 */
	public static function held( ?string $stored, array $definitions ): ?array {
		$caps = self::unserialise( $stored );
		if ( ! is_array( $caps ) ) {
			return null;
		}

		$roles  = array();
		$direct = array();
		foreach ( $caps as $key => $granted ) {
			$key = (string) $key;
			if ( isset( $definitions[ $key ] ) ) {
				// WordPress treats a role key as held whatever its value.
				$roles[] = $key;
			} elseif ( $granted && ! in_array( $key, self::BASELINE_CAPABILITIES, true ) ) {
				$direct[] = $key;
			}
		}

		return array(
			'roles'  => $roles,
			'direct' => $direct,
		);
	}

	/**
	 * The exact stored value for a user holding only the given role, so the
	 * bulk of ordinary users can be left out in SQL.
	 */
	public static function sole_role_value( string $role ): string {
		return serialize( array( $role => true ) );
	}

	/**
	 * Network super admins on multisite, as user IDs.
	 *
	 * @return array<int, int>
	 */
	public static function super_admin_ids(): array {
		if ( ! is_multisite() ) {
			return array();
		}

		$wpdb = Db::wpdb();

		if ( isset( $GLOBALS['super_admins'] ) && is_array( $GLOBALS['super_admins'] ) ) {
			// wp-config.php can pin the list.
			$logins = $GLOBALS['super_admins'];
		} else {
			$logins = self::unserialise(
				Db::value(
					"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d",
					array( 'site_admins', (int) $wpdb->siteid )
				)
			);
		}

		$logins = array_values( array_filter( is_array( $logins ) ? $logins : array(), 'is_string' ) );
		if ( array() === $logins ) {
			return array();
		}

		$rows = Db::rows_in( "SELECT ID FROM {$wpdb->users} WHERE user_login IN ({in}) ORDER BY ID", $logins, '%s' );

		return array_map( 'intval', array_column( $rows, 'ID' ) );
	}

	/**
	 * A role or capability name that is safe to print. Names come from the
	 * database, so anything but a short plain slug is replaced by a fingerprint.
	 */
	public static function token( string $name ): string {
		if ( preg_match( '/^[a-z0-9_-]{1,40}\z/', $name ) ) {
			return $name;
		}

		return 'name-' . substr( hash( 'sha256', $name ), 0, 12 );
	}

	/**
	 * A stable fingerprint of a list of IDs or strings, so the agent can spot a
	 * change without the list.
	 *
	 * @param array<int, int|string> $values
	 */
	public static function fingerprint( array $values ): string {
		return hash( 'sha256', implode( ',', $values ) );
	}

	/**
	 * Unserialise a stored value without creating objects.
	 *
	 * @return mixed|null
	 */
	public static function unserialise( ?string $stored ) {
		if ( null === $stored || '' === $stored ) {
			return null;
		}

		$value = @unserialize( $stored, array( 'allowed_classes' => false ) ); // phpcs:ignore

		return false === $value ? null : $value;
	}
}
