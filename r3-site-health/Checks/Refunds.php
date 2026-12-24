<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\WooCommerce;

/**
 * WooCommerce refunds created in the window. The IDs are the refunded
 * orders, not the refunds.
 */
class Refunds implements Check {

	public function name(): string {
		return 'refunds';
	}

	public function description(): string {
		return 'WooCommerce refunds created in the window, their total value and the orders refunded.';
	}

	public function run( DateTimeImmutable $since ): Result {
		if ( ! WooCommerce::active() ) {
			return Result::skipped( WooCommerce::NOT_ACTIVE );
		}

		$wpdb    = Db::wpdb();
		$storage = WooCommerce::storage();

		if ( WooCommerce::HPOS === $storage ) {
			// A refund's total is stored as a negative amount.
			$rows = Db::rows(
				'SELECT parent_order_id AS order_id, ABS(total_amount) AS amount
				FROM ' . WooCommerce::orders_table() . '
				WHERE type = %s AND date_created_gmt >= %s
				ORDER BY id',
				array( 'shop_order_refund', Db::utc( $since ) )
			);
		} else {
			$rows = Db::rows(
				"SELECT p.post_parent AS order_id, m.meta_value AS amount
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = %s AND p.post_date_gmt >= %s
				ORDER BY p.ID",
				array( '_refund_amount', 'shop_order_refund', Db::utc( $since ) )
			);
		}

		$value  = 0.0;
		$orders = array();
		foreach ( $rows as $row ) {
			$value   += abs( (float) $row['amount'] );
			$orders[] = (int) $row['order_id'];
		}

		$orders = array_values( array_unique( $orders ) );
		sort( $orders );

		return new Result(
			count( $rows ),
			$orders,
			array(
				'refunds_value'   => round( $value, 2 ),
				'orders_refunded' => count( $orders ),
				'storage'         => $storage,
			)
		);
	}
}
