# R3 site health for WordPress

Read-only application checks that the R3 server agent runs on demand (DT-383). The agent never gets database access: it runs `wp r3 health`, which uses the site's own database connection, and reads the JSON it prints.

This is the WordPress version of [r3-site-health](https://github.com/RecklessAgency/r3-site-health) (Laravel and Statamic). The command options, the window rules, the exit codes and the JSON field names are the same.

It is a must-use plugin with no runtime dependencies, for PHP 7.4 and later. It loads only under WP-CLI, so it adds nothing to web, cron or REST requests.

## Install

### Bedrock

Add the repository to the project's `composer.json` while the package is not on Packagist, then require it:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/RecklessAgency/r3-site-health-wp" }]
```

```bash
composer require reckless/r3-site-health-wp
```

Composer installs it to `web/app/mu-plugins/r3-site-health-wp/`. WordPress does not load must-use plugins from subfolders by itself; Bedrock's autoloader (`web/app/mu-plugins/bedrock-autoloader.php`) does that, and it is part of every Bedrock project.

### Classic WordPress

Copy two paths from this repository into `wp-content/mu-plugins/` (create the folder if it is not there) and commit them to the project:

```
r3-site-health.php
r3-site-health/
```

```bash
mkdir -p wp-content/mu-plugins
cp r3-site-health.php wp-content/mu-plugins/
cp -R r3-site-health wp-content/mu-plugins/
```

There is nothing to activate and nothing to configure. Check it with `wp r3 health --list`.

## Use

```bash
wp r3 health                                  # every check, last 24 hours
wp r3 health --check=accounts-created --since=2h
wp r3 health --check=refunds --check=coupon-redemptions --since=7d
wp r3 health --list
```

`--since` takes minutes, hours or days (`30m`, `2h`, `7d`), between 5 minutes and 7 days. `--check` can be repeated.

Output is always one line of JSON on stdout and nothing else: counts, IDs and small numeric facts.

```json
{
  "schema": 1,
  "package": { "name": "reckless/r3-site-health-wp", "version": "0.1.0" },
  "generated_at": "2026-12-24T12:00:00+00:00",
  "since": "2026-12-23T12:00:00+00:00",
  "checks": {
    "accounts-created": {
      "count": 45,
      "snapshot": false,
      "ids": [101, 102],
      "ids_truncated": false,
      "meta": { "busiest_hour": "2026-12-24 09:00", "busiest_hour_count": 31, "network_wide": false }
    },
    "refunds": { "skipped": "woocommerce not active" },
    "a-broken-check": { "error": "RuntimeException" }
  }
}
```

- `count` is always exact. `ids` holds at most 200 IDs; `ids_truncated` says when there were more.
- `snapshot` is true when a check reports the current state and not changes in the window. The agent compares snapshots with the previous day's.
- A check that does not apply to the site returns `skipped` with a fixed reason.
- A check that throws returns `error` with the exception's class name only, and the other checks still run.

Exit code 0 on success. A bad window, an unknown check or an unknown option gives exit code 2, a JSON object with an `error` field on stdout and the same message on stderr (`invalid --since`, `unknown check`, `unknown option`).

## Built-in checks

| Check | What it reports |
|---|---|
| `accounts-created` | Users registered in the window and the busiest hour |
| `privileged-roles` | Snapshot of who holds any role or capability beyond subscriber and customer |
| `admin-created` | Accounts registered in the window that hold administrator or shop manager |
| `application-passwords` | Snapshot of users holding application passwords and how many there are |
| `orders-paid-unpaid` | WooCommerce orders that reached processing or completed in the window at zero, or with no payment method or transaction ID |
| `refunds` | WooCommerce refunds created in the window, their total value and the orders refunded |
| `coupon-redemptions` | Coupon uses on WooCommerce orders placed in the window and the most used coupon, by ID |
| `options-integrity` | Snapshot of fingerprints of security-relevant settings, plus open registration and the default role |

Times are UTC throughout.

### accounts-created

`ids` are user IDs, oldest first. `meta`: `busiest_hour` (`YYYY-MM-DD HH:00`, or null), `busiest_hour_count`, `network_wide` (true on multisite, where every site in the network shares one users table).

### privileged-roles (snapshot)

Every role that is not subscriber or customer counts as privileged. `count` is the number of role assignments plus the number of users holding a capability granted directly, outside any role. `ids` are the user IDs involved. `meta`:

- `counts` and `hashes`: per role, the number of holders and a sha256 over their sorted user IDs joined with commas, so a change shows without the list
- `administrator_ids` and `administrator_ids_truncated`
- `direct_capability_holders` and `direct_capabilities_hash`
- `role_definitions_hash`: changes when a role is added, removed or given different capabilities
- `unprivileged_roles_with_extra_capabilities`: subscriber or customer when that role has been given more than `read`, which would promote every holder at once without touching a user
- `unreadable_rows`: capability rows that could not be read
- `multisite`: on multisite the roles are those of the site the command runs for (`--url`), and network super admins appear as the role `network-super-admin`

Role names are printed only when they are short plain slugs; anything else appears as `name-` and a fingerprint.

### admin-created

`ids` are users registered in the window who hold administrator or shop manager (and new super admins on multisite). `meta`: `by_role`, `role_changes_detectable` (always false) and `role_changes_note`. WordPress keeps roles in a usermeta row with no timestamp, so an existing account promoted in the window is not seen here. The `privileged-roles` snapshot catches that.

### application-passwords (snapshot)

`count` and `ids`: users holding at least one application password. `meta`: `passwords` (how many in total), `created_in_window`, `hash` (changes when any password is added or removed), `unreadable_rows`.

### orders-paid-unpaid

Skipped when WooCommerce is not active. Looks at orders in a paid status (processing or completed) that were paid or completed in the window, or that have no paid date at all and were changed in the window. `ids` are the flagged order IDs. `meta`:

- `orders_paid_in_window`: how many orders were looked at
- `zero_total`: flagged for a total of zero or less
- `no_payment`: flagged, with a total above zero, for having no payment method, or no transaction ID where the gateway normally records one. `no_payment_method` and `no_transaction_id` split that figure
- `underpaid`: always null. WooCommerce keeps no record of the amount a gateway captured, so this cannot be determined
- `flagged_with_coupon`: flagged orders that used a coupon. A fully discounted order is a legitimate zero order
- `storage`: `hpos` or `posts`, whichever the site treats as authoritative

Bank transfer, cheque and cash on delivery (`bacs`, `cheque`, `cod`) never record a transaction ID and are not flagged for lacking one.

### refunds

Skipped when WooCommerce is not active. `count` is the number of refunds created in the window; `ids` are the refunded order IDs, not the refund IDs. `meta`: `refunds_value` (in the shop's currency amounts as stored, not converted), `orders_refunded`, `storage`.

### coupon-redemptions

Skipped when WooCommerce is not active. `count` is the number of coupon uses on orders placed in the window (baskets and binned orders left out); `ids` are the order IDs. `meta`: `distinct_coupons`, `top_coupon_id` (the coupon's post ID, or `sha256:` and a fingerprint when the coupon has since been deleted), `top_coupon_count`, `storage`. Coupon codes are never printed.

### options-integrity (snapshot)

`count` is the number of settings read. `meta`:

- `hashes`: sha256 of the stored value of `siteurl`, `home`, `admin_email`, `users_can_register`, `default_role`, `active_plugins`, `template` and `stylesheet` (null when the option does not exist). The values themselves are never printed
- `hash`: one fingerprint over all of them
- `users_can_register` (true or false), `default_role` and `default_role_privileged`: printed in plain because they are not sensitive and they matter. Open registration with a default role of administrator is a known attack
- `network_registration`: on multisite only, the network's registration setting

## Read only

- Each check runs inside `START TRANSACTION READ ONLY` and is always rolled back. The database itself refuses a write.
- While a check runs, any `$wpdb` query that is not a `SELECT`, `SHOW`, `DESCRIBE` or `EXPLAIN` is refused before it is sent. This also covers database drop-ins where a read-only transaction is not enforced.
- The built-in checks read with prepared statements straight from the tables. They do not call `get_option()` or other WordPress functions that fill caches or write lazily, they set no options or transients and they make no HTTP calls.
- By default the command runs as soon as must-use plugins have loaded and then exits. Plugins and themes are never loaded, so none of their code runs (no upgrade routines, no scheduled task checks), and a broken plugin cannot break the report.

One thing outside this plugin's control: on Bedrock, the autoloader saves its list of must-use plugins to the database when that list changes, so the first WP-CLI command after installing or removing any must-use plugin makes one write of Bedrock's own.

## Project checks

Add a project's own checks from a must-use plugin with the `r3_site_health_checks` filter. A check implements `Reckless\SiteHealthWP\Check` and returns a `Reckless\SiteHealthWP\Result`.

```php
<?php
/**
 * Plugin Name: Site health checks for this project
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

add_filter(
	'r3_site_health_checks',
	static function ( array $checks ) {
		$checks[] = new class() implements Reckless\SiteHealthWP\Check {

			public function name(): string {
				return 'gift-cards-issued';
			}

			public function description(): string {
				return 'Gift cards issued in the window and their total value.';
			}

			public function run( DateTimeImmutable $since ): Reckless\SiteHealthWP\Result {
				global $wpdb;

				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, amount FROM {$wpdb->prefix}gift_cards WHERE created_at >= %s ORDER BY id",
						Reckless\SiteHealthWP\Db::utc( $since )
					)
				);

				return new Reckless\SiteHealthWP\Result(
					count( $rows ),
					array_map( 'intval', wp_list_pluck( $rows, 'id' ) ),
					array( 'value' => round( array_sum( wp_list_pluck( $rows, 'amount' ) ), 2 ) )
				);
			}
		};

		return $checks;
	}
);
```

The filter takes check objects or class names. On a classic site the file goes in `wp-content/mu-plugins/`; on Bedrock, in `web/app/mu-plugins/`.

Rules for a check:

- read only: a write is refused and reported as an error
- return counts, IDs and small numeric or status facts, never names, emails, addresses, option values or other text from the database. Text in the database can be written by an attacker, and the report is read by an LLM
- the name is lower case letters, digits and hyphens
- return `Result::skipped( 'fixed reason' )` when the check does not apply to the site
- do not print anything; output from a check is discarded
- errors are reported as the exception class name only

The fourth argument of `Result` marks a snapshot: `new Result( $count, $ids, $meta, true )`.

Because the command runs before plugins load, a check cannot use a plugin's classes or functions (for example `wc_get_orders()`); query the tables. If a project check has to live in a plugin or theme, or has to use plugin code, add this to `wp-config.php` and the command runs after WordPress has fully loaded instead:

```php
define( 'R3_SITE_HEALTH_AFTER_LOAD', true );
```

## Other filters

| Filter | Default | Purpose |
|---|---|---|
| `r3_site_health_max_ids` | `200` | Most IDs any one check returns (1 to 1000) |
| `r3_site_health_unprivileged_roles` | `subscriber`, `customer` | Roles that do not count as privileged. Add a role another plugin defines in code only (bbPress forum roles, for example) if every member holds it |
| `r3_site_health_admin_roles` | `administrator`, `shop_manager` | Roles `admin-created` reports |
| `r3_site_health_paid_statuses` | `processing`, `completed` | Order statuses that mean paid |
| `r3_site_health_offline_gateways` | `bacs`, `cheque`, `cod` | Payment gateways that record no transaction ID |

## Tests

The integration tests run the real command against a throwaway WordPress with WooCommerce in Docker. Nothing is published on a port and everything is removed afterwards.

```bash
tests/run.sh                                          # PHP 8.3, MariaDB 10.11
R3_TEST_WP_IMAGE=wordpress:cli-php7.4 tests/run.sh    # PHP 7.4
R3_TEST_DB_IMAGE=mysql:8.0 tests/run.sh               # MySQL
tests/lint.sh                                         # syntax check on PHP 7.4 and 8.3
```

They seed users, roles, application passwords, orders, refunds and coupons, in both order storages (HPOS and posts), and check the JSON. They also check that a bad `--since` is refused, that a throwing check does not stop the others, that the database server sees nothing but reads and its tables are unchanged afterwards, and that none of the seeded names, emails, addresses, coupon codes or setting values appears in the output.
