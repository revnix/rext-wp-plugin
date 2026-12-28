<?php
/**
 * The activity log tells of a refusal only where a request met one, and of each wrong key or signature.
 *
 * @package Rext_AI
 */

/**
 * Tests through WordPress's own REST server, up to the Allow header, for which it asks every method of a route.
 */
class Test_Rext_AI_Log_Refusals extends Rext_AI_Test_Case {

	/**
	 * Start with an empty log, no deletes, and a server of its own: its hooks go after each test.
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->set_permission( 'delete_posts', false );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}rext_ai_logs" );
	}

	/**
	 * Leave no server to the other tests.
	 */
	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Requests, what they are answered and what the log says of refusals.
	 *
	 * @return array[]
	 */
	public function data_requests() {
		$wrong   = array( 'X-Rext-API-Key' => 'rext_wrong' );
		$all     = 'GET, POST, PUT, PATCH';
		$signed  = array(
			'X-Rext-Signature' => 'wrong',
			'X-Rext-Timestamp' => (string) time(),
		);
		$expired = array( 'X-Rext-Timestamp' => '1' ) + $signed;

		return array(
			'a read'                             => array( 'GET', array(), null, 200, $all, array() ),
			'an update'                          => array( 'PUT', array(), null, 200, $all, array() ),
			'the methods alone'                  => array( 'OPTIONS', array(), null, 200, $all, array() ),
			'a delete that is not allowed'       => array( 'DELETE', array(), null, 403, $all, array( 'Permission denied {"permission":"delete_posts"}' ) ),
			'an update that is not allowed'      => array( 'PUT', array(), 'edit_posts', 403, 'GET', array( 'Permission denied {"permission":"edit_posts"}' ) ),
			'a wrong key'                        => array( 'GET', $wrong, null, 401, null, array( 'Authentication failed: Invalid API key {"key_prefix":"rext_wrong..."}' ) ),
			'a wrong key for the methods alone'  => array( 'OPTIONS', $wrong, null, 200, null, array( 'Authentication failed: Invalid API key {"key_prefix":"rext_wrong..."}' ) ),
			'no key for the methods alone'       => array( 'OPTIONS', array( 'X-Rext-API-Key' => '' ), null, 200, null, array() ),
			'a wrong signature for them'         => array( 'OPTIONS', $signed, null, 200, null, array( 'Invalid request signature' ) ),
			'an old signature for them'          => array( 'OPTIONS', $expired, null, 200, null, array( 'Request signature timestamp expired' ) ),
			'no key'                             => array( 'GET', array( 'X-Rext-API-Key' => '' ), null, 401, null, array( 'Authentication failed: No API key provided' ) ),
			'a wrong signature'                  => array( 'GET', $signed, null, 401, null, array( 'Invalid request signature' ) ),
			'a signature that is too old'        => array( 'GET', $expired, null, 401, null, array( 'Request signature timestamp expired' ) ),
			'the plugin switched off'            => array( 'GET', array(), 'off', 503, null, array( 'Authentication attempt while plugin disabled' ) ),
		);
	}

	/**
	 * @dataProvider data_requests
	 *
	 * @param string      $method  HTTP method.
	 * @param array       $headers Headers besides the site's own key.
	 * @param string|null $not     A permission to take away, or "off" for the plugin.
	 * @param int         $status  Status of the answer.
	 * @param string|null $allow   Its Allow header.
	 * @param string[]    $lines   Warnings in the log.
	 */
	public function test_the_log_has_one_line_for_a_refusal_and_none_without( $method, $headers, $not, $status, $allow, $lines ) {
		global $wpdb;
		if ( 'off' === $not ) {
			update_option( 'rext_ai_enabled', false );
		} elseif ( $not ) {
			$this->set_permission( $not, false );
		}
		$request = new WP_REST_Request( $method, '/rext-ai/v1/posts/' . self::factory()->post->create() );
		foreach ( $headers + array( 'X-Rext-API-Key' => get_option( 'rext_ai_api_key' ) ) as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$server = rest_get_server();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );

		$this->assertSame( array( $status, $allow ), array( $response->get_status(), $response->get_headers()['Allow'] ?? null ) );
		$logged = array();
		foreach ( $wpdb->get_results( "SELECT message, data FROM {$wpdb->prefix}rext_ai_logs WHERE level = 'warning'" ) as $row ) {
			$logged[] = 0 === strpos( $row->message, 'Request signature' ) ? $row->message : trim( $row->message . ' ' . $row->data );
		}
		$this->assertSame( $lines, $logged );
	}

	public function test_a_request_over_the_limit_is_logged_when_it_is_refused() {
		global $wpdb;
		set_transient(
			'rext_ai_window_' . md5( '127.0.0.1' ),
			array(
				'count' => 100,
				'start' => time(),
			),
			MINUTE_IN_SECONDS
		);
		$server = rest_get_server();
		$lines  = array();
		foreach ( array( 'OPTIONS', 'GET' ) as $method ) {
			$request = new WP_REST_Request( $method, '/rext-ai/v1/posts/' . self::factory()->post->create() );
			$request->set_header( 'X-Rext-API-Key', get_option( 'rext_ai_api_key' ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
			apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
			$lines[] = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}rext_ai_logs WHERE message = 'Rate limit exceeded'" );
		}

		$this->assertSame( array( '0', '1' ), $lines );
	}

	public function test_with_debugging_on_a_request_that_gets_in_is_logged_once() {
		global $wpdb;
		$request = new WP_REST_Request( 'GET', '/rext-ai/v1/posts/' . self::factory()->post->create() );
		$request->set_header( 'X-Rext-API-Key', get_option( 'rext_ai_api_key' ) );
		$server = rest_get_server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );

		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}rext_ai_logs WHERE message = 'Authentication successful'" ) );
	}
}
