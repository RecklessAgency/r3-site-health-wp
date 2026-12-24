<?php
/**
 * Seeds WooCommerce orders, refunds and coupons into whichever order storage
 * is active. Run with `wp eval-file <file> <label>`. Prints the IDs as JSON.
 */

use Automattic\WooCommerce\Utilities\OrderUtil;

global $wpdb;

$label = isset( $args[0] ) ? (string) $args[0] : 'x';
$hpos  = OrderUtil::custom_orders_table_usage_is_enabled();
$now   = time();

$coupon = static function ( string $code ) {
	$c = new WC_Coupon();
	$c->set_code( $code );
	$c->set_discount_type( 'percent' );
	$c->set_amount( 100 );
	$c->save();

	return (int) $c->get_id();
};

$order = static function ( array $o ) {
	$order = wc_create_order();
	$order->set_billing_first_name( 'Zebedee' );
	$order->set_billing_last_name( 'Quixotic' );
	$order->set_billing_email( 'zq-distinct-order@example.test' );
	$order->set_billing_address_1( '742 Evergreen Distinct Terrace' );
	$order->set_customer_note( 'Zanzibar distinct note' );
	$order->set_total( $o['total'] );

	if ( isset( $o['method'] ) ) {
		$order->set_payment_method( $o['method'] );
	}
	if ( isset( $o['transaction'] ) ) {
		$order->set_transaction_id( $o['transaction'] );
	}
	if ( isset( $o['coupon'] ) ) {
		$item = new WC_Order_Item_Coupon();
		$item->set_code( $o['coupon'] );
		$item->set_discount( 10 );
		$order->add_item( $item );
	}
	if ( isset( $o['paid'] ) ) {
		$order->set_date_paid( $o['paid'] );
	}

	$order->set_status( $o['status'] );
	$order->save();

	return (int) $order->get_id();
};

$codes = array(
	'first'  => 'zanzibar-secret-' . $label,
	'second' => 'evergreen-secret-' . $label,
);

$coupons = array(
	'first'  => $coupon( $codes['first'] ),
	'second' => $coupon( $codes['second'] ),
);

$ids = array(
	// Flagged: nothing to pay.
	'zero'               => $order( array( 'total' => 0, 'status' => 'processing' ) ),
	'zero_coupon'        => $order( array( 'total' => 0, 'status' => 'completed', 'coupon' => $codes['first'] ) ),
	// Fine: card payment with a transaction ID.
	'paid_card'          => $order( array( 'total' => 25, 'status' => 'completed', 'method' => 'stripe', 'transaction' => 'ch_zanzibar_distinct', 'coupon' => $codes['first'] ) ),
	// Flagged: no payment method at all.
	'no_method'          => $order( array( 'total' => 30, 'status' => 'processing' ) ),
	// Flagged: a card gateway with no transaction ID.
	'no_transaction'     => $order( array( 'total' => 40, 'status' => 'processing', 'method' => 'stripe' ) ),
	// Fine: bank transfer never records a transaction ID.
	'bank_transfer'      => $order( array( 'total' => 50, 'status' => 'processing', 'method' => 'bacs', 'coupon' => $codes['second'] ) ),
	// Not counted: never reached a paid status.
	'pending'            => $order( array( 'total' => 60, 'status' => 'pending', 'method' => 'stripe' ) ),
	// Not counted: paid ten days ago, only edited in the window.
	'paid_long_ago'      => $order( array( 'total' => 0, 'status' => 'processing', 'paid' => $now - 10 * DAY_IN_SECONDS ) ),
	// Flagged: moved to a paid status behind WooCommerce's back, so no paid date.
	'flipped'            => $order( array( 'total' => 20, 'status' => 'pending', 'method' => 'stripe' ) ),
	// Not a redemption: a basket that never became an order.
	'basket'             => $order( array( 'total' => 5, 'status' => 'checkout-draft', 'coupon' => $codes['first'] ) ),
);

if ( $hpos ) {
	$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'status' => 'wc-processing' ), array( 'id' => $ids['flipped'] ) );
} else {
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'wc-processing' ), array( 'ID' => $ids['flipped'] ) );
}

foreach ( array( array( 'paid_card', 5 ), array( 'paid_card', 2.5 ), array( 'bank_transfer', 10 ) ) as $refund ) {
	$created = wc_create_refund(
		array(
			'order_id' => $ids[ $refund[0] ],
			'amount'   => $refund[1],
			'reason'   => 'Zanzibar distinct reason',
		)
	);
	if ( is_wp_error( $created ) ) {
		fwrite( STDERR, 'seed failed: ' . $created->get_error_message() . "\n" );
		exit( 1 );
	}
}

echo wp_json_encode(
	array(
		'hpos'    => $hpos,
		'ids'     => $ids,
		'coupons' => $coupons,
	)
);
