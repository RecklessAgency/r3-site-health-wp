<?php
/**
 * Seeds users for the integration tests. Run with `wp eval-file`. Prints the
 * IDs and times the assertions need as JSON.
 *
 * Every name, login, email and label here is distinctive on purpose: the
 * tests assert that none of them ever appears in the report.
 */

global $wpdb;

$now = time();

// Three accounts in one clock hour at least two hours ago, so the busiest hour is known.
$busy_hour  = (int) floor( ( $now - 2 * HOUR_IN_SECONDS ) / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS;
$other_hour = (int) floor( ( $now - 5 * HOUR_IN_SECONDS ) / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS;

$make = static function ( string $key, string $role, int $registered ) {
	$id = wp_insert_user(
		array(
			'user_login'      => 'zebedee-quixotic-' . $key,
			'user_email'      => 'zq-distinct-' . $key . '@example.test',
			'user_pass'       => wp_generate_password( 24 ),
			'display_name'    => 'Zebedee Quixotic ' . $key,
			'first_name'      => 'Zebedee',
			'last_name'       => 'Quixotic',
			'role'            => $role,
			'user_registered' => gmdate( 'Y-m-d H:i:s', $registered ),
		)
	);

	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, 'seed failed: ' . $id->get_error_message() . "\n" );
		exit( 1 );
	}

	return (int) $id;
};

// The install's own administrator registered just now: move it out of every window.
$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) ), array( 'ID' => 1 ) );

$ids = array(
	'owner'       => 1,
	'old'         => $make( 'old', 'subscriber', $now - 10 * DAY_IN_SECONDS ),
	'editor'      => $make( 'editor', 'editor', $now - 10 * DAY_IN_SECONDS ),
	'direct'      => $make( 'direct', 'subscriber', $now - 10 * DAY_IN_SECONDS ),
	'shopmanager' => $make( 'shopmanager', 'shop_manager', $now - 10 * HOUR_IN_SECONDS ),
	'other_hour'  => $make( 'other', 'customer', $other_hour + 600 ),
	'busy_1'      => $make( 'busy1', 'subscriber', $busy_hour + 300 ),
	'busy_2'      => $make( 'busy2', 'subscriber', $busy_hour + 1200 ),
	'busy_3'      => $make( 'busy3', 'customer', $busy_hour + 1800 ),
	'admin'       => $make( 'admin', 'administrator', $now - 30 * MINUTE_IN_SECONDS ),
);

// A capability granted directly, outside any role.
( new WP_User( $ids['direct'] ) )->add_cap( 'manage_options' );

// Application passwords: two for the new administrator, one for the editor.
foreach ( array( $ids['admin'], $ids['admin'], $ids['editor'] ) as $n => $user_id ) {
	$created = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'Zanzibar Distinct App ' . $n ) );
	if ( is_wp_error( $created ) ) {
		fwrite( STDERR, 'seed failed: ' . $created->get_error_message() . "\n" );
		exit( 1 );
	}
}

echo wp_json_encode(
	array(
		'ids'       => $ids,
		'busy_hour' => gmdate( 'Y-m-d H:00', $busy_hour ),
		// When the newest account, the administrator, was registered.
		'newest'    => $now - 30 * MINUTE_IN_SECONDS,
	)
);
