<?php
/**
 * A site that has the plugin in more than one folder.
 *
 * @package Rext_AI
 */

/**
 * Tests of what WordPress loads, activates and deletes there, each in requests of their own.
 */
class Test_Rext_AI_Other_Copies extends WP_UnitTestCase {

	const OURS  = 'rext-ai-publisher/class-rext-ai.php';
	const OTHER = 'rext-wp-plugin-1.0.0/class-rext-ai.php';
	const FIRST = 'an-ai-publisher/class-rext-ai.php';

	/**
	 * The folder of this class's WordPress: its config, plugins and requests.
	 *
	 * @var string
	 */
	private static $dir;

	/**
	 * Install a WordPress beside the tests' own: the same database, other tables.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$dir = get_temp_dir() . 'rext-ai-copies-' . getmypid();
		mkdir( self::$dir . '/content/plugins', 0777, true );

		$tests = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
		file_put_contents( self::$dir . '/config.php', str_replace( "'wptests_'", "'copies_'", file_get_contents( $tests . '/wp-tests-config.php' ) ) );
		exec( WP_PHP_BINARY . ' ' . escapeshellarg( $tests . '/includes/install.php' ) . ' ' . escapeshellarg( self::$dir . '/config.php' ) . ( is_multisite() ? ' run_ms_tests' : ' no_ms_tests' ) . ' no_core_tests 2>&1', $output, $failed );
		self::assertSame( 0, $failed, implode( "\n", $output ) );
		if ( is_multisite() ) {
			self::request( array( array( 'site', '/second/' ) ) );
		}
	}

	/**
	 * Remove its files and tables.
	 */
	public static function tear_down_after_class() {
		global $wpdb;
		self::remove( self::$dir );
		foreach ( $wpdb->get_col( "SHOW TABLES LIKE 'copies\\_%'" ) as $table ) {
			$wpdb->query( "DROP TABLE $table" );
		}
		parent::tear_down_after_class();
	}

	/**
	 * Start with no copy, and with the data that copies share.
	 */
	public function set_up() {
		parent::set_up();
		self::remove( self::$dir . '/content' );
		mkdir( self::$dir . '/content/plugins', 0777, true );
		foreach ( $this->sites() as $site ) {
			$this->activate_in_database( array(), array(), $site );
		}
		$this->copy_ours( 'maker', '1.2.0' );
		foreach ( $this->sites() as $site ) {
			self::request( array( array( 'activate', 'maker/class-rext-ai.php' ), array( 'option', 'rext_ai_api_key', 'rext_old' ), array( 'meta' ) ), $site );
			$this->activate_in_database( array(), array(), $site );
		}
		self::remove( self::$dir . '/content/plugins/maker' );
	}

	/**
	 * Get the sites to test on.
	 *
	 * @return string[]
	 */
	private function sites() {
		return is_multisite() ? array( '/', '/second/' ) : array( '/' );
	}

	/**
	 * Remove a folder.
	 *
	 * @param string $dir The folder.
	 */
	private static function remove( $dir ) {
		exec( 'rm -rf ' . escapeshellarg( $dir ) );
	}

	/**
	 * Send a request.
	 *
	 * @param array  $steps         What to do in it.
	 * @param string $site          Path of the site.
	 * @param bool   $network_admin Whether it is one of the network's admin pages.
	 * @return array What the site has after it.
	 */
	private static function request( $steps = array(), $site = '/', $network_admin = false ) {
		file_put_contents(
			self::$dir . '/request.json',
			wp_json_encode(
				array(
					'config'        => self::$dir . '/config.php',
					'content'       => self::$dir . '/content',
					'network'       => is_multisite(),
					'network_admin' => $network_admin,
					'site'          => $site,
					'do'            => $steps,
				)
			)
		);
		$output = array();
		exec( WP_PHP_BINARY . ' -d display_errors=1 ' . escapeshellarg( __DIR__ . '/request.php' ) . ' ' . escapeshellarg( self::$dir . '/request.json' ) . ' 2>&1', $output, $failed );
		// WordPress names a plugin that it deletes in a constant, and does so again for a second one.
		$output = trim( preg_replace( '/^.*Constant WP_UNINSTALL_PLUGIN already defined.*$/m', '', implode( "\n", $output ) ) );
		self::assertSame( 0, $failed, $output );
		// Nothing before the answer: not a warning either.
		self::assertStringStartsWith( '@@', $output );

		return json_decode( substr( $output, 2 ), true );
	}

