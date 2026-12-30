<?php
/**
 * The structured data of a page that Rext AI created.
 *
 * @package Rext_AI
 */

/**
 * Tests of json_ld on PUT /pages/{id}, and of what the page prints once it is published.
 */
class Test_Rext_AI_Page_JSON_LD extends Rext_AI_Test_Case {

	const CONTENT_ID = 'c0ffee00-1111-2222-3333-444455556666';
	const META_KEY   = '_rext_ai_json_ld';

	/**
	 * The page, a draft of Rext AI's.
	 *
	 * @var int
	 */
	private $page_id;

	/**
	 * Make the page, without a user as Rext AI does.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permission( 'create_pages', true );
		wp_set_current_user( 0 );
		rext_ai()->seo = new Rext_AI_SEO();

		$response = $this->call(
			'POST',
			'/pages',
			array(
				'title'           => 'EV charger installation in Leeds',
				'content'         => '<p>We fit chargers.</p>',
				'slug'            => 'ev-charger-installation-leeds',
				'rext_content_id' => self::CONTENT_ID,
				// A create takes none.
				'json_ld'         => $this->service(),
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->page_id = $response->get_data()['id'];
	}

	/**
	 * Forget which SEO plugin a test found.
	 */
	public function tear_down() {
		parent::tear_down();
		rext_ai()->seo = new Rext_AI_SEO();
	}

