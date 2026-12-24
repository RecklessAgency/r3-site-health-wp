<?php
/**
 * Plugin Name: R3 Site Health
 * Description: Read-only site report for the R3 server agent: <code>wp r3 health</code>. Counts and IDs only. Loads under WP-CLI only.
 * Version: 0.1.0
 * Author: R3
 * Requires PHP: 7.4
 * License: Proprietary
 */

// Nothing is loaded on web, cron or REST requests.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

if ( defined( 'R3_SITE_HEALTH_VERSION' ) ) {
	return;
}

define( 'R3_SITE_HEALTH_VERSION', '0.1.0' );
define( 'R3_SITE_HEALTH_PACKAGE', 'reckless/r3-site-health-wp' );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Reckless\\SiteHealthWP\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$file = __DIR__ . '/r3-site-health/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

Reckless\SiteHealthWP\Command::register();
