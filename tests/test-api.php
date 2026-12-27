<?php
/**
 * What the API reports about the site.
 *
 * @package Rext_AI
 */

/**
 * Tests of GET /capabilities and GET /authors.
 */
class Test_Rext_AI_API extends Rext_AI_Test_Case {

	public function test_capabilities_reports_article_json_ld() {
		$response = $this->call( 'GET', '/capabilities' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['article_json_ld'] );
		$this->assertTrue( $response->get_data()['features']['media_upload'] );
	}

	public function test_capabilities_reports_what_an_update_can_do_one_by_one() {
		$capabilities = $this->call( 'GET', '/capabilities' )->get_data();

		$this->assertTrue( $capabilities['update_author'] );
		$this->assertTrue( $capabilities['update_clears_categories'] );
		$this->assertTrue( $capabilities['update_keeps_fields'] );
	}

	public function test_authors_have_the_address_of_their_archive() {
		// The route's query is one WordPress 5.9 deprecated.
		if ( version_compare( $GLOBALS['wp_version'], '5.9', '>=' ) ) {
			$this->setExpectedDeprecated( 'WP_User_Query' );
		}
		$this->set_permalink_structure( '/%postname%/' );
		$maya = self::factory()->user->create(
			array(
				'role'          => 'author',
				'user_login'    => 'maya-login',
				'user_nicename' => 'maya-lin',
				'display_name'  => 'Maya Lin',
			)
		);

		$response = $this->call( 'GET', '/authors' );

		$this->assertSame( 200, $response->get_status() );
		$links = wp_list_pluck( $response->get_data()['data'], 'link', 'id' );
		$this->assertSame( home_url( '/author/maya-lin/' ), $links[ $maya ] );
		foreach ( $links as $id => $link ) {
			$this->assertSame( get_author_posts_url( $id ), $link );
		}
	}

	public function test_both_need_the_key() {
		foreach ( array( '/capabilities', '/authors' ) as $route ) {
			$this->assertSame( 401, $this->call( 'GET', $route, null, 'rext_wrong' )->get_status() );
		}
	}
}
