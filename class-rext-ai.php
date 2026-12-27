<?php
/**
 * Plugin Name: Rext AI Publisher
 * Plugin URI: https://rext.ai
 * Description: Seamlessly publish content from Rext AI directly to your WordPress site. Supports all major SEO plugins.
 * Version: 1.2.0
 * Author: Rext AI Team
 * Author URI: https://wpgrit.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rext-ai-publisher
 * Domain Path: /languages
 * Requires at least: 5.6
 * Requires PHP: 7.4
 *
 * @package Rext_AI
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A site can have the plugin in two folders. Only one copy may run.
if ( require __DIR__ . '/includes/other-copies.php' ) {
	return;
}

// Plugin constants.
define( 'REXT_AI_VERSION', '1.2.0' );
define( 'REXT_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'REXT_AI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'REXT_AI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'REXT_AI_API_NAMESPACE', 'rext-ai/v1' );
define( 'REXT_AI_MIN_WP_VERSION', '5.6' );
define( 'REXT_AI_MIN_PHP_VERSION', '7.4' );

// The plugin's class and its global functions.
require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai.php';
require_once REXT_AI_PLUGIN_DIR . 'functions.php';

// Initialize the plugin.
rext_ai();
