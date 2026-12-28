<?php
/**
 * Keeps two copies of the plugin from running together
 *
 * GitHub's archive unpacks into a folder of another name than WordPress.org's package, so WordPress takes
 * the two for two plugins. Loading both is a fatal error. The main file asks here first, and stops when the
 * answer is true. This file may be loaded by several copies in one request, so it declares nothing.
 *
 * The newer copy runs; of two with the same version, the one that asks. It switches the other one off. A copy
 * that is active for a whole network is never switched off for one site of it.
 *
 * @package Rext_AI
 * @since 1.2.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return ( static function ( $file ) {
	$this_copy = plugin_basename( $file );
	$network   = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
	sort( $network );

	// The active copies, in the order WordPress loads them.
	$active = array_merge( $network, (array) get_option( 'active_plugins', array() ) );
	$active = array_values( preg_grep( '#^[^/]+/class-rext-ai\.php$#', $active ) );
	$place  = array_search( $this_copy, $active, true );

	if ( defined( 'REXT_AI_VERSION' ) ) {
		$running = true;
		$others  = array( defined( 'REXT_AI_PLUGIN_BASENAME' ) ? REXT_AI_PLUGIN_BASENAME : '' );
	} else {
		$running = false;
		$others  = false === $place ? array() : array_filter(
			array_slice( $active, $place + 1 ),
			// WordPress skips a file that is gone. A folder's second name is the same copy.
			static function ( $copy ) use ( $file ) {
				return file_exists( WP_PLUGIN_DIR . '/' . $copy ) && realpath( WP_PLUGIN_DIR . '/' . $copy ) !== realpath( $file );
			}
		);
		if ( ! $others ) {
			return false;
		}
	}

	$activating  = false === $place && defined( 'WP_SANDBOX_SCRAPING' );
	$for_network = in_array( $this_copy, $network, true ) || ( $activating && is_network_admin() );
	$version     = get_file_data( $file, array( 'Version' ) )[0];
	$stays       = true;
	foreach ( $others as $other ) {
		$other_version = $running ? REXT_AI_VERSION : get_file_data( WP_PLUGIN_DIR . '/' . $other, array( 'Version' ) )[0];
		// One that isn't in the list, a must-use plugin for example, can't be switched off.
		if ( $other === $this_copy || ! in_array( $other, $active, true )
			|| ( ! $for_network && in_array( $other, $network, true ) )
			|| version_compare( $other_version, $version, '>' ) ) {
			$stays = false;
		}
	}

	if ( $stays ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( $others, true );

		// This copy runs from the next request on. At once only when WordPress has yet to read the site's list.
		return $running || ! in_array( $this_copy, $network, true ) || (bool) array_intersect( $others, $network );
	}

	if ( $activating ) {
		wp_die(
			sprintf(
				/* translators: 1: Version number, 2: Folder of the plugin. */
				esc_html__( 'Rext AI Publisher %1$s is already active, from the folder "%2$s". Only one copy can be active. To use this one, deactivate that one first.', 'rext-ai-publisher' ),
				esc_html( REXT_AI_VERSION ),
				esc_html( dirname( $others[0] ) )
			),
			'',
			array(
				'response'  => 200, // Some hosts show a page of their own instead of a 500.
				'back_link' => true,
			)
		);
	}

	return true;
} )( dirname( __DIR__ ) . '/class-rext-ai.php' );