	/**
	 * Put a copy of this plugin into the plugins folder.
	 *
	 * @param string $folder  Its folder.
	 * @param string $version Its version.
	 * @param string $into    The folder for plugins.
	 */
	private function copy_ours( $folder, $version = '1.2.0', $into = '/content/plugins/' ) {
		$to = self::$dir . $into . $folder;
		mkdir( $to, 0777, true );
		foreach ( array( 'class-rext-ai.php', 'functions.php', 'uninstall.php', 'includes', 'admin' ) as $part ) {
			exec( 'cp -r ' . escapeshellarg( dirname( __DIR__ ) . '/' . $part ) . ' ' . escapeshellarg( $to ) );
		}
		$main = file_get_contents( $to . '/class-rext-ai.php' );
		file_put_contents( $to . '/class-rext-ai.php', str_replace( "'" . REXT_AI_VERSION . "'", "'$version'", str_replace( 'Version: ' . REXT_AI_VERSION, 'Version: ' . $version, $main ) ) );
	}

	/**
	 * Put a copy that knows nothing of others into the plugins folder, as 1.0.0 is.
	 *
	 * @param string $folder Its folder.
	 */
	private function copy_old( $folder = 'rext-wp-plugin-1.0.0' ) {
		$to = self::$dir . '/content/plugins/' . $folder;
		mkdir( $to );
		file_put_contents(
			$to . '/class-rext-ai.php',
			"<?php\n/**\n * Plugin Name: Rext AI Publisher\n * Version: 1.0.0\n */\n" .
			"define( 'REXT_AI_VERSION', '1.0.0' );\ndefine( 'REXT_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );\ndefine( 'REXT_AI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );\n" .
			"final class Rext_AI {}\nfunction rext_ai() {}\n"
		);
		file_put_contents(
			$to . '/uninstall.php',
			"<?php\nfunction rext_ai_uninstall() {\n\tglobal \$wpdb;\n\tdelete_option( 'rext_ai_api_key' );\n" .
			"\t\$wpdb->query( \"DROP TABLE IF EXISTS {\$wpdb->prefix}rext_ai_logs, {\$wpdb->prefix}rext_ai_posts\" );\n" .
			"\t\$wpdb->query( \"DELETE FROM {\$wpdb->postmeta} WHERE meta_key LIKE '_rext_ai_%'\" );\n}\nrext_ai_uninstall();\n"
		);
	}

	/**
	 * Make copies active without asking them, as a restored backup does.
	 *
	 * @param string[] $on_site    The site's active plugins.
	 * @param string[] $on_network The network's.
	 * @param string   $site       Path of the site.
	 */
	private function activate_in_database( $on_site, $on_network = array(), $site = '/' ) {
		rename( self::$dir . '/content/plugins', self::$dir . '/content/away' );
		$steps = array( array( 'option', 'active_plugins', $on_site ) );
		if ( is_multisite() ) {
			$steps[] = array( 'network option', 'active_sitewide_plugins', array_fill_keys( $on_network, 1 ) );
		}
		self::request( $steps, $site );
		rename( self::$dir . '/content/away', self::$dir . '/content/plugins' );
	}

