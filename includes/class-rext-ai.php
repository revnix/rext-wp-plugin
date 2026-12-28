<?php
/**
 * Rext AI Main Class
 *
 * In a file of its own: PHP declares a class of the main file even when that file returns before it,
 * and another copy of the plugin that loads after it would then be a fatal error.
 *
 * @package Rext_AI
 * @since 1.0.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main Rext AI Plugin Class.
 *
 * @since 1.0.0
 */
final class Rext_AI {

	/**
	 * Single instance of the class.
	 *
	 * @var Rext_AI|null
	 */
	private static $instance = null;

	/**
	 * Whether requirements are met.
	 *
	 * @var bool
	 */
	private $requirements_met = true;

	/**
	 * Plugin components.
	 *
	 * @var Rext_AI_API|null
	 */
	public $api;

	/**
	 * Auth component.
	 *
	 * @var Rext_AI_Auth|null
	 */
	public $auth;

	/**
	 * Posts component.
	 *
	 * @var Rext_AI_Posts|null
	 */
	public $posts;

	/**
	 * Pages component.
	 *
	 * @var Rext_AI_Pages|null
	 */
	public $pages;

	/**
	 * Media component.
	 *
	 * @var Rext_AI_Media|null
	 */
	public $media;

	/**
	 * SEO component.
	 *
	 * @var Rext_AI_SEO|null
	 */
	public $seo;

	/**
	 * JSON-LD component.
	 *
	 * @var Rext_AI_JSON_LD|null
	 */
	public $json_ld;

	/**
	 * Admin component.
	 *
	 * @var Rext_AI_Admin|null
	 */
	public $admin;

	/**
	 * Get single instance.
	 *
	 * @return Rext_AI
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->check_requirements();

		if ( ! $this->requirements_met ) {
			return;
		}

		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Check plugin requirements.
	 */
	private function check_requirements() {
		if ( version_compare( PHP_VERSION, REXT_AI_MIN_PHP_VERSION, '<' ) ) {
			$this->requirements_met = false;
			add_action( 'admin_notices', array( $this, 'php_version_notice' ) );
			return;
		}

		global $wp_version;
		if ( version_compare( $wp_version, REXT_AI_MIN_WP_VERSION, '<' ) ) {
			$this->requirements_met = false;
			add_action( 'admin_notices', array( $this, 'wp_version_notice' ) );
		}
	}

