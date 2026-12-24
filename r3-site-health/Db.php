<?php

namespace Reckless\SiteHealthWP;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The only way the built-in checks touch the database: prepared reads through
 * $wpdb, inside a read-only transaction that is always rolled back.
 */
final class Db {

	private const SAVEPOINT = 'r3_site_health';

	/**
	 * @return \wpdb
	 */
	public static function wpdb() {
		return $GLOBALS['wpdb'];
	}

	/**
	 * Run a callback inside a transaction that is always rolled back, read-only
	 * on MySQL and MariaDB, with every query that is not a read refused.
	 *
	 * @return mixed
	 */
	public static function read_only( callable $callback ) {
		$wpdb       = self::wpdb();
		$suppressed = $wpdb->suppress_errors( true );
		$mysql      = self::is_mysql();
		$nested     = $mysql && self::in_transaction();

		if ( $nested ) {
			// START TRANSACTION would commit the caller's open transaction, so
			// only mark a point to roll back to.
			$wpdb->query( 'SAVEPOINT ' . self::SAVEPOINT );
		} elseif ( ! $mysql || false === $wpdb->query( 'START TRANSACTION READ ONLY' ) ) {
			$wpdb->query( 'START TRANSACTION' );
		}

		$guard = array( self::class, 'guard' );
		add_filter( 'query', $guard, PHP_INT_MAX );

		try {
			return $callback();
		} finally {
			remove_filter( 'query', $guard, PHP_INT_MAX );
			$wpdb->query( $nested ? 'ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT : 'ROLLBACK' );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Filter on every $wpdb query while a check runs. This also covers storage
	 * engines and database drop-ins where a read-only transaction is not enforced.
	 *
	 * @param string $sql
	 * @return string
	 * @throws WriteBlocked
	 */
	public static function guard( $sql ) {
		$sql = (string) $sql;

		// Skip leading whitespace, brackets and comments to find the first keyword.
		$start = preg_replace( '~^(?:\s+|\(|/\*.*?\*/|(?:--|#)[^\n]*(?:\n|$))+~s', '', $sql );

		if ( ! preg_match( '/^(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', (string) $start )
			|| preg_match( '/\bINTO\s+(?:OUTFILE|DUMPFILE)\b|\bFOR\s+UPDATE\b/i', $sql ) ) {
			throw new WriteBlocked( 'Only read queries are allowed in a check.' );
		}

		return $sql;
	}

	/**
	 * @param array<int, int|string|float> $args
	 * @return array<int, array<string, string|null>>
	 * @throws QueryFailed
	 */
	public static function rows( string $sql, array $args = array() ): array {
		$wpdb = self::wpdb();
		$rows = $wpdb->get_results( self::prepare( $sql, $args ), ARRAY_A );

		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			throw new QueryFailed( 'A read query failed.' );
		}

		return $rows;
	}

	/**
	 * First column of every row.
	 *
	 * @param array<int, int|string|float> $args
	 * @return array<int, string|null>
	 * @throws QueryFailed
	 */
	public static function column( string $sql, array $args = array() ): array {
		$out = array();
		foreach ( self::rows( $sql, $args ) as $row ) {
			$out[] = reset( $row );
		}

		return $out;
	}

	/**
	 * First column of the first row, or null when there is no row.
	 *
	 * @param array<int, int|string|float> $args
	 * @return string|null
	 * @throws QueryFailed
	 */
	public static function value( string $sql, array $args = array() ) {
		$rows = self::rows( $sql, $args );
		if ( array() === $rows ) {
			return null;
		}

		$first = reset( $rows[0] );

		return null === $first ? null : (string) $first;
	}

	/**
	 * Run a prepared read once per chunk of a long list, for "IN (...)" lists.
	 * The SQL holds one {in} marker, replaced with the placeholders.
	 *
	 * @param array<int, int|string>       $list
	 * @param array<int, int|string|float> $before Arguments for placeholders before the marker.
	 * @return array<int, array<string, string|null>>
	 * @throws QueryFailed
	 */
	public static function rows_in( string $sql, array $list, string $format = '%d', array $before = array() ): array {
		$out = array();
		foreach ( array_chunk( array_values( $list ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), $format ) );
			foreach ( self::rows( str_replace( '{in}', $in, $sql ), array_merge( $before, $chunk ) ) as $row ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public static function table_exists( string $table ): bool {
		$wpdb = self::wpdb();

		return null !== self::value( 'SHOW TABLES LIKE %s', array( $wpdb->esc_like( $table ) ) );
	}

	/**
	 * The time as the UTC string WordPress stores in its *_gmt columns.
	 */
	public static function utc( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * @param array<int, int|string|float> $args
	 */
	private static function prepare( string $sql, array $args ): string {
		// prepare() complains when there is nothing to prepare.
		return array() === $args ? $sql : (string) self::wpdb()->prepare( $sql, $args );
	}

	private static function is_mysql(): bool {
		$wpdb = self::wpdb();

		return ! empty( $wpdb->is_mysql ) && isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli;
	}

	/**
	 * MariaDB says whether a transaction is open. MySQL has no cheap way to
	 * ask, so there the answer is no: the command runs in its own process
	 * before plugins load, where nothing else has opened one.
	 */
	private static function in_transaction(): bool {
		return '1' === (string) self::wpdb()->get_var( 'SELECT @@in_transaction' );
	}
}
