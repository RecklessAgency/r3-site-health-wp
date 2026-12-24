<?php
/**
 * Run with `wp eval-file`. Opens a transaction, writes a row, runs the report
 * inside it, then rolls back. Had the report started its own transaction, the
 * database would have committed the row first.
 */

global $wpdb;

$visible = static function () use ( $wpdb ) {
	return '1' === (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'r3_test_nested'" );
};

$wpdb->query( 'START TRANSACTION' );
$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('r3_test_nested', '1', 'no')" );

list( $payload ) = Reckless\SiteHealthWP\Report::build( array( 'accounts-created', 'options-integrity' ), '24h', false );

$after_report = $visible();
$wpdb->query( 'ROLLBACK' );

echo wp_json_encode(
	array(
		'report_ran'             => isset( $payload['checks']['accounts-created']['count'] ),
		'visible_after_report'   => $after_report,
		'visible_after_rollback' => $visible(),
	)
);
