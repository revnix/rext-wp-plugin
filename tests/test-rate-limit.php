<?php
/**
 * A hundred requests a minute: what counts, when the minute ends and what the next one is told.
 *
 * @package Rext_AI
 */

/**
 * Tests through WordPress's own REST server, up to the headers of the answer.
 */
class Test_Rext_AI_Rate_Limit extends Rext_AI_Test_Case {

	/**
	 * A post to ask for.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Start with nothing counted, and with a server of its own: its hooks go after each test.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->set_permission( 'delete_posts', true );
		$this->post_id = self::factory()->post->create();
	}

	/**
	 * Leave the tests' own object cache as it was.
	 */
	public function tear_down() {
		wp_using_ext_object_cache( false );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Send a request the way WordPress serves it.
	 *
	 * After the answer WordPress asks the permission callback of every method of the route again, for the
	 * Allow header.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $route   Route under the plugin's namespace.
	 * @param array       $headers Headers besides the key's.
	 * @param string|null $key     API key; the site's own when null.
	 * @return WP_REST_Response
	 */
	private function serve( $method = 'GET', $route = '/verify', $headers = array(), $key = null ) {
		$request = new WP_REST_Request( $method, '/rext-ai/v1' . $route );
		$request->set_header( 'X-Rext-API-Key', null === $key ? get_option( 'rext_ai_api_key' ) : $key );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$server = rest_get_server();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		return apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
	}

	/**
	 * Get the numbers the API tells, which takes one request.
	 *
	 * @return array
	 */
	private function told() {
		return $this->serve()->get_data()['rate_limit'];
	}

	/**
	 * Let time pass for what is counted.
	 *
	 * @param int $seconds Seconds.
	 */
	private function pass( $seconds ) {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE '\\_transient\\_%rext\\_ai\\_%'" );
		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row->option_value );
			if ( 0 === strpos( $row->option_name, '_transient_timeout_' ) ) {
				$value -= $seconds;
			} elseif ( isset( $value['start'] ) ) {
				$value['start'] -= $seconds;
			}
			update_option( $row->option_name, $value );
		}
	}

	/**
	 * Requests on routes with one method and with several.
	 *
	 * @return array[]
	 */
	public function data_requests() {
		return array(
			'one method'                 => array( 'GET', '/capabilities' ),
			'two methods'                => array( 'GET', '/posts' ),
			'a read, several methods'    => array( 'GET', '/posts/%d' ),
			'an update, several methods' => array( 'PUT', '/posts/%d' ),
			'the methods alone'          => array( 'OPTIONS', '/posts/%d' ),
		);
	}

	/**
	 * @dataProvider data_requests
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 */
	public function test_a_request_counts_once( $method, $route ) {
		$this->serve( $method, sprintf( $route, $this->post_id ) );

		// This one and the one that asks.
		$this->assertSame( 98, $this->told()['remaining'] );
	}

	/**
	 * @dataProvider data_requests
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 */
	public function test_a_hundred_are_answered_and_the_next_is_told_when_to_come_back( $method, $route ) {
		$route = sprintf( $route, $this->post_id );
		for ( $sent = 1; $sent <= 100; $sent++ ) {
			$response = $this->serve( $method, $route );
			$this->assertSame( 200, $response->get_status(), "Request $sent" );
			$this->assertStringContainsString( 'GET', $response->get_headers()['Allow'], "Request $sent" );
		}

		$response = $this->serve( 'GET', '/verify' );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'rext_ai_rate_limited', $response->get_data()['code'] );
		$this->assertMatchesRegularExpression( '/^(5\d|60)$/', (string) $response->get_headers()['Retry-After'] );
	}

	public function test_the_minute_ends_though_requests_come_all_the_time() {
		foreach ( array( 0, 25, 25 ) as $seconds ) {
			$this->pass( $seconds );
			$this->serve();
		}
		$this->pass( 11 );

		$this->assertSame( 99, $this->told()['remaining'] );
	}

	public function test_the_minute_ends_with_an_object_cache_that_keeps_things_longer() {
		wp_using_ext_object_cache( true );
		$this->serve();
		$key    = 'rext_ai_window_' . md5( '127.0.0.1' );
		$stored = wp_cache_get( $key, 'transient' );
		$this->assertSame( 1, $stored['count'] );

		$stored['start'] -= 57;
		wp_cache_set( $key, $stored, 'transient' );
		$this->assertSame( 98, $this->told()['remaining'] );

		$stored['start'] -= 3;
		wp_cache_set( $key, $stored, 'transient' );
		$this->assertSame( 100, ( new Rext_AI_Auth() )->get_rate_limit_remaining() );
		$this->assertSame( 99, $this->told()['remaining'] );

		// The clock of another server of the site, or one that was put right.
		$stored['start'] = time() + HOUR_IN_SECONDS;
		wp_cache_set( $key, $stored, 'transient' );
		$this->assertSame( 99, $this->told()['remaining'] );
	}

	public function test_what_is_stored_ends_with_the_minute() {
		$this->serve();
		$timeout = '_transient_timeout_rext_ai_window_' . md5( '127.0.0.1' );
		$ends    = get_option( $timeout );
		$this->pass( 20 );

		$this->serve();

		$this->assertEqualsWithDelta( $ends - 20, get_option( $timeout ), 1 );
	}

	public function test_the_next_one_is_told_the_seconds_that_are_left() {
		$this->serve();
		$this->pass( 43 );
		for ( $sent = 2; $sent <= 100; $sent++ ) {
			$this->serve();
		}

		$request = new WP_REST_Request( 'PUT', '/rext-ai/v1/posts/' . $this->post_id );
		$request->set_header( 'X-Rext-API-Key', get_option( 'rext_ai_api_key' ) );
		$request->set_body_params( array( 'title' => 'Not now' ) );
		$title    = get_post( $this->post_id )->post_title;
		$answer   = rest_get_server()->dispatch( $request );
		$left     = $answer->get_data()['data']['retry_after'];
		$response = apply_filters( 'rest_post_dispatch', $answer, rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$this->assertEqualsWithDelta( 17, $left, 2 );
		$this->assertSame( (string) $left, $response->get_headers()['Retry-After'] );
		$this->assertArrayNotHasKey( 'Allow', $response->get_headers() );
		// Nothing is changed, and being refused doesn't make the wait longer.
		$this->assertSame( $title, get_post( $this->post_id )->post_title );
		$this->pass( 20 );
		$this->assertSame( 99, $this->told()['remaining'] );
	}

	public function test_another_plugins_answers_are_left_alone() {
		foreach ( array( (object) array( 'code' => 'slow_down' ), array( 'code' => 'slow_down' ), 'slow down', null ) as $data ) {
			$answer = new WP_REST_Response( $data, 429 );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
			$response = apply_filters( 'rest_post_dispatch', $answer, rest_get_server(), new WP_REST_Request( 'GET', '/shop/v1/orders' ) );
			$this->assertSame( array(), $response->get_headers() );
		}
	}

	public function test_a_refused_request_is_logged_once() {
		global $wpdb;
		for ( $sent = 1; $sent <= 100; $sent++ ) {
			$this->serve();
		}

		$this->serve( 'GET', '/posts/' . $this->post_id );

		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}rext_ai_logs WHERE action = 'rate_limit.exceeded'" ) );
	}

	public function test_a_wrong_key_is_refused_as_before_and_does_not_count() {
		foreach ( array(
			'rext_wrong' => 'rext_ai_invalid_key',
			''           => 'rext_ai_missing_key',
		) as $key => $code ) {
			$response = $this->serve( 'GET', '/posts/' . $this->post_id, array(), $key );
			$this->assertSame( array( 401, $code ), array( $response->get_status(), $response->get_data()['code'] ) );
			$this->assertArrayNotHasKey( 'Retry-After', $response->get_headers() );
		}
		$this->assertSame( 99, $this->told()['remaining'] );

		for ( $sent = 2; $sent <= 100; $sent++ ) {
			$this->serve();
		}
		$this->assertSame( 401, $this->serve( 'GET', '/verify', array(), 'rext_wrong' )->get_status() );
		$this->assertSame( 429, $this->serve()->get_status() );
	}

	public function test_the_key_and_the_signature_are_checked_each_time() {
		$request = new WP_REST_Request( 'GET', '/rext-ai/v1/verify' );
		$request->set_header( 'X-Rext-API-Key', get_option( 'rext_ai_api_key' ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		$request->set_header( 'X-Rext-Signature', 'wrong' );
		$request->set_header( 'X-Rext-Timestamp', (string) time() );
		$this->assertSame( 'rext_ai_invalid_signature', rest_get_server()->dispatch( $request )->get_data()['code'] );

		$request->set_header( 'X-Rext-API-Key', 'rext_wrong' );
		$this->assertSame( 'rext_ai_invalid_key', rest_get_server()->dispatch( $request )->get_data()['code'] );

		update_option( 'rext_ai_enabled', false );
		$this->assertSame( 'rext_ai_disabled', rest_get_server()->dispatch( $request )->get_data()['code'] );
	}

	public function test_each_caller_has_a_hundred() {
		$this->serve();
		$_SERVER['HTTP_X_REAL_IP'] = '203.0.113.7';
		$remaining                 = $this->told()['remaining'];
		unset( $_SERVER['HTTP_X_REAL_IP'] );

		$this->assertSame( 99, $remaining );
	}

	public function test_what_an_older_version_stored_is_left_alone() {
		set_transient( 'rext_ai_rate_' . md5( '127.0.0.1' ), 100, MINUTE_IN_SECONDS );

		$this->assertSame( 99, $this->told()['remaining'] );
	}
}
