<?php
/**
 * Loads WordPress's test suite with the plugin in it.
 *
 * @package Rext_AI
 */

$rext_ai_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $rext_ai_tests_dir ) {
	$rext_ai_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $rext_ai_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress's test suite is not in {$rext_ai_tests_dir}. Run bin/install-wp-tests.sh first, or bin/test.sh." . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $rext_ai_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__ ) . '/class-rext-ai.php';
	}
);

// Activation makes the plugin's tables, API key and default permissions.
tests_add_filter(
	'setup_theme',
	function () {
		rext_ai()->activate();
	}
);

require $rext_ai_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/class-rext-ai-test-case.php';
