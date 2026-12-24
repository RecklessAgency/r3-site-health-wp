<?php

namespace Reckless\SiteHealthWP;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Builds the JSON the command prints. Kept apart from WP-CLI so the same
 * code runs whether the command starts early or after WordPress has loaded.
 */
final class Report {

	public const SCHEMA = 1;

	public const EXIT_OK      = 0;
	public const EXIT_INVALID = 2;

	// Shortest and longest window the agent may ask for.
	private const MIN_WINDOW_MINUTES = 5;
	private const MAX_WINDOW_DAYS    = 7;

	private const DEFAULT_MAX_IDS = 200;

	private const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}\z/';

	/** @var DateTimeImmutable|null */
	private static $now;

	/**
	 * @param array<int, string> $wanted Check names; every check when empty.
	 * @return array{0: array<string, mixed>, 1: int, 2: string} Payload, exit code and a line for stderr.
	 */
	public static function build( array $wanted, string $since_option, bool $list ): array {
		$checks = self::checks();

		if ( $list ) {
			$descriptions = array();
			foreach ( $checks as $name => $check ) {
				$descriptions[ $name ] = self::describe( $check );
			}

			return array( self::envelope( array( 'checks' => $descriptions ) ), self::EXIT_OK, '' );
		}

		$since = self::parse_since( $since_option );
		if ( null === $since ) {
			return self::invalid( 'invalid --since' );
		}

		$unknown = array_values( array_diff( $wanted, array_keys( $checks ) ) );
		if ( array() !== $unknown ) {
			$names = array_map(
				static function ( $name ) {
					return substr( (string) $name, 0, 64 );
				},
				$unknown
			);

			return self::invalid( 'unknown check', array( 'unknown' => $names ) );
		}

		$run     = array() === $wanted ? $checks : array_intersect_key( $checks, array_flip( $wanted ) );
		$max_ids = self::max_ids();
		$results = array();

		foreach ( $run as $name => $check ) {
			$results[ $name ] = self::run_one( $check, $since, $max_ids );
		}

		return array(
			self::envelope(
				array(
					'since'  => $since->format( DATE_ATOM ),
					'checks' => $results,
				)
			),
			self::EXIT_OK,
			'',
		);
	}

	/**
	 * A refused request: the message goes in the JSON and on stderr, exit code 2.
	 *
	 * @param array<string, mixed> $extra
	 * @return array{0: array<string, mixed>, 1: int, 2: string}
	 */
	public static function invalid( string $message, array $extra = array() ): array {
		return array( self::envelope( array( 'error' => $message ) + $extra ), self::EXIT_INVALID, $message );
	}

	/**
	 * Most IDs any one check returns. The count is always exact.
	 */
	public static function max_ids(): int {
		$max = (int) apply_filters( 'r3_site_health_max_ids', self::DEFAULT_MAX_IDS );

		return max( 1, min( 1000, $max ) );
	}

	/**
	 * Window as minutes, hours or days (30m, 2h, 7d), between 5 minutes and 7 days.
	 */
	public static function parse_since( string $value ): ?DateTimeImmutable {
		// \z, not $: a trailing newline must not pass.
		if ( ! preg_match( '/^(\d{1,4})(m|h|d)\z/', $value, $m ) ) {
			return null;
		}

		$units   = array(
			'm' => 1,
			'h' => 60,
			'd' => 1440,
		);
		$minutes = (int) $m[1] * $units[ $m[2] ];

		if ( $minutes < self::MIN_WINDOW_MINUTES || $minutes > self::MAX_WINDOW_DAYS * 1440 ) {
			return null;
		}

		return self::now()->modify( '-' . $minutes . ' minutes' );
	}

	/**
	 * The built-in checks plus any a project adds through the filter.
	 *
	 * @return array<string, Check>
	 */
	public static function checks(): array {
		$registered = apply_filters(
			'r3_site_health_checks',
			array(
				new Checks\AccountsCreated(),
				new Checks\PrivilegedRoles(),
				new Checks\AdminCreated(),
				new Checks\ApplicationPasswords(),
				new Checks\OrdersPaidUnpaid(),
				new Checks\Refunds(),
				new Checks\CouponRedemptions(),
				new Checks\OptionsIntegrity(),
			)
		);

		$checks = array();
		foreach ( is_array( $registered ) ? $registered : array() as $check ) {
			try {
				if ( is_string( $check ) && class_exists( $check ) ) {
					$check = new $check();
				}
				if ( ! $check instanceof Check ) {
					continue;
				}
				$name = $check->name();
			} catch ( Throwable $e ) {
				continue;
			}

			if ( preg_match( self::NAME_PATTERN, $name ) ) {
				$checks[ $name ] = $check;
			}
		}

		return $checks;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function run_one( Check $check, DateTimeImmutable $since, int $max_ids ): array {
		return Db::read_only(
			static function () use ( $check, $since, $max_ids ) {
				// A check must not print: stdout carries the JSON and nothing else.
				ob_start();
				try {
					return $check->run( $since )->to_array( $max_ids );
				} catch ( Throwable $e ) {
					// Class name only: exception messages can echo data.
					return array( 'error' => self::class_basename( $e ) );
				} finally {
					ob_end_clean();
				}
			}
		);
	}

	private static function describe( Check $check ): string {
		try {
			return $check->description();
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private static function envelope( array $payload ): array {
		return array(
			'schema'       => self::SCHEMA,
			'package'      => array(
				'name'    => R3_SITE_HEALTH_PACKAGE,
				'version' => R3_SITE_HEALTH_VERSION,
			),
			'generated_at' => self::now()->format( DATE_ATOM ),
		) + $payload;
	}

	/**
	 * One clock reading per run, so generated_at less since is exactly the window.
	 */
	private static function now(): DateTimeImmutable {
		if ( null === self::$now ) {
			self::$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		}

		return self::$now;
	}

	private static function class_basename( Throwable $e ): string {
		$class = get_class( $e );
		$pos   = strrpos( $class, '\\' );
		$base  = false === $pos ? $class : substr( $class, $pos + 1 );

		// Anonymous classes carry a file path in their name.
		return preg_match( '/^[A-Za-z_][A-Za-z0-9_]{0,99}$/', $base ) ? $base : 'Throwable';
	}
}
