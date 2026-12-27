<?php
/**
 * Rext AI Uninstall
 *
 * Fires when the plugin is uninstalled.
 * Removes all plugin data from the database, unless the site has the plugin in another folder too.
 *
 * @package Rext_AI
 * @since 1.0.0
 */

// Exit if not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * Clean up all plugin data. Without a name: WordPress can delete two copies of the plugin in one request.
 */
( static function () {
	global $wpdb;

	// Another copy, active or not, shares the data. The last one that is deleted removes it.
	$copies = array( WPMU_PLUGIN_DIR . '/class-rext-ai.php' );
	foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) as $folder ) {
		$copies = array_merge( $copies, (array) glob( $folder . '/*/class-rext-ai.php' ) );
	}
	if ( array_diff( array_filter( array_map( 'realpath', array_filter( $copies ) ) ), array( realpath( __DIR__ . '/class-rext-ai.php' ) ) ) ) {
		return;
	}

	// Delete plugin options.
	$options = array(
		'rext_ai_api_key',
		'rext_ai_enabled',
		'rext_ai_permissions',
		'rext_ai_last_connected',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Drop custom database tables.
	$tables = array(
		$wpdb->prefix . 'rext_ai_logs',
		$wpdb->prefix . 'rext_ai_posts',
	);

	foreach ( $tables as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	// Delete all post meta with _rext_ai_ prefix.
	$wpdb->query( 'DELETE FROM ' . $wpdb->postmeta . " WHERE meta_key LIKE '_rext_ai_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Clear any transients.
	$wpdb->query( 'DELETE FROM ' . $wpdb->options . " WHERE option_name LIKE '_transient_rext_ai_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( 'DELETE FROM ' . $wpdb->options . " WHERE option_name LIKE '_transient_timeout_rext_ai_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// For multisite, clean up network-wide if needed.
	if ( is_multisite() ) {
		$sites = get_sites();
		foreach ( $sites as $site ) {
			switch_to_blog( $site->blog_id );

			// Delete options for this site.
			foreach ( $options as $option ) {
				delete_option( $option );
			}

			// Drop tables for this site.
			$site_tables = array(
				$wpdb->prefix . 'rext_ai_logs',
				$wpdb->prefix . 'rext_ai_posts',
			);

			foreach ( $site_tables as $table ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}

			// Delete post meta.
			$wpdb->query( 'DELETE FROM ' . $wpdb->postmeta . " WHERE meta_key LIKE '_rext_ai_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			restore_current_blog();
		}
	}
} )();
