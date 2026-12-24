<?php

namespace Reckless\SiteHealthWP;

/**
 * WooCommerce facts read from the database. The command runs before plugins
 * load, so none of WooCommerce's own code is used.
 */
final class WooCommerce {

	public const HPOS  = 'hpos';
	public const POSTS = 'posts';

	public const NOT_ACTIVE = 'woocommerce not active';

	/** @var array<string, string|null> */
	private static $options = array();

	public static function active(): bool {
		if ( class_exists( 'WooCommerce', false ) ) {
			return true;
		}

		$wpdb    = Db::wpdb();
		$plugins = Roles::unserialise( self::option( 'active_plugins' ) );
		$plugins = is_array( $plugins ) ? array_values( $plugins ) : array();

		if ( is_multisite() ) {
			$network = Roles::unserialise(
				Db::value(
					"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d",
					array( 'active_sitewide_plugins', (int) $wpdb->siteid )
				)
			);
			$plugins = array_merge( $plugins, is_array( $network ) ? array_keys( $network ) : array() );
		}

		foreach ( $plugins as $plugin ) {
			if ( is_string( $plugin ) && preg_match( '~(?:^|/)woocommerce\.php\z~', $plugin ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Which order storage is authoritative: the custom order tables (HPOS) or
	 * posts and postmeta.
	 *
	 * @throws QueryFailed When HPOS is switched on but its table is missing.
	 */
	public static function storage(): string {
		if ( 'yes' !== self::option( 'woocommerce_custom_orders_table_enabled' ) ) {
			return self::POSTS;
		}

		if ( ! Db::table_exists( self::orders_table() ) ) {
			throw new QueryFailed( 'HPOS is enabled but its orders table is missing.' );
		}

		return self::HPOS;
	}

	public static function orders_table(): string {
		return Db::wpdb()->prefix . 'wc_orders';
	}

	public static function operational_table(): string {
		return Db::wpdb()->prefix . 'wc_order_operational_data';
	}

	public static function items_table(): string {
		return Db::wpdb()->prefix . 'woocommerce_order_items';
	}

	/**
	 * Order statuses as stored, with the wc- prefix.
	 *
	 * @param array<int, string> $statuses
	 * @return array<int, string>
	 */
	public static function stored_statuses( array $statuses ): array {
		$stored = array();
		foreach ( $statuses as $status ) {
			if ( is_string( $status ) && '' !== $status ) {
				$stored[] = 0 === strncmp( $status, 'wc-', 3 ) ? $status : 'wc-' . $status;
			}
		}

		return array_values( array_unique( $stored ) );
	}

	/**
	 * Of the given orders, those with a coupon line.
	 *
	 * @param array<int, int> $order_ids
	 * @return array<int, int>
	 */
	public static function orders_with_coupon( array $order_ids ): array {
		$rows = Db::rows_in(
			'SELECT DISTINCT order_id FROM ' . self::items_table() . ' WHERE order_item_type = %s AND order_id IN ({in})',
			$order_ids,
			'%d',
			array( 'coupon' )
		);

		return array_map( 'intval', array_column( $rows, 'order_id' ) );
	}

	private static function option( string $name ): ?string {
		if ( ! array_key_exists( $name, self::$options ) ) {
			$wpdb                   = Db::wpdb();
			self::$options[ $name ] = Db::value(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				array( $name )
			);
		}

		return self::$options[ $name ];
	}
}
