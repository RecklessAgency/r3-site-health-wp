<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\Roles;

/**
 * Fingerprints of the settings an attacker changes to keep or widen access
 * (snapshot). Values are hashed, never printed, apart from the two below.
 */
class OptionsIntegrity implements Check {

	private const OPTIONS = array(
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'default_role',
		'active_plugins',
		'template',
		'stylesheet',
	);

	public function name(): string {
		return 'options-integrity';
	}

	public function description(): string {
		return 'Fingerprints of security-relevant settings, plus open registration and the default role (snapshot).';
	}

	public function run( DateTimeImmutable $since ): Result {
		$wpdb = Db::wpdb();

		// Read from the table, not get_option(): an object cache can be stale and filters can lie.
		$rows = Db::rows_in(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({in})",
			self::OPTIONS,
			'%s'
		);

		$values = array();
		foreach ( $rows as $row ) {
			$values[ (string) $row['option_name'] ] = (string) $row['option_value'];
		}

		$hashes = array();
		foreach ( self::OPTIONS as $option ) {
			$hashes[ $option ] = isset( $values[ $option ] ) ? hash( 'sha256', $values[ $option ] ) : null;
		}

		$default_role = isset( $values['default_role'] ) ? $values['default_role'] : '';

		$meta = array(
			'hashes'                  => $hashes,
			// One fingerprint over all of them.
			'hash'                    => hash( 'sha256', (string) wp_json_encode( $hashes ) ),
			// Not sensitive, and they matter: open registration with a default
			// role of administrator is a known attack.
			'users_can_register'      => isset( $values['users_can_register'] ) && '1' === $values['users_can_register'],
			'default_role'            => '' === $default_role ? null : Roles::token( $default_role ),
			'default_role_privileged' => '' !== $default_role && ! in_array( $default_role, Roles::unprivileged(), true ),
		);

		if ( is_multisite() ) {
			// On multisite the network setting decides who can register.
			$registration = Db::value(
				"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d",
				array( 'registration', (int) $wpdb->siteid )
			);

			$meta['network_registration'] = null === $registration ? null : Roles::token( $registration );
		}

		return new Result( count( $values ), array(), $meta, true );
	}
}