	/**
	 * A Service with every key the contract names.
	 *
	 * @param array $changes Keys to replace.
	 * @return array
	 */
	private function service( $changes = array() ) {
		return array_merge(
			array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Service',
				'@id'         => 'https://kestrellane-electrical.co.uk/rext-ai/' . self::CONTENT_ID . '#rext-ai-service',
				'name'        => 'EV charger installation',
				'description' => 'Chargers fitted in Leeds & Bradford.',
				'provider'    => array(
					'@type' => 'Organization',
					'name'  => 'Kestrel Lane Electrical',
					'url'   => 'https://kestrellane-electrical.co.uk/',
				),
				'areaServed'  => array(
					array(
						'@type' => 'Place',
						'name'  => 'Leeds',
					),
					array(
						'@type' => 'Place',
						'name'  => 'Bradford',
					),
				),
			),
			$changes
		);
	}

	/**
	 * A LocalBusiness with every key the contract names.
	 *
	 * @param array $changes Keys to replace.
	 * @return array
	 */
	private function business( $changes = array() ) {
		return array_merge(
			array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Electrician',
				'@id'         => 'https://kestrellane-electrical.co.uk/rext-ai/' . self::CONTENT_ID . '#rext-ai-business',
				'name'        => 'Kestrel Lane Electrical',
				'description' => 'Electricians in Leeds.',
				'address'     => array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => '4 Kestrel Lane',
					'addressLocality' => 'Leeds',
					'postalCode'      => 'LS1 4AP',
					'addressCountry'  => 'GB',
				),
				'telephone'   => '+44 113 496 0000',
				'areaServed'  => 'United Kingdom',
			),
			$changes
		);
	}

	/**
	 * Send the page's structured data.
	 *
	 * @param mixed    $value   Value.
	 * @param array    $more    Fields that go with it.
	 * @param int|null $page_id Another page.
	 * @return WP_REST_Response
	 */
	private function send( $value, $more = array(), $page_id = null ) {
		return $this->call(
			'PUT',
			'/pages/' . ( null === $page_id ? $this->page_id : $page_id ),
			array_merge(
				array(
					'json_ld'         => $value,
					'rext_content_id' => self::CONTENT_ID,
				),
				$more
			)
		);
	}

	/**
	 * Get what is stored with a page.
	 *
	 * @param int|null $page_id Another page.
	 * @return mixed
	 */
	private function stored( $page_id = null ) {
		return get_post_meta( null === $page_id ? $this->page_id : $page_id, self::META_KEY, true );
	}

	/**
	 * Store an object and check that it was taken.
	 *
	 * @param array $value Object.
	 */
	private function store( $value ) {
		$response = $this->send( $value );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'stored', $response->get_data()['json_ld'] );
		$this->assertSame( $value, $this->stored() );
	}

	/**
	 * Get the scripts that a page prints.
	 *
	 * @param int $page_id The page.
	 * @return string[]
	 */
	private function printed( $page_id ) {
		return $this->json_ld_scripts( $this->head_of( get_permalink( $page_id ) ) );
	}

	// ========== Storing and printing ==========

	public function test_a_service_is_stored_on_the_draft_and_printed_once_the_page_is_published() {
		$this->store( $this->service() );
		$this->assertSame( array(), $this->printed( $this->page_id ) );

		wp_publish_post( $this->page_id );

		$scripts = $this->printed( $this->page_id );
		$this->assertCount( 1, $scripts );
		$this->assertSame( $this->service(), json_decode( $scripts[0], true ) );
		$this->assertStringNotContainsString( '&', $scripts[0] );
	}

	public function test_each_kind_of_business_is_taken() {
		foreach ( Rext_AI_JSON_LD::BUSINESS_TYPES as $type ) {
			$this->store( $this->business( array( '@type' => $type ) ) );
		}
		$this->assertCount( 20, Rext_AI_JSON_LD::BUSINESS_TYPES );
	}

	public function test_a_create_takes_none_and_null_deletes_it() {
		$this->assertSame( '', $this->stored() );
		$this->store( $this->service() );

		foreach ( array( 1, 2 ) as $time ) {
			$response = $this->send( null );
			$this->assertSame( 200, $response->get_status(), $time );
			$this->assertSame( 'deleted', $response->get_data()['json_ld'] );
			$this->assertFalse( metadata_exists( 'post', $this->page_id, self::META_KEY ) );
		}
	}

	public function test_sent_alone_it_changes_nothing_else_and_the_version_stays() {
		global $wpdb;
		$columns = array(
			'post_content'      => '<p>Ours.</p><iframe src="https://example.org/map"></iframe>',
			'post_modified'     => '2026-12-01 10:00:00',
			'post_modified_gmt' => '2026-12-01 10:00:00',
		);
		$wpdb->update( $wpdb->posts, $columns, array( 'ID' => $this->page_id ) );
		clean_post_cache( $this->page_id );
		$before = $this->call( 'GET', '/pages/' . $this->page_id )->get_data();

		$answer = $this->send( $this->service() )->get_data();

		$this->assertSame( $before['version'], $answer['version'] );
		$this->assertSame( '2026-12-01T10:00:00', $answer['modified_gmt'] );
		$this->assertSame( $before, $this->call( 'GET', '/pages/' . $this->page_id )->get_data() );
		$this->assertSame( $columns['post_content'], get_post( $this->page_id )->post_content );
	}

	public function test_it_goes_with_the_pages_fields_and_an_update_without_it_leaves_it() {
		$answer = $this->send( $this->service(), array( 'title' => 'EV chargers' ) )->get_data();
		$this->assertSame( 'stored', $answer['json_ld'] );
		$this->assertSame( 'EV chargers', get_post( $this->page_id )->post_title );

		$answer = $this->call(
			'PUT',
			'/pages/' . $this->page_id,
			array(
				'title'           => 'EV chargers in Leeds',
				'rext_content_id' => self::CONTENT_ID,
			)
		)->get_data();
		$this->assertArrayNotHasKey( 'json_ld', $answer );
		$this->assertSame( $this->service(), $this->stored() );
	}

	// ========== What is refused ==========

	/**
	 * Values a page doesn't take, each with a part of the reason.
	 *
	 * @return array[]
	 */
	public function refused_values() {
		$person = array(
			'@type' => 'Person',
			'name'  => 'Jonas',
		);
		$place  = array(
			'@type' => 'Place',
			'name'  => 'Leeds',
		);

		return array(
			'a rating'               => array( array( 'aggregateRating' => array( '@type' => 'AggregateRating' ) ), 'not allowed: aggregateRating' ),
			'a review'               => array( array( 'review' => array( '@type' => 'Review' ) ), 'not allowed: review' ),
			'an address of the page' => array( array( 'url' => 'https://example.org/page/' ), 'not allowed: url' ),
			'an author'              => array( array( 'author' => $person ), 'not allowed: author' ),
			'a reviewer'             => array( array( 'reviewedBy' => $person ), 'not allowed: reviewedBy' ),
			'a person as provider'   => array( array( 'provider' => $person ), 'provider.@type must be Organization' ),
			'a rating of the firm'   => array(
				array(
					'provider' => array(
						'@type'           => 'Organization',
						'aggregateRating' => 5,
					),
				),
				'provider holds a key',
			),
			'a business\'s key'      => array( array( 'telephone' => '0113 496 0000' ), 'not allowed: telephone' ),
			'an http @id'            => array( array( '@id' => 'http://example.org/#rext-ai-service' ), '@id must be an https' ),
			'an article'             => array( array( '@type' => 'Article' ), '@type must be Service' ),
			'another type'           => array( array( '@type' => 'Product' ), '@type must be Service' ),
			'a list of types'        => array( array( '@type' => array( 'Service' ) ), '@type must be Service' ),
			'no area'                => array( array( 'areaServed' => array() ), 'areaServed must be' ),
			'one area, not a list'   => array( array( 'areaServed' => $place ), 'areaServed must be' ),
			'areas by name alone'    => array( array( 'areaServed' => array( 'Leeds' ) ), 'areaServed[0] must be an object' ),
			'too many areas'         => array( array( 'areaServed' => array_fill( 0, 51, $place ) ), 'areaServed must be' ),
			'an area with more'      => array( array( 'areaServed' => array( $place + array( 'geo' => 'x' ) ) ), 'areaServed[0] holds a key' ),
		);
	}

	/**
	 * Anything else is refused whole, and what was stored stays.
	 *
	 * @dataProvider refused_values
	 *
	 * @param array  $changes Keys to replace in a Service.
	 * @param string $reason  Text the reason holds.
	 */
	public function test_anything_else_is_refused_and_the_page_stays_as_it_was( $changes, $reason ) {
		$this->store( $this->service( array( 'name' => 'Stored before' ) ) );

		$response = $this->send( $this->service( $changes ), array( 'title' => 'Not this one' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'json_ld_refused', $response->get_data()['code'] );
		$this->assertStringContainsString( $reason, $response->get_data()['reason'] );
		$this->assertSame( 'Stored before', $this->stored()['name'] );
		$this->assertSame( 'EV charger installation in Leeds', get_post( $this->page_id )->post_title );
	}

	public function test_what_isnt_an_object_and_a_value_over_20_kb_are_refused() {
		foreach ( array( 'text', 5, true, array(), array( $this->service() ) ) as $value ) {
			$response = $this->send( $value );
			$this->assertSame( 400, $response->get_status() );
			$this->assertStringContainsString( 'must be an object', $response->get_data()['reason'] );
		}
		$response = $this->send( $this->service( array( 'description' => str_repeat( 'a', 21000 ) ) ) );
		$this->assertStringContainsString( 'over 20480 bytes', $response->get_data()['reason'] );
		$this->assertSame( '', $this->stored() );
	}

	public function test_a_business_has_no_provider_and_a_post_takes_none_of_a_pages_types() {
		$response = $this->send( $this->business( array( 'provider' => array( '@type' => 'Organization' ) ) ) );
		$this->assertStringContainsString( 'not allowed: provider', $response->get_data()['reason'] );

		$post_id = self::factory()->post->create();
		foreach ( array( $this->service(), $this->business() ) as $value ) {
			$response = $this->call( 'PUT', '/posts/' . $post_id, array( 'json_ld' => $value ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertStringContainsString( '@type must be Article', $response->get_data()['reason'] );
		}
	}

	public function test_the_posts_route_holds_a_page_to_the_pages_types() {
		$body = array(
			'json_ld'         => $this->service(),
			'rext_content_id' => self::CONTENT_ID,
		);
		$this->assertSame( 200, $this->call( 'PUT', '/posts/' . $this->page_id, $body )->get_status() );
		$this->assertSame( $this->service(), $this->stored() );

		$body['json_ld'] = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Article',
		);
		$this->assertSame( 400, $this->call( 'PUT', '/posts/' . $this->page_id, $body )->get_status() );
		$this->assertSame( $this->service(), $this->stored() );
	}

	// ========== Whose page it is ==========

	public function test_only_a_draft_of_rext_ais_by_its_own_content_id_takes_it() {
		$hand_made = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 409, $this->send( $this->service(), array(), $hand_made )->get_status() );
		$this->assertSame( 409, $this->send( $this->service(), array( 'rext_content_id' => 'another' ) )->get_status() );
		$this->assertSame( 404, $this->send( $this->service(), array(), 987654 )->get_status() );

		wp_publish_post( $this->page_id );
		$this->assertSame( 409, $this->send( $this->service() )->get_status() );
		$this->assertSame( '', $this->stored() . $this->stored( $hand_made ) );

		$this->set_permission( 'create_pages', false );
		$this->assertSame( 403, $this->send( $this->service() )->get_status() );
	}

	public function test_a_page_that_somebody_changed_takes_none_with_if_version() {
		$version = $this->call( 'GET', '/pages/' . $this->page_id )->get_data()['version'];
		wp_update_post(
			array(
				'ID'         => $this->page_id,
				'post_title' => 'Ours now',
			)
		);

		$response = $this->send( $this->service(), array( 'if_version' => $version ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'page_changed', $response->get_data()['code'] );
		$this->assertSame( '', $this->stored() );
	}

	public function test_a_copy_that_somebody_made_prints_nothing() {
		$this->store( $this->service() );
		$copy = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		foreach ( get_post_meta( $this->page_id ) as $key => $values ) {
			update_post_meta( $copy, $key, wp_slash( maybe_unserialize( $values[0] ) ) );
		}
		$this->assertSame( $this->service(), $this->stored( $copy ) );

		$this->assertSame( array(), $this->printed( $copy ) );
		// The page itself prints it, whatever copies there are.
		wp_publish_post( $this->page_id );
		$this->assertCount( 1, $this->printed( $this->page_id ) );
	}

	public function test_a_page_from_before_goes_on_printing_the_article_it_has() {
		// PUT /posts/{id} took an Article for any page once, and stored no page id with it.
		$article = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Article',
			'headline' => 'About us',
		);
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $page_id, self::META_KEY, $article );

		$scripts = $this->printed( $page_id );

		$this->assertCount( 1, $scripts );
		$this->assertSame( $article, json_decode( $scripts[0], true ) );
	}

	public function test_nothing_is_printed_while_an_seo_plugin_is_active() {
		$this->store( $this->service() );
		wp_publish_post( $this->page_id );
		update_option( 'active_plugins', array( 'wordpress-seo/wp-seo.php' ) );

		$this->assertSame( array(), $this->printed( $this->page_id ) );
	}

	public function test_capabilities_reports_it() {
		$this->assertTrue( $this->call( 'GET', '/capabilities' )->get_data()['features']['page_json_ld'] );
	}
}
