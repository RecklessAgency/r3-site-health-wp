<?php
/**
 * Misbehaving checks for the integration tests. Loaded by the test helper
 * only: WordPress does not load must-use plugin files from a subfolder.
 */

use Reckless\SiteHealthWP\Check;
use Reckless\SiteHealthWP\Result;

abstract class R3_Test_Check implements Check {

	public function description(): string {
		return 'Test check.';
	}
}

class R3_Test_Failing_Check extends R3_Test_Check {

	public function name(): string {
		return 'test-failing';
	}

	public function run( DateTimeImmutable $since ): Result {
		throw new RuntimeException( 'secret detail from the database: marmalade-sandwich' );
	}
}

/**
 * Tries to write through $wpdb: refused before it reaches the database.
 */
class R3_Test_Writing_Check extends R3_Test_Check {

	public function name(): string {
		return 'test-writing';
	}

	public function run( DateTimeImmutable $since ): Result {
		global $wpdb;

		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('r3_test_written_wpdb', '1', 'no')" );

		return new Result( 1 );
	}
}

/**
 * Tries to write past $wpdb: refused by the read-only transaction.
 */
class R3_Test_Raw_Writing_Check extends R3_Test_Check {

	public function name(): string {
		return 'test-raw-writing';
	}

	public function run( DateTimeImmutable $since ): Result {
		global $wpdb;

		$ok = false;
		try {
			$ok = mysqli_query( $wpdb->dbh, "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('r3_test_written_raw', '1', 'no')" );
		} catch ( mysqli_sql_exception $e ) {
			$ok = false;
		}

		return new Result( $ok ? 1 : 0, array(), array( 'errno' => mysqli_errno( $wpdb->dbh ) ) );
	}
}

class R3_Test_Noisy_Check extends R3_Test_Check {

	public function name(): string {
		return 'test-noisy';
	}

	public function run( DateTimeImmutable $since ): Result {
		echo 'noise on stdout';
		trigger_error( 'a notice from a check', E_USER_NOTICE );

		return new Result( 7, array( 1, 2, 3 ) );
	}
}

class R3_Test_Class_Name_Check extends R3_Test_Check {

	public function name(): string {
		return 'test-class-name';
	}

	public function run( DateTimeImmutable $since ): Result {
		return new Result( 0 );
	}
}
