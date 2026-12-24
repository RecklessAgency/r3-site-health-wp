<?php

namespace Reckless\SiteHealthWP\Checks;

use DateTimeImmutable;
use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Db;
use Reckless\SiteHealthWP\Result;
use Reckless\SiteHealthWP\WooCommerce;

/**
 * Coupons used on WooCommerce orders placed in the window. Coupon codes are
 * text a visitor types, so they are only ever used to look up the coupon's ID.
 */
class CouponRedemptions implements Check {

	// Baskets and discarded orders are not redemptions.
	private const IGNORED_STATUSES = array( 'trash', 'auto-draft', 'draft', 'wc-checkout-draft' );

	public function name(): string {
		return 'coupon-redemptions';
	}

	public function description(): string {
		return 'Coupon uses on WooCommerce orders placed in the window, and the most used coupon by ID.';
	}

	public function run( DateTimeImmutable $since ): Result {
		if ( ! WooCommerce::active() ) {
			return Result::skipped( WooCommerce::NOT_ACTIVE );
		}

		$wpdb    = Db::wpdb();
		$storage = WooCommerce::storage();
		$items   = WooCommerce::items_table();
		$ignored = implode( ',', array_fill( 0, count( self::IGNORED_STATUSES ), '%s' ) );

		if ( WooCommerce::HPOS === $storage ) {
			$rows = Db::rows(
				"SELECT i.order_id, i.order_item_name AS code
				FROM {$items} i
				JOIN " . WooCommerce::orders_table() . " o ON o.id = i.order_id
				WHERE i.order_item_type = %s AND o.type = %s AND o.date_created_gmt >= %s AND o.status NOT IN ({$ignored})
				ORDER BY i.order_id, i.order_item_id",
				array_merge( array( 'coupon', 'shop_order', Db::utc( $since ) ), self::IGNORED_STATUSES )
			);
		} else {
			$rows = Db::rows(
				"SELECT i.order_id, i.order_item_name AS code
				FROM {$items} i
				JOIN {$wpdb->posts} o ON o.ID = i.order_id
				WHERE i.order_item_type = %s AND o.post_type = %s AND o.post_date_gmt >= %s AND o.post_status NOT IN ({$ignored})
				ORDER BY i.order_id, i.order_item_id",
				array_merge( array( 'coupon', 'shop_order', Db::utc( $since ) ), self::IGNORED_STATUSES )
			);
		}

		$orders   = array();
		$per_code = array();
		foreach ( $rows as $row ) {
			$orders[] = (int) $row['order_id'];
			$code     = strtolower( (string) $row['code'] );

			$per_code[ $code ] = ( isset( $per_code[ $code ] ) ? $per_code[ $code ] : 0 ) + 1;
		}

		$orders = array_values( array_unique( $orders ) );

		// Most used first; ties broken by the code so the answer is stable.
		uksort(
			$per_code,
			static function ( $a, $b ) use ( $per_code ) {
				return $per_code[ $b ] <=> $per_code[ $a ] ?: strcmp( (string) $a, (string) $b );
			}
		);

		$top = array() === $per_code ? null : (string) array_keys( $per_code )[0];

		return new Result(
			count( $rows ),
			$orders,
			array(
				'distinct_coupons' => count( $per_code ),
				'top_coupon_id'    => null === $top ? null : $this->coupon_id( $top ),
				'top_coupon_count' => null === $top ? 0 : $per_code[ $top ],
				'storage'          => $storage,
			)
		);
	}

	/**
	 * The coupon's post ID, or a fingerprint of the code when the coupon no
	 * longer exists. Never the code.
	 *
	 * @return int|string
	 */
	private function coupon_id( string $code ) {
		$wpdb = Db::wpdb();

		$id = Db::value(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s ORDER BY (post_status = %s) DESC, ID DESC LIMIT 1",
			array( 'shop_coupon', $code, 'publish' )
		);

		return null === $id ? 'sha256:' . substr( hash( 'sha256', $code ), 0, 12 ) : (int) $id;
	}
}
