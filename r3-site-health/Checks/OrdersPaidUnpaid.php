<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\WooCommerce;

/**
 * WooCommerce orders that reached a paid status in the window with nothing
 * to show a payment: a total of zero or less, no payment method, or no
 * transaction ID from a gateway that normally records one.
 *
 * Fully discounted orders are legitimate zero orders, so the number of
 * flagged orders with a coupon is reported alongside for the agent to weigh.
 */
class OrdersPaidUnpaid implements Check {

	public function name(): string {
		return 'orders-paid-unpaid';
	}

	public function description(): string {
		return 'WooCommerce orders that reached processing or completed in the window at zero, or with no payment method or transaction ID.';
	}

	public function run( DateTimeImmutable $since ): Result {
		if ( ! WooCommerce::active() ) {
			return Result::skipped( WooCommerce::NOT_ACTIVE );
		}

		$storage  = WooCommerce::storage();
		$statuses = WooCommerce::stored_statuses(
			(array) apply_filters( 'r3_site_health_paid_statuses', array( 'processing', 'completed' ) )
		);
		// Gateways that take payment outside the site and record no transaction ID.
		$offline = array_map(
			'strval',
			(array) apply_filters( 'r3_site_health_offline_gateways', array( 'bacs', 'cheque', 'cod' ) )
		);

		$orders = array() === $statuses
			? array()
			: ( WooCommerce::HPOS === $storage ? $this->from_hpos( $since, $statuses ) : $this->from_posts( $since, $statuses ) );

		$from              = $since->getTimestamp();
		$in_window         = 0;
		$zero_total        = 0;
		$no_payment        = 0;
		$no_payment_method = 0;
		$no_transaction_id = 0;
		$flagged           = array();

		foreach ( $orders as $order ) {
			// Reached a paid status in the window: paid or completed in it, or
			// in a paid status with no paid date at all and changed in it.
			$reached = ( null !== $order['paid'] && $order['paid'] >= $from )
				|| ( null !== $order['completed'] && $order['completed'] >= $from )
				|| null === $order['paid'];
			if ( ! $reached ) {
				continue;
			}

			++$in_window;

			$is_zero    = $order['total'] <= 0;
			$no_method  = ! $is_zero && '' === $order['method'];
			$no_txn     = ! $is_zero && ! $no_method && '' === $order['transaction'] && ! in_array( $order['method'], $offline, true );

			if ( ! ( $is_zero || $no_method || $no_txn ) ) {
				continue;
			}

			$flagged[]          = $order['id'];
			$zero_total        += (int) $is_zero;
			$no_payment        += (int) ( $no_method || $no_txn );
			$no_payment_method += (int) $no_method;
			$no_transaction_id += (int) $no_txn;
		}

		return new Result(
			count( $flagged ),
			$flagged,
			array(
				'orders_paid_in_window' => $in_window,
				'zero_total'            => $zero_total,
				'no_payment'            => $no_payment,
				// WooCommerce keeps no record of the amount a gateway captured,
				// so an underpaid order cannot be told from a paid one.
				'underpaid'             => null,
				'flagged_with_coupon'   => count( WooCommerce::orders_with_coupon( $flagged ) ),
				'no_payment_method'     => $no_payment_method,
				'no_transaction_id'     => $no_transaction_id,
				'storage'               => $storage,
			)
		);
	}

	/**
	 * Orders in a paid status changed in the window. An order's modified time
	 * moves whenever it is paid or completed, and the column is indexed.
	 *
	 * @param array<int, string> $statuses
	 * @return array<int, array{id: int, total: float, method: string, transaction: string, paid: int|null, completed: int|null}>
	 */
	private function from_hpos( DateTimeImmutable $since, array $statuses ): array {
		$orders      = WooCommerce::orders_table();
		$operational = WooCommerce::operational_table();

		$rows = Db::rows_in(
			"SELECT o.id, o.total_amount, o.payment_method, o.transaction_id, d.date_paid_gmt, d.date_completed_gmt
			FROM {$orders} o
			LEFT JOIN {$operational} d ON d.order_id = o.id
			WHERE o.type = %s AND o.date_updated_gmt >= %s AND o.status IN ({in})
			ORDER BY o.id",
			$statuses,
			'%s',
			array( 'shop_order', Db::utc( $since ) )
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'total'       => (float) $row['total_amount'],
				'method'      => (string) $row['payment_method'],
				'transaction' => (string) $row['transaction_id'],
				'paid'        => $this->utc_timestamp( $row['date_paid_gmt'] ),
				'completed'   => $this->utc_timestamp( $row['date_completed_gmt'] ),
			);
		}

		return $out;
	}

	/**
	 * @param array<int, string> $statuses
	 * @return array<int, array{id: int, total: float, method: string, transaction: string, paid: int|null, completed: int|null}>
	 */
	private function from_posts( DateTimeImmutable $since, array $statuses ): array {
		$wpdb = Db::wpdb();

		$ids = Db::rows_in(
			"SELECT ID FROM {$wpdb->posts}
			WHERE post_type = %s AND post_modified_gmt >= %s AND post_status IN ({in})
			ORDER BY ID",
			$statuses,
			'%s',
			array( 'shop_order', Db::utc( $since ) )
		);
		$ids = array_map( 'intval', array_column( $ids, 'ID' ) );

		$meta = array();
		$rows = Db::rows_in(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
			WHERE meta_key IN (%s, %s, %s, %s, %s) AND post_id IN ({in})",
			$ids,
			'%d',
			array( '_order_total', '_payment_method', '_transaction_id', '_date_paid', '_date_completed' )
		);
		foreach ( $rows as $row ) {
			$meta[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}

		$out = array();
		foreach ( $ids as $id ) {
			$m     = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
			$out[] = array(
				'id'          => $id,
				'total'       => isset( $m['_order_total'] ) ? (float) $m['_order_total'] : 0.0,
				'method'      => isset( $m['_payment_method'] ) ? $m['_payment_method'] : '',
				'transaction' => isset( $m['_transaction_id'] ) ? $m['_transaction_id'] : '',
				// Stored as Unix timestamps.
				'paid'        => isset( $m['_date_paid'] ) && is_numeric( $m['_date_paid'] ) ? (int) $m['_date_paid'] : null,
				'completed'   => isset( $m['_date_completed'] ) && is_numeric( $m['_date_completed'] ) ? (int) $m['_date_completed'] : null,
			);
		}

		return $out;
	}

	private function utc_timestamp( ?string $datetime ): ?int {
		if ( null === $datetime || '' === $datetime || 0 === strncmp( $datetime, '0000', 4 ) ) {
			return null;
		}

		$time = strtotime( $datetime . ' UTC' );

		return false === $time ? null : $time;
	}
}
