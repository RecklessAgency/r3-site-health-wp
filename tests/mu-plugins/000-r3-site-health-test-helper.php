<?php
/**
 * Plugin Name: R3 Site Health test helper
 * Description: Test only. Lets the integration tests change settings and add misbehaving checks through environment variables.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

if ( getenv( 'R3_TEST_AFTER_LOAD' ) ) {
	define( 'R3_SITE_HEALTH_AFTER_LOAD', true );
}

if ( getenv( 'R3_TEST_MAX_IDS' ) ) {
	add_filter(
		'r3_site_health_max_ids',
		static function () {
			return (int) getenv( 'R3_TEST_MAX_IDS' );
		}
	);
}

if ( getenv( 'R3_TEST_CHECKS' ) ) {
	add_filter(
		'r3_site_health_checks',
		static function ( $checks ) {
			require_once __DIR__ . '/r3-site-health-test/checks.php';

			$checks[] = new R3_Test_Failing_Check();
			$checks[] = new R3_Test_Writing_Check();
			$checks[] = new R3_Test_Raw_Writing_Check();
			$checks[] = new R3_Test_Noisy_Check();
			$checks[] = 'R3_Test_Class_Name_Check';
			$checks[] = 'not a check';

			return $checks;
		}
	);
}
