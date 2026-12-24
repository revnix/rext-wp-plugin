<?php
/**
 * What the plugin's tests share.
 *
 * @package Rext_AI
 */

/**
 * Calls the plugin's REST API as Rext AI does, and reads a page's head.
 */
abstract class Rext_AI_Test_Case extends WP_UnitTestCase {

	/**
	 * Call a route with the site's key.
	 *
	 * @param string            $method HTTP method.
	 * @param string            $route  Route under the plugin's namespace.
	 * @param string|array|null $body   JSON text, or data to encode.
	 * @param string|null       $key    API key; the site's own when null.
	 * @return WP_REST_Response
	 */
	protected function call( $method, $route, $body = null, $key = null ) {
		$request = new WP_REST_Request( $method, '/rext-ai/v1' . $route );
		$request->set_header( 'X-Rext-API-Key', null === $key ? get_option( 'rext_ai_api_key' ) : $key );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Get what wp_head prints for an address.
	 *
	 * @param string $url Address on the test site.
	 * @return string
	 */
	protected function head_of( $url ) {
		$this->go_to( $url );

		return get_echo( 'do_action', array( 'wp_head' ) );
	}

	/**
	 * Get the JSON text of each JSON-LD script in some HTML.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	protected function json_ld_scripts( $html ) {
		preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $html, $found );

		return $found[1];
	}

	/**
	 * Switch one of the plugin's permissions.
	 *
	 * @param string $permission Permission name.
	 * @param bool   $allowed    Whether it is allowed.
	 */
	protected function set_permission( $permission, $allowed ) {
		update_option( 'rext_ai_permissions', array_merge( get_option( 'rext_ai_permissions' ), array( $permission => $allowed ) ) );
	}
}
