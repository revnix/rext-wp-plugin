#!/usr/bin/env bash
# Inside the tests container: installs WordPress and its test suite when missing, then runs PHPUnit.
set -euo pipefail

export WP_CORE_DIR="/plugin/.wp-tests/$WP_VERSION/wordpress"
export WP_TESTS_DIR="/plugin/.wp-tests/$WP_VERSION/wordpress-tests-lib"

WP_INSTALL_TESTS_SKIP_UPDATE_CHECK=true bash bin/install-wp-tests.sh wordpress_test root root db "$WP_VERSION" true >/tmp/install.log 2>&1 \
	|| { cat /tmp/install.log; exit 1; }

exec vendor/bin/phpunit "$@"