	/**
	 * Assert which copy runs in a request and which ones are active.
	 *
	 * @param string   $runs       The copy with its version, or nothing.
	 * @param string[] $on_site    The site's active plugins.
	 * @param string[] $on_network The network's.
	 * @param string   $site       Path of the site.
	 * @return array What the site has.
	 */
	private function assert_runs( $runs, $on_site, $on_network = array(), $site = '/' ) {
		$has = self::request( array(), $site );
		$this->assertSame( array( $runs, $on_site, $on_network ), array( $has['runs'], $has['site'], $has['network'] ) );

		return $has;
	}

	/**
	 * Assert that the data the copies share is all there, or all gone.
	 *
	 * @param array $has   What the site has.
	 * @param bool  $there Whether it should be there.
	 */
	private function assert_data( $has, $there = true ) {
		$this->assertSame( $there ? array( 'rext_old', 2, 1 ) : array( false, 0, 0 ), array( $has['key'], $has['tables'], $has['meta'] ) );
	}

	/**
	 * Skip a test on a single site.
	 */
	private function only_on_a_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only on a network of sites.' );
		}
	}

	public function test_alone_it_runs() {
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );

		$has = $this->assert_runs( self::OURS . ' 1.2.0', array( self::OURS ) );
		$this->assertTrue( $has['routes'] );
	}

	public function test_activated_beside_an_active_older_copy_it_takes_over() {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OTHER ) );

		$has = self::request( array( array( 'activate', self::OURS ) ) );
		$this->assertSame( array( '', self::OTHER . ' 1.0.0', array( self::OURS ) ), array( $has['refused'], $has['runs'], $has['site'] ) );

		$has = $this->assert_runs( self::OURS . ' 1.2.0', array( self::OURS ) );
		$this->assertTrue( $has['routes'] );
		$this->assert_data( $has );
	}

	public function test_activated_beside_an_active_copy_of_the_same_version_it_takes_over() {
		$this->copy_ours( 'rext-wp-plugin-1.0.0' );
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OTHER ) );

		self::request( array( array( 'activate', self::OURS ) ) );

		$this->assert_runs( self::OURS . ' 1.2.0', array( self::OURS ) );
	}

	public function test_it_refuses_to_be_activated_beside_an_active_newer_copy() {
		$this->copy_ours( 'rext-wp-plugin-1.0.0', '1.10.0' );
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OTHER ) );

		$has = self::request( array( array( 'activate', self::OURS ) ) );
		$this->assertStringContainsString( '1.10.0', $has['refused'] );
		$this->assertStringContainsString( 'rext-wp-plugin-1.0.0', $has['refused'] );

		$this->assert_runs( self::OTHER . ' 1.10.0', array( self::OTHER ) );
	}

	public function test_an_older_copy_that_knows_of_others_is_switched_off_too() {
		$this->copy_ours( 'rext-wp-plugin-1.0.0' );
		$this->copy_ours( 'rext-ai-publisher', '1.10.0' );
		$this->activate_in_database( array( self::OTHER ) );

		self::request( array( array( 'activate', self::OURS ) ) );

		$this->assert_runs( self::OURS . ' 1.10.0', array( self::OURS ) );
	}

	/**
	 * Both active in the database, in either order: no fatal error, and the newer one alone in the end.
	 *
	 * @dataProvider both_active
	 * @param string $first          Version of the copy WordPress loads first.
	 * @param string $second         Version of the other.
	 * @param string $first_request  Version that runs in the first request.
	 * @param string $second_request Version that runs in the second.
	 * @param bool   $one_is_off     Whether one is switched off then.
	 */
	public function test_both_active( $first, $second, $first_request, $second_request, $one_is_off ) {
		foreach ( array( 'an-ai-publisher' => $first, 'rext-ai-publisher' => $second ) as $folder => $version ) {
			'1.0.0' === $version ? $this->copy_old( $folder ) : $this->copy_ours( $folder, $version );
		}
		$this->activate_in_database( array( 'a-plugin/a-plugin.php', self::FIRST, self::OURS ) );
		$file = array(
			$second => self::OURS,
			$first  => self::FIRST,
		);

		$this->assertSame( $file[ $first_request ] . ' ' . $first_request, self::request()['runs'] );
		$active = $one_is_off ? array( $file[ $second_request ] ) : array( self::FIRST, self::OURS );
		$this->assert_runs( $file[ $second_request ] . ' ' . $second_request, array_merge( array( 'a-plugin/a-plugin.php' ), $active ) );
	}

	/**
	 * Which versions are active, and what runs.
	 *
	 * @return array[]
	 */
	public function both_active() {
		return array(
			'the old one second' => array( '1.2.0', '1.0.0', '1.0.0', '1.2.0', true ),
			'the old one first'  => array( '1.0.0', '1.2.0', '1.0.0', '1.2.0', true ),
			'the newer second'   => array( '1.2.0', '1.10.0', '1.10.0', '1.10.0', false ),
			'the newer first'    => array( '1.10.0', '1.2.0', '1.2.0', '1.10.0', true ),
		);
	}

	public function test_both_active_with_the_same_version() {
		$this->copy_ours( 'an-ai-publisher' );
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::FIRST, self::OURS ) );

		$this->assertSame( self::OURS . ' 1.2.0', self::request()['runs'] );
		$this->assert_runs( self::FIRST . ' 1.2.0', array( self::FIRST ) );
	}

	public function test_an_active_copy_whose_file_is_gone_does_not_count() {
		$this->copy_ours( 'an-ai-publisher' );
		$this->activate_in_database( array( self::FIRST, self::OTHER ) );

		$this->assert_runs( self::FIRST . ' 1.2.0', array( self::FIRST, self::OTHER ) );
	}

	public function test_a_folder_with_a_second_name_is_one_copy() {
		$this->copy_ours( 'an-ai-publisher' );
		symlink( self::$dir . '/content/plugins/an-ai-publisher', self::$dir . '/content/plugins/rext-ai-publisher' );
		$this->activate_in_database( array( self::FIRST, self::OURS ) );

		$this->assertTrue( $this->assert_runs( self::FIRST . ' 1.2.0', array( self::FIRST, self::OURS ) )['routes'] );
	}

	public function test_another_plugin_with_a_file_of_that_kind_is_left_alone() {
		$this->copy_ours( 'an-ai-publisher' );
		mkdir( self::$dir . '/content/plugins/seo' );
		file_put_contents( self::$dir . '/content/plugins/seo/my-class-rext-ai.php', "<?php\n/* Plugin Name: SEO */" );
		$active = array( self::FIRST, 'seo/my-class-rext-ai.php' );
		$this->activate_in_database( $active );

		$this->assert_runs( self::FIRST . ' 1.2.0', $active );
	}

	public function test_beside_a_must_use_copy_it_does_not_run() {
		$this->copy_ours( 'rext-ai-publisher', '1.10.0' );
		$this->copy_ours( 'rext-ai-publisher', '1.2.0', '/content/mu-plugins/' );
		file_put_contents( self::$dir . '/content/mu-plugins/load.php', "<?php\nrequire __DIR__ . '/rext-ai-publisher/class-rext-ai.php';" );

		$has = self::request( array( array( 'activate', self::OURS ) ) );
		$this->assertStringContainsString( '1.2.0', $has['refused'] );

		$this->activate_in_database( array( self::OURS ) );
		$this->assert_runs( self::OURS . ' 1.2.0', array( self::OURS ) );
	}

	public function test_it_refuses_beside_a_must_use_copy_in_another_folder_too() {
		$this->copy_ours( 'rext-ai-publisher' );
		$this->copy_ours( 'ai', '1.2.0', '/content/mu-plugins/' );
		file_put_contents( self::$dir . '/content/mu-plugins/load.php', "<?php\nrequire __DIR__ . '/ai/class-rext-ai.php';" );

		$this->assertStringContainsString( '&quot;ai&quot;', self::request( array( array( 'activate', self::OURS ) ) )['refused'] );
	}

	public function test_deleting_the_older_copy_keeps_the_data() {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );

		$has = self::request( array( array( 'delete', self::OTHER ) ) );

		$this->assertSame( '', $has['refused'] );
		$this->assertFileDoesNotExist( self::$dir . '/content/plugins/rext-wp-plugin-1.0.0' );
		$this->assert_data( $has );
		$this->assert_data( $this->assert_runs( self::OURS . ' 1.2.0', array( self::OURS ) ) );
	}

	public function test_uninstalling_the_older_copy_without_the_filesystem_class_keeps_the_data() {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );

		$has = self::request( array( array( 'uninstall', self::OTHER ) ) );

		$this->assertSame( '', $has['refused'] );
		$this->assert_data( $has );
	}

	public function test_the_older_copy_is_not_deleted_when_its_uninstall_file_cannot_be_removed() {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );
		chmod( self::$dir . '/content/plugins/rext-wp-plugin-1.0.0', 0555 );
		if ( is_writable( self::$dir . '/content/plugins/rext-wp-plugin-1.0.0' ) ) {
			$this->markTestSkipped( 'As root, every folder can be written.' );
		}

		$has = self::request( array( array( 'uninstall', self::OTHER ) ) );
		chmod( self::$dir . '/content/plugins/rext-wp-plugin-1.0.0', 0755 );

		$this->assertStringContainsString( 'not deleted', $has['refused'] );
		$this->assert_data( $has );
	}

	public function test_deleting_another_plugin_runs_its_uninstall_file() {
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );
		mkdir( self::$dir . '/content/plugins/seo' );
		file_put_contents( self::$dir . '/content/plugins/seo/seo.php', "<?php\n/* Plugin Name: SEO */" );
		file_put_contents( self::$dir . '/content/plugins/seo/uninstall.php', "<?php\nupdate_option( 'rext_ai_api_key', 'seo was here' );" );

		$this->assertSame( 'seo was here', self::request( array( array( 'delete', 'seo/seo.php' ) ) )['key'] );
	}

	public function test_deleting_the_only_copy_removes_the_data() {
		$this->copy_ours( 'rext-ai-publisher' );

		$has = self::request( array( array( 'delete', self::OURS ) ) );

		$this->assertFileDoesNotExist( self::$dir . '/content/plugins/rext-ai-publisher' );
		$this->assert_data( $has, false );
		foreach ( $this->sites() as $site ) {
			$this->assert_data( self::request( array(), $site ), false );
		}
	}

	public function test_deleting_the_only_copy_through_itself_removes_the_data() {
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OURS ) );

		$this->assert_data( self::request( array( array( 'uninstall', self::OURS ) ) ), false );
	}

	/**
	 * Deleting this copy leaves the data to the one that remains.
	 *
	 * @dataProvider remaining
	 * @param bool $active Whether that one is active.
	 */
	public function test_deleting_this_copy_keeps_the_data_for_the_other( $active ) {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( $active ? array( self::OTHER ) : array() );

		$this->assert_data( self::request( array( array( 'delete', self::OURS ) ) ) );
		$this->assertFileDoesNotExist( self::$dir . '/content/plugins/rext-ai-publisher' );

		// The last one that is deleted removes it.
		$this->activate_in_database( array() );
		$this->assert_data( self::request( array( array( 'delete', self::OTHER ) ) ), false );
	}

	/**
	 * Whether the copy that remains is active.
	 *
	 * @return array[]
	 */
	public function remaining() {
		return array(
			'active'   => array( true ),
			'inactive' => array( false ),
		);
	}

	public function test_deleting_this_copy_keeps_the_data_for_a_must_use_copy() {
		$this->copy_ours( 'rext-ai-publisher' );
		$this->copy_ours( 'rext-ai-publisher', '1.2.0', '/content/mu-plugins/' );

		$this->assert_data( self::request( array( array( 'delete', self::OURS ) ) ) );
	}

	/**
	 * Deleting both at once removes the data, in either order and without a fatal error.
	 *
	 * @dataProvider both_deleted
	 * @param string[] $plugins The copies.
	 */
	public function test_deleting_both_at_once_removes_the_data( $plugins ) {
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->assert_data( self::request( array( array( 'delete', $plugins[0] ), array( 'delete', $plugins[1] ) ) ), false );
	}

	/**
	 * Either order.
	 *
	 * @return array[]
	 */
	public function both_deleted() {
		return array(
			'this one first' => array( array( self::OURS, self::OTHER ) ),
			'this one last'  => array( array( self::OTHER, self::OURS ) ),
		);
	}

	/**
	 * Activated for the network, it takes over on each site that has an older copy.
	 */
	public function test_activated_for_the_network_it_takes_over_on_every_site() {
		$this->only_on_a_network();
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::OTHER ) );
		$this->activate_in_database( array( self::OTHER ), array(), '/second/' );

		$this->assertSame( '', self::request( array( array( 'activate', self::OURS, true ) ), '/', true )['refused'] );

		// Where the older one was active, this one runs at once: WordPress reads the site's list later.
		foreach ( $this->sites() as $site ) {
			$this->assert_data( $this->assert_runs( self::OURS . ' 1.2.0', array(), array( self::OURS ), $site ) );
		}
	}

	/**
	 * Activated for the network, it takes the place of the network's older copy.
	 */
	public function test_activated_for_the_network_it_replaces_the_networks_older_copy() {
		$this->only_on_a_network();
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array(), array( self::OTHER ) );

		$this->assertSame( '', self::request( array( array( 'activate', self::OURS, true ) ), '/', true )['refused'] );

		$this->assert_runs( self::OURS . ' 1.2.0', array(), array( self::OURS ), '/second/' );
	}

	/**
	 * Both active for the network in the database: WordPress loads them by name, however they are stored.
	 */
	public function test_both_active_for_the_network() {
		$this->only_on_a_network();
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array(), array( self::OTHER, self::OURS ) );

		$this->assertSame( self::OTHER . ' 1.0.0', self::request()['runs'] );
		$this->assert_runs( self::OURS . ' 1.2.0', array(), array( self::OURS ) );
	}

	/**
	 * One site can't switch off the network's copy, by activating another or with one that is active already.
	 */
	public function test_one_site_leaves_the_networks_copy_alone() {
		$this->only_on_a_network();
		$this->copy_old();
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array(), array( self::OTHER ), '/second/' );

		$this->assertStringContainsString( '1.0.0', self::request( array( array( 'activate', self::OURS ) ), '/second/' )['refused'] );
		$this->assert_runs( self::OTHER . ' 1.0.0', array(), array( self::OTHER ), '/second/' );

		$this->activate_in_database( array( self::OURS ), array( self::OTHER ), '/second/' );
		$this->assert_runs( self::OTHER . ' 1.0.0', array( self::OURS ), array( self::OTHER ), '/second/' );
		$this->assert_runs( self::OTHER . ' 1.0.0', array( self::OURS ), array( self::OTHER ), '/second/' );
	}

	/**
	 * A newer copy on one site runs there, and the network's on the others.
	 */
	public function test_a_newer_copy_on_one_site_runs_there() {
		$this->only_on_a_network();
		$this->copy_ours( 'an-ai-publisher', '1.10.0' );
		$this->copy_ours( 'rext-ai-publisher' );
		$this->activate_in_database( array( self::FIRST ), array( self::OURS ), '/second/' );

		$this->assert_runs( self::FIRST . ' 1.10.0', array( self::FIRST ), array( self::OURS ), '/second/' );
		$this->assert_runs( self::OURS . ' 1.2.0', array(), array( self::OURS ) );
	}
}
