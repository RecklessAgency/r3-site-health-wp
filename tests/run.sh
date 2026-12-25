#!/usr/bin/env bash
#
# Integration tests against a throwaway WordPress in Docker.
#
#   tests/run.sh                                       PHP 8.3 and MariaDB 10.11
#   R3_TEST_WP_IMAGE=wordpress:cli-php7.4 tests/run.sh
#   R3_TEST_DB_IMAGE=mysql:8.0 tests/run.sh
#   R3_TEST_WC_VERSION=9.4.3 tests/run.sh               pin WooCommerce (older PHP)
#   R3_TEST_KEEP=1 tests/run.sh                         leave the containers up afterwards
#   R3_TEST_KEEP=1 R3_TEST_REUSE=1 tests/run.sh         run again in those containers, on an empty database
#
set -euo pipefail

cd "$(dirname "$0")"

export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-r3-site-health-wp-test}"

compose() { docker compose -f docker-compose.yml "$@"; }
wp() { compose exec -T wp wp "$@"; }

cleanup() {
	if [ -z "${R3_TEST_KEEP:-}" ]; then
		compose down --volumes --remove-orphans >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

if [ -n "${R3_TEST_REUSE:-}" ] && compose exec -T wp test -f wp-config.php >/dev/null 2>&1; then
	echo "Reusing the running containers with an empty database"
	# The multisite test converts the site and edits wp-config.php; undo that first.
	compose exec -T wp sed -i "/WP_ALLOW_MULTISITE\\|'MULTISITE'\\|SUBDOMAIN_INSTALL\\|DOMAIN_CURRENT_SITE\\|PATH_CURRENT_SITE\\|SITE_ID_CURRENT_SITE\\|BLOG_ID_CURRENT_SITE/d" wp-config.php
	wp db reset --yes --quiet
else
	compose down --volumes --remove-orphans >/dev/null 2>&1 || true
	compose up -d --quiet-pull

	echo "Waiting for the database"
	for _ in $(seq 1 60); do
		if compose exec -T db sh -c 'mysqladmin -uroot -proot ping 2>/dev/null || mariadb-admin -uroot -proot ping 2>/dev/null' | grep -q alive; then
			break
		fi
		sleep 2
	done

	# WooCommerce needs more than the image's 128M under WP-CLI.
	compose exec -T -u root wp sh -c 'echo "memory_limit = 512M" > /usr/local/etc/php/conf.d/zz-memory.ini'

	echo "Downloading WordPress and WooCommerce"
	wp core download --quiet ${R3_TEST_WP_VERSION:+--version="$R3_TEST_WP_VERSION"}
	wp config create --quiet --dbname=wordpress --dbuser=root --dbpass=root --dbhost=db --skip-check
	# Notices on screen, as a badly configured site would have: stdout must still be clean JSON.
	wp config set WP_DEBUG true --raw --quiet
	wp config set WP_DEBUG_DISPLAY true --raw --quiet
	for _ in $(seq 1 30); do
		wp db check >/dev/null 2>&1 && break
		sleep 2
	done
	compose exec -T wp sh -c 'mkdir -p wp-content/plugins && cd wp-content/plugins &&
		curl -fsSL -o /tmp/woocommerce.zip "https://downloads.wordpress.org/plugin/woocommerce'"${R3_TEST_WC_VERSION:+.$R3_TEST_WC_VERSION}"'.zip" &&
		unzip -q /tmp/woocommerce.zip && rm /tmp/woocommerce.zip'
fi

echo "Installing WordPress and activating WooCommerce"
compose exec -T wp rm -rf wp-content/mu-plugins
wp core install --quiet --url=http://health.test --title=Health --admin_user=siteowner-quillfeather \
	--admin_email=owner-quillfeather@example.test --admin_password=not-a-real-password --skip-email
# Activation complains about tables WooCommerce has not created yet; it creates them next.
wp plugin activate woocommerce --quiet >/dev/null 2>&1 || true
wp eval 'WC_Install::install();' >/dev/null 2>&1 || true
wp plugin is-active woocommerce
wp db query 'SELECT 1 FROM wp_wc_orders LIMIT 1' >/dev/null

echo "Installing the must-use plugin as a classic site would"
compose exec -T wp sh -c '
	mkdir -p wp-content/mu-plugins &&
	cp /repo/r3-site-health.php wp-content/mu-plugins/ &&
	cp -R /repo/r3-site-health wp-content/mu-plugins/ &&
	cp -R /repo/tests/mu-plugins/. wp-content/mu-plugins/
'

compose exec -T wp php /repo/tests/integration/run.php
