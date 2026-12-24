<?php

namespace Reckless\SiteHealthWP;

use WP_CLI;

/**
 * Read-only site report for the R3 server agent.
 */
final class Command {

	private const OPTIONS = array( 'check', 'since', 'list' );

	/**
	 * Register `wp r3 health`, and when that is the command being run, run it
	 * as soon as must-use plugins have loaded.
	 *
	 * Running that early means no plugin or theme code runs at all, so nothing
	 * can write to the database on the way (a plugin's upgrade routine, a
	 * scheduled task check), and a broken plugin cannot break the report. The
	 * cost is that project checks must be registered from a must-use plugin.
	 * Define R3_SITE_HEALTH_AFTER_LOAD as true to run after WordPress has fully
	 * loaded instead.
	 */
	public static function register(): void {
		WP_CLI::add_command( 'r3', self::class );

		if ( defined( 'R3_SITE_HEALTH_AFTER_LOAD' ) && R3_SITE_HEALTH_AFTER_LOAD ) {
			return;
		}

		$arguments = self::runner_value( 'arguments' );
		if ( ! is_array( $arguments ) || array_slice( $arguments, 0, 2 ) !== array( 'r3', 'health' ) ) {
			return;
		}

		add_action(
			'muplugins_loaded',
			static function () use ( $arguments ) {
				$assoc_args = self::runner_value( 'assoc_args' );
				self::execute( array_slice( $arguments, 2 ), is_array( $assoc_args ) ? $assoc_args : array() );
			},
			PHP_INT_MAX
		);
	}

	/**
	 * Read-only checks for the R3 server agent. Prints JSON: counts and IDs only.
	 *
	 * ## OPTIONS
	 *
	 * [--check=<name>]
	 * : Check to run. Repeat the option for more than one. Every check when omitted.
	 *
	 * [--since=<window>]
	 * : Window as minutes, hours or days, for example 30m, 2h, 7d. Between 5 minutes and 7 days.
	 * ---
	 * default: 24h
	 * ---
	 *
	 * [--list]
	 * : List the available checks.
	 *
	 * ## EXAMPLES
	 *
	 *     wp r3 health
	 *     wp r3 health --check=accounts-created --since=2h
	 *     wp r3 health --list
	 *
	 * @param array<int, string>         $args
	 * @param array<string, string|bool> $assoc_args
	 */
	public function health( $args, $assoc_args ): void {
		self::execute( (array) $args, (array) $assoc_args );
	}

	/**
	 * Print the report and exit.
	 *
	 * @param array<int, string>         $args       Positional arguments after "r3 health".
	 * @param array<string, string|bool> $assoc_args
	 */
	private static function execute( array $args, array $assoc_args ): void {
		if ( array() !== $args || array() !== array_diff( array_keys( $assoc_args ), self::OPTIONS ) ) {
			list( $payload, $exit, $stderr ) = Report::invalid( 'unknown option' );
			self::finish( $payload, $exit, $stderr );
		}

		$since = array_key_exists( 'since', $assoc_args ) ? $assoc_args['since'] : '24h';
		$list  = ! empty( $assoc_args['list'] );

		list( $payload, $exit, $stderr ) = Report::build(
			self::wanted_checks( $assoc_args ),
			is_string( $since ) ? $since : '',
			$list
		);

		self::finish( $payload, $exit, $stderr );
	}

	/**
	 * Every --check value. WP-CLI keeps only the last of a repeated option, so
	 * the values are read from the command line itself.
	 *
	 * @param array<string, string|bool> $assoc_args
	 * @return array<int, string>
	 */
	private static function wanted_checks( array $assoc_args ): array {
		if ( ! array_key_exists( 'check', $assoc_args ) ) {
			return array();
		}

		$wanted = array();
		$argv   = isset( $GLOBALS['argv'] ) && is_array( $GLOBALS['argv'] ) ? $GLOBALS['argv'] : array();
		foreach ( $argv as $arg ) {
			if ( is_string( $arg ) && 0 === strncmp( $arg, '--check=', 8 ) ) {
				$wanted[] = substr( $arg, 8 );
			}
		}

		if ( array() === $wanted ) {
			// A bare --check arrives as true: an empty name, which no check has.
			$wanted[] = is_string( $assoc_args['check'] ) ? $assoc_args['check'] : '';
		}

		return array_values( array_unique( $wanted ) );
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function finish( array $payload, int $exit, string $stderr ): void {
		fwrite( STDOUT, wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) . "\n" );

		if ( '' !== $stderr ) {
			fwrite( STDERR, $stderr . "\n" );
		}

		WP_CLI::halt( $exit );
	}

	/**
	 * @return mixed
	 */
	private static function runner_value( string $key ) {
		try {
			return WP_CLI::get_runner()->$key;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
