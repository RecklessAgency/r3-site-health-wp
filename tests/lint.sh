#!/usr/bin/env bash
#
# Syntax check every PHP file on the oldest and a current PHP.
#
set -euo pipefail

cd "$(dirname "$0")/.."

for version in ${R3_LINT_PHP_VERSIONS:-7.4 8.3}; do
	echo "PHP $version"
	docker run --rm -v "$PWD":/src:ro "php:$version-cli" sh -c '
		status=0
		for file in $(find /src -name "*.php" -not -path "*/vendor/*"); do
			php -l "$file" >/dev/null || status=1
		done
		exit $status
	'
done

echo "No syntax errors"
