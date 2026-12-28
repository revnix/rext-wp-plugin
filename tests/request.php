<?php
/**
 * One request to a WordPress of its own, for the tests of other copies of the plugin.
 *
 * Which copies WordPress loads is decided before any test runs, so each of these requests is a PHP process.
 * Called with a file of JSON: the config to load, the plugins folder, what to do, and on which site.
 * Prints what the site has at the end, after "@@".
 *
 * @package Rext_AI
 */

$rext_ai_request = json_decode( file_get_contents( $argv[1] ), true );

require $rext_ai_request['config'];
define( 'WP_PLUGIN_DIR', $rext_ai_request['content'] . '/plugins' );
define( 'WPMU_PLUGIN_DIR', $rext_ai_request['content'] . '/mu-plugins' );
define( 'DISABLE_WP_CRON', true );
define( 'FS_METHOD', 'direct' );
if ( $rext_ai_request['network'] ) {
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	define( 'WP_NETWORK_ADMIN', ! empty( $rext_ai_request['network_admin'] ) );
	$base = '/'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
}
$_SERVER['HTTP_HOST']       = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME']     = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.0';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = $rext_ai_request['site'];
$PHP_SELF                   = '/index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$_SERVER['PHP_SELF']        = $PHP_SELF;

require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

/**
 * Do what the request asks for, and say what the site has after it.
 *
 * @param array $request The request.
 * @return array
 */
function rext_ai_tests_answer( $request ) {
	global $wpdb;

	$answer = array( 'refused' => '' );
	add_filter(
		'wp_die_handler',
		static function () {
			return static function ( $message ) {
				throw new Exception( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			};
		}
	);
	$level = ob_get_level();
	try {
		foreach ( $request['do'] as $step ) {
			switch ( $step[0] ) {
				case 'site':
					wpmu_create_blog( WP_TESTS_DOMAIN, $step[1], 'Second', 1 );
					break;
				case 'activate':
					$error = activate_plugin( $step[1], '', ! empty( $step[2] ) );
					if ( is_wp_error( $error ) ) {
						echo $error->get_error_message() . $error->get_error_data(); // phpcs:ignore WordPress.Security.EscapeOutput
					}
					break;
				case 'delete':
					delete_plugins( (array) $step[1] );
					break;
				case 'uninstall':
					uninstall_plugin( $step[1] );
					break;
				case 'option':
					update_option( $step[1], $step[2] );
					break;
				case 'network option':
					update_site_option( $step[1], $step[2] );
					break;
				case 'meta':
					update_post_meta( 1, '_rext_ai_content_id', 'article-1' );
					break;
			}
		}
	} catch ( Exception $e ) {
		$answer['refused'] = $e->getMessage();
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
	}

	return $answer + array(
		'runs'    => defined( 'REXT_AI_PLUGIN_BASENAME' ) ? REXT_AI_PLUGIN_BASENAME . ' ' . REXT_AI_VERSION : '',
		'routes'  => isset( rest_get_server()->get_routes()['/rext-ai/v1/capabilities'] ),
		'site'    => array_values( get_option( 'active_plugins' ) ),
		'network' => is_multisite() ? array_keys( get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
		'key'     => get_option( 'rext_ai_api_key' ),
		'tables'  => count( $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}rext\\_ai\\_%'" ) ),
		'meta'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_rext\\_ai\\_%'" ),
	);
}

echo '@@' . wp_json_encode( rext_ai_tests_answer( $rext_ai_request ) );