	/**
	 * Display PHP version notice.
	 */
	public function php_version_notice() {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			sprintf(
				/* translators: 1: Required PHP version, 2: Current PHP version. */
				esc_html__( 'Rext AI requires PHP %1$s or higher. Your current version is %2$s.', 'rext-ai-publisher' ),
				esc_html( REXT_AI_MIN_PHP_VERSION ),
				esc_html( PHP_VERSION )
			)
		);
	}

	/**
	 * Display WordPress version notice.
	 */
	public function wp_version_notice() {
		global $wp_version;
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			sprintf(
				/* translators: 1: Required WP version, 2: Current WP version. */
				esc_html__( 'Rext AI requires WordPress %1$s or higher. Your current version is %2$s.', 'rext-ai-publisher' ),
				esc_html( REXT_AI_MIN_WP_VERSION ),
				esc_html( $wp_version )
			)
		);
	}

	/**
	 * Include required files.
	 */
	private function includes() {
		// Core classes.
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-auth.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-api.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-posts.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-pages.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-media.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-seo.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-json-ld.php';
		require_once REXT_AI_PLUGIN_DIR . 'includes/class-rext-ai-logger.php';

		// Admin classes.
		if ( is_admin() ) {
			require_once REXT_AI_PLUGIN_DIR . 'admin/class-rext-ai-admin.php';
		}
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Activation/Deactivation hooks.
		register_activation_hook( REXT_AI_PLUGIN_DIR . 'class-rext-ai.php', array( $this, 'activate' ) );
		register_deactivation_hook( REXT_AI_PLUGIN_DIR . 'class-rext-ai.php', array( $this, 'deactivate' ) );

		// Deleting another copy of the plugin keeps what the two share.
		add_action( 'pre_uninstall_plugin', array( $this, 'keep_data_of_deleted_copy' ) );

		// Initialize components after plugins loaded.
		add_action( 'plugins_loaded', array( $this, 'init_components' ) );

		// Register REST API routes.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Initialize plugin components.
	 */
	public function init_components() {
		$this->auth    = new Rext_AI_Auth();
		$this->api     = new Rext_AI_API();
		$this->posts   = new Rext_AI_Posts();
		$this->pages   = new Rext_AI_Pages();
		$this->media   = new Rext_AI_Media();
		$this->seo     = new Rext_AI_SEO();
		$this->json_ld = new Rext_AI_JSON_LD();

		if ( is_admin() ) {
			$this->admin = new Rext_AI_Admin();
		}
	}



	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		if ( $this->api ) {
			$this->api->register_routes();
		}
	}

	/**
	 * Plugin activation.
	 */
	public function activate() {
		// Create database tables.
		$this->create_tables();

		// Generate initial API key if not exists.
		if ( ! get_option( 'rext_ai_api_key' ) ) {
			update_option( 'rext_ai_api_key', $this->generate_api_key() );
		}

		// Set default options.
		$defaults = array(
			'rext_ai_enabled'     => true,
			'rext_ai_permissions' => array(
				'create_posts'      => true,
				'edit_posts'        => true,
				'delete_posts'      => false,
				'upload_media'      => true,
				'manage_categories' => true,
				'manage_tags'       => true,
				'create_pages'      => false,
			),
		);

		foreach ( $defaults as $key => $value ) {
			if ( false === get_option( $key ) ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				update_option( $key, $value );
				// phpcs:enable
			}
		}

		// Flush rewrite rules.
		// phpcs:ignore WordPress.WP.DiscouragedFunctions, WordPressVIPMinimum.Functions.RestrictedFunctions
		flush_rewrite_rules();

		// Log activation.
		Rext_AI_Logger::log( 'Plugin activated', 'info' );
	}

	/**
	 * Plugin deactivation.
	 */
	public function deactivate() {
		// Flush rewrite rules.
		// phpcs:ignore WordPress.WP.DiscouragedFunctions, WordPressVIPMinimum.Functions.RestrictedFunctions
		flush_rewrite_rules();

		// Log deactivation.
		Rext_AI_Logger::log( 'Plugin deactivated', 'info' );
	}

	/**
	 * Keep the key, the settings, the tables and the post meta when another copy of the plugin is deleted
	 *
	 * A copy older than 1.2.0 removes them all in its uninstall.php, although this copy uses them. That file
	 * goes a moment before its folder does, so WordPress has nothing to run.
	 *
	 * @param string $plugin The plugin that is being deleted, as WordPress names it.
	 */
	public function keep_data_of_deleted_copy( $plugin ) {
		global $wp_filesystem;

		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( ! preg_match( '#^[^/]+/class-rext-ai\.php$#', $plugin ) || realpath( $file ) === realpath( REXT_AI_PLUGIN_DIR . 'class-rext-ai.php' ) ) {
			return;
		}

		$uninstall = dirname( $file ) . '/uninstall.php';
		if ( is_object( $wp_filesystem ) ) {
			$wp_filesystem->delete( $wp_filesystem->wp_plugins_dir() . dirname( $plugin ) . '/uninstall.php' );
		} else {
			wp_delete_file( $uninstall );
		}

		clearstatcache();
		if ( file_exists( $uninstall ) ) {
			wp_die( esc_html__( 'This copy of Rext AI Publisher was not deleted: its uninstall.php could not be removed first, and would have deleted the API key and the settings of the active copy.', 'rext-ai-publisher' ) );
		}
	}

	/**
	 * Create database tables.
	 */
	private function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// Activity log table.
		$table_name = $wpdb->prefix . 'rext_ai_logs';
		$sql        = 'CREATE TABLE IF NOT EXISTS ' . $table_name . " (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			action varchar(100) NOT NULL,
			message text NOT NULL,
			data longtext,
			level varchar(20) DEFAULT 'info',
			ip_address varchar(45),
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY action (action),
			KEY level (level),
			KEY created_at (created_at)
		) $charset_collate;";

		// Post tracking table.
		$table_posts = $wpdb->prefix . 'rext_ai_posts';
		$sql_posts   = 'CREATE TABLE IF NOT EXISTS ' . $table_posts . " (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			wp_post_id bigint(20) NOT NULL,
			rext_content_id varchar(100) NOT NULL,
			status varchar(50) DEFAULT 'published',
			published_at datetime,
			last_synced_at datetime,
			metadata longtext,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY wp_post_id (wp_post_id),
			KEY rext_content_id (rext_content_id),
			KEY status (status)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		dbDelta( $sql_posts );
	}

	/**
	 * Generate secure API key.
	 *
	 * @return string The generated API key.
	 */
	private function generate_api_key() {
		return 'rext_' . bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing.
	 *
	 * @throws \Exception When attempting to unserialize.
	 */
	public function __wakeup() {
		throw new \Exception( 'Cannot unserialize singleton' );
	}
}
