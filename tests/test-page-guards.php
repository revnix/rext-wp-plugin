<?php
/**
 * Pages: Rext AI changes only its own drafts, deletes none, and makes one page for a content id.
 *
 * @package Rext_AI
 */

/**
 * Tests of PUT and DELETE on /pages/{id} and on a page's /posts/{id}, and of a repeated POST /pages.
 */
class Test_Rext_AI_Page_Guards extends Rext_AI_Test_Case {

	const CONTENT_ID = 'c0ffee00-1111-2222-3333-444455556666';
	const EMBED      = '<p>Ours.</p><iframe src="https://example.org/map"></iframe>';

	/**
	 * Make All in One SEO's table. Not in a test: it would commit what the test wrote.
	 */
	public static function set_up_before_class() {
		global $wpdb;
		parent::set_up_before_class();
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}aioseo_posts (id bigint NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint, title text, description text, keyphrases longtext, canonical_url text, robots_noindex tinyint, robots_nofollow tinyint, created datetime, updated datetime)" );
	}

	/**
	 * Drop it.
	 */
	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( "DROP TABLE {$wpdb->prefix}aioseo_posts" );
		parent::tear_down_after_class();
	}

	/**
	 * Allow pages and deletes, and act without a user as Rext AI does.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permission( 'create_pages', true );
		$this->set_permission( 'delete_posts', true );
		wp_set_current_user( 0 );
		rext_ai()->seo   = new Rext_AI_SEO();
		rext_ai()->pages = new Rext_AI_Pages();
	}

	/**
	 * Forget what a test put in the plugin's place.
	 */
	public function tear_down() {
		parent::tear_down();
		rext_ai()->seo   = new Rext_AI_SEO();
		rext_ai()->pages = new Rext_AI_Pages();
	}

	/**
	 * Send a page create.
	 *
	 * @param array $changes Fields to replace.
	 * @return WP_REST_Response
	 */
	private function post_page( $changes = array() ) {
		return $this->call(
			'POST',
			'/pages',
			array_merge(
				array(
					'title'           => 'Rewiring in Leeds',
					'content'         => '<p>We rewire houses.</p>',
					'slug'            => 'rewiring',
					'rext_content_id' => self::CONTENT_ID,
				),
				$changes
			)
		);
	}

	/**
	 * Create a page of Rext AI's.
	 *
	 * @param array $changes Fields to replace.
	 * @return int
	 */
	private function own_page( $changes = array() ) {
		$response = $this->post_page( $changes );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return $response->get_data()['id'];
	}

	/**
	 * Make a page as the site's people do.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	private function hand_made_page( $status = 'draft' ) {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'About us',
				'post_status' => $status,
			)
		);
	}

	/**
	 * Copy a page with all its meta, as the plugins that duplicate pages do.
	 *
	 * @param int $page_id The page.
	 * @return int
	 */
	private function copy_of( $page_id ) {
		$copy = $this->hand_made_page();
		foreach ( get_post_meta( $page_id ) as $key => $values ) {
			update_post_meta( $copy, $key, wp_slash( maybe_unserialize( $values[0] ) ) );
		}

		return $copy;
	}

	/**
	 * Change a page's columns past WordPress.
	 *
	 * @param int   $page_id The page.
	 * @param array $fields  Columns.
	 */
	private function store( $page_id, $fields ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $page_id ) );
		clean_post_cache( $page_id );
	}

	/**
	 * Get all of a page: its row, its meta and its terms.
	 *
	 * @param int $page_id The page.
	 * @return array
	 */
	private function all_of( $page_id ) {
		global $wpdb;
		clean_post_cache( $page_id );

		return array(
			$wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $page_id ), ARRAY_A ),
			$wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM $wpdb->postmeta WHERE post_id = %d ORDER BY meta_id", $page_id ), ARRAY_A ),
			wp_get_object_terms( $page_id, array( 'category', 'post_tag' ), array( 'fields' => 'ids' ) ),
		);
	}

	/**
	 * Get the pages that Rext AI may not change, with the content id a request would name.
	 *
	 * @return array[] By what they are: the page's ID and the content id.
	 */
	private function other_pages() {
		$pages = array();
		foreach ( array( 'publish', 'future', 'private', 'pending', 'trash' ) as $status ) {
			$pages[ 'ours, ' . $status ] = array( $this->own_page( array( 'rext_content_id' => 'of-' . $status ) ), 'of-' . $status );
			$this->store(
				$pages[ 'ours, ' . $status ][0],
				array(
					'post_status'   => $status,
					'post_date'     => '2030-01-01 00:00:00',
					'post_date_gmt' => '2030-01-01 00:00:00',
				)
			);
		}
		$pages['made by hand, a draft'] = array( $this->hand_made_page(), self::CONTENT_ID );
		$pages['made by hand, live']    = array( $this->hand_made_page( 'publish' ), self::CONTENT_ID );
		$pages['a copy of ours']        = array( $this->copy_of( $this->own_page( array( 'rext_content_id' => 'copied' ) ) ), 'copied' );

		return $pages;
	}

	/**
	 * Check that an answer refuses a page, by a code.
	 *
	 * @param WP_REST_Response $response The answer.
	 * @param string           $what     What was tried.
	 * @param string           $code     Code expected.
	 */
	private function assert_refused( $response, $what, $code = 'page_not_rext_ai_draft' ) {
		$this->assertSame( 409, $response->get_status(), $what . ' ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'], $what );
		$this->assertFalse( $response->get_data()['success'] );
		$this->assertNotEmpty( $response->get_data()['message'] );
	}

	// ========== Updating ==========

	public function test_a_draft_of_rext_ais_takes_an_update() {
		update_option( 'active_plugins', array( 'wordpress-seo/wp-seo.php' ) );
		$image = self::factory()->attachment->create_object( 'wiring.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$id    = $this->own_page();

		$response = $this->call(
			'PUT',
			'/pages/' . $id,
			array(
				'title'           => 'Rewiring C:\in Leeds',
				'content'         => '<p>New \n text.</p><script>alert(1)</script>',
				'slug'            => 'Rewiring Leeds',
				'featured_media'  => $image,
				'seo'             => array( 'meta_title' => 'House rewiring' ),
				'rext_content_id' => self::CONTENT_ID,
			)
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'success'   => true,
				'id'        => $id,
				'status'    => 'draft',
				'link'      => home_url( '/?page_id=' . $id ),
				'edit_link' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			),
			$this->without_state( $response->get_data() )
		);
		$page = get_post( $id );
		$this->assertSame( 'Rewiring C:\in Leeds', $page->post_title );
		$this->assertStringStartsWith( '<p>New \n text.</p>', $page->post_content );
		$this->assertStringNotContainsString( '<script', $page->post_content );
		$this->assertSame( 'rewiring-leeds', $page->post_name );
		$this->assertSame( $image, get_post_thumbnail_id( $id ) );
		$this->assertSame( 'House rewiring', get_post_meta( $id, '_yoast_wpseo_title', true ) );

		$this->call(
			'PUT',
			'/pages/' . $id,
			array(
				'featured_media'  => 0,
				'rext_content_id' => self::CONTENT_ID,
			)
		);
		$this->assertFalse( has_post_thumbnail( $id ) );
	}

	public function test_an_update_leaves_what_it_does_not_name() {
		$id = $this->own_page();
		$this->store( $id, array( 'post_content' => self::EMBED ) );
		list( $before ) = $this->all_of( $id );

		foreach ( array( '/pages/', '/posts/' ) as $at => $route ) {
			$response = $this->call(
				'PUT',
				$route . $id,
				array(
					'title'           => 'Title ' . $at,
					'content'         => null,
					'featured_media'  => null,
					'rext_content_id' => self::CONTENT_ID,
				)
			);
			$this->assertSame( 200, $response->get_status() );
			list( $after ) = $this->all_of( $id );
			$this->assertSame( 'Title ' . $at, $after['post_title'] );
			$changing = array_flip( array( 'post_title', 'post_modified', 'post_modified_gmt' ) );
			$this->assertSame( array_diff_key( $before, $changing ), array_diff_key( $after, $changing ) );
		}
	}

	public function test_a_page_stays_a_draft_whatever_an_update_sends() {
		$id = $this->own_page();

		foreach ( array( '/pages/', '/posts/' ) as $route ) {
			foreach ( array( 'publish', 'future', 'private', 'pending' ) as $status ) {
				$response = $this->call(
					'PUT',
					$route . $id,
					array(
						'title'           => 'Rewiring',
						'status'          => $status,
						'scheduled_date'  => '2030-01-01T00:00:00Z',
						'rext_content_id' => self::CONTENT_ID,
					)
				);
				$this->assertSame( 200, $response->get_status() );
				$this->assertSame( 'draft', get_post_status( $id ), $route . $status );
				$this->assertSame( '0000-00-00 00:00:00', get_post( $id )->post_date_gmt );
			}
		}
	}

	public function test_the_pages_route_takes_no_more_than_a_create() {
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$id    = $this->own_page();
		list( $before, , $terms ) = $this->all_of( $id );

		$this->call(
			'PUT',
			'/pages/' . $id,
			array(
				'excerpt'         => 'An excerpt',
				'author'          => $other,
				'update_author'   => $other,
				'categories'      => array( self::factory()->category->create() ),
				'tags'            => array( 'a-tag' ),
				'json_ld'         => null,
				'rext_content_id' => self::CONTENT_ID,
			)
		);

		list( $after, , $terms_after ) = $this->all_of( $id );
		$changing = array_flip( array( 'post_modified', 'post_modified_gmt' ) );
		$this->assertSame( array_diff_key( $before, $changing ), array_diff_key( $after, $changing ) );
		$this->assertSame( $terms, $terms_after );
	}

	public function test_any_other_page_answers_409_to_an_update_and_stays_as_it_is() {
		foreach ( $this->other_pages() as $what => list( $id, $content_id ) ) {
			$before = $this->all_of( $id );
			foreach ( array( '/pages/', '/posts/' ) as $route ) {
				$body = array(
					'title'           => 'Taken over',
					'content'         => 'Taken over',
					'status'          => 'publish',
					'seo'             => array( 'meta_title' => 'Taken over' ),
					'tags'            => array( 'taken' ),
					'featured_image'  => 0,
					'rext_content_id' => $content_id,
				);
				$this->assert_refused( $this->call( 'PUT', $route . $id, $body ), $what . $route );
				$this->assert_refused( $this->call( 'PUT', $route . $id, array( 'title' => 'Taken over' ) ), $what . $route );
			}
			$this->assert_refused(
				$this->call(
					'PUT',
					'/posts/' . $id,
					array(
						'json_ld'         => null,
						'rext_content_id' => $content_id,
					)
				),
				$what
			);
			$this->assertSame( $before, $this->all_of( $id ), $what );
		}
	}

	public function test_an_update_has_to_name_the_pages_own_content_id() {
		$id     = $this->own_page();
		$before = $this->all_of( $id );

		foreach ( array( '/pages/', '/posts/' ) as $route ) {
			foreach ( array( 'another', strtoupper( self::CONTENT_ID ), '', null, true, array( self::CONTENT_ID ) ) as $content_id ) {
				$body = array(
					'title'           => 'Taken over',
					'rext_content_id' => $content_id,
				);
				$this->assert_refused( $this->call( 'PUT', $route . $id, $body ), wp_json_encode( $content_id ) );
			}
			$this->assert_refused( $this->call( 'PUT', $route . $id, array( 'title' => 'Taken over' ) ), 'none' );
		}
		$this->assertSame( $before, $this->all_of( $id ) );

		// One without a stored content id isn't ours either, whatever is named.
		delete_post_meta( $id, '_rext_ai_content_id' );
		$this->assert_refused(
			$this->call(
				'PUT',
				'/pages/' . $id,
				array(
					'title'           => 'Taken over',
					'rext_content_id' => '',
				)
			),
			'none stored'
		);
	}

	public function test_a_revision_of_a_page_answers_409() {
		$id = $this->own_page();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Changed, so there is a revision.',
			)
		);
		$revisions = wp_get_post_revisions( $id );
		$revision  = reset( $revisions )->ID;

		$this->assert_refused(
			$this->call(
				'PUT',
				'/posts/' . $revision,
				array(
					'tags'            => array( 'taken' ),
					'rext_content_id' => self::CONTENT_ID,
				)
			),
			'PUT'
		);
		$this->assert_refused( $this->call( 'DELETE', '/posts/' . $revision ), 'DELETE' );
		$this->assertNotNull( get_post( $revision ) );
	}

	public function test_wrong_fields_of_an_update_are_refused_before_anything_is_written() {
		$id     = $this->own_page();
		$before = $this->all_of( $id );
		$wrong  = array(
			array( 'title' => array( 'x' ) ),
			array( 'title' => ' ' ),
			array( 'content' => array( 'x' ) ),
			array( 'slug' => 5 ),
			array( 'featured_media' => 999999 ),
			array( 'featured_media' => 'wiring.jpg' ),
			array( 'seo' => 'House rewiring' ),
			array( 'seo' => array( 'canonical_url' => array( 'x' ) ) ),
		);

		foreach ( $wrong as $change ) {
			$body = $change + array(
				'title'           => 'New',
				'rext_content_id' => self::CONTENT_ID,
			);
			$this->assertSame( 400, $this->call( 'PUT', '/pages/' . $id, $body )->get_status(), wp_json_encode( $change ) );
		}

		$this->assertSame( $before, $this->all_of( $id ) );
	}

	public function test_what_is_not_a_page_is_not_found_by_the_pages_routes() {
		$post = self::factory()->post->create();
		update_post_meta( $post, '_rext_ai_content_id', self::CONTENT_ID );
		update_post_meta( $post, '_rext_ai_page_id', $post );
		$GLOBALS['post'] = get_post( $this->own_page() );

		foreach ( array( $post, 0, 999999 ) as $id ) {
			foreach ( array( 'PUT', 'DELETE' ) as $method ) {
				$response = $this->call( $method, '/pages/' . $id, array( 'rext_content_id' => self::CONTENT_ID ) );
				$this->assertSame( 404, $response->get_status() );
				$this->assertSame( 'page_not_found', $response->get_data()['code'] );
			}
		}
		unset( $GLOBALS['post'] );
		$this->assertSame( 'publish', get_post_status( $post ) );
	}

	public function test_an_id_in_the_body_does_not_replace_the_one_in_the_address() {
		$ours  = $this->own_page();
		$other = $this->own_page( array( 'rext_content_id' => 'other' ) );

		$this->call(
			'PUT',
			'/pages/' . $ours,
			array(
				'id'              => $other,
				'title'           => 'New',
				'rext_content_id' => self::CONTENT_ID,
			)
		);

		$this->assertSame( 'New', get_post( $ours )->post_title );
		$this->assertSame( 'Rewiring in Leeds', get_post( $other )->post_title );
	}

	// ========== Changed on the site meanwhile ==========

	/**
	 * Read a page's version.
	 *
	 * @param int $page_id The page.
	 * @return string
	 */
	private function version( $page_id ) {
		return $this->call( 'GET', '/pages/' . $page_id )->get_data()['version'];
	}

	/**
	 * Send an update of every field that asks for a version of the page.
	 *
	 * @param int   $page_id The page.
	 * @param mixed $version Version.
	 * @return WP_REST_Response
	 */
	private function update_if( $page_id, $version ) {
		return $this->call(
			'PUT',
			'/pages/' . $page_id,
			array(
				'title'           => 'New title & more',
				'content'         => '<p>New text.</p><script>alert(1)</script>',
				'slug'            => 'new',
				'seo'             => array( 'meta_title' => 'New' ),
				'featured_media'  => 0,
				'rext_content_id' => self::CONTENT_ID,
				'if_version'      => $version,
			)
		);
	}

	/**
	 * What the site's people can change of what an update writes, without the page being saved or with it.
	 *
	 * @return array[]
	 */
	public function data_changes_on_the_site() {
		$save = function ( $fields ) {
			return function ( $id ) use ( $fields ) {
				wp_update_post( array( 'ID' => $id ) + $fields );
			};
		};
		$meta = function ( $key ) {
			return function ( $id ) use ( $key ) {
				update_post_meta( $id, $key, 'Theirs' );
			};
		};

		return array(
			'the title'              => array( $save( array( 'post_title' => 'Theirs' ) ) ),
			'the text'               => array( $save( array( 'post_content' => 'Theirs' ) ) ),
			'the web address'        => array( $save( array( 'post_name' => 'theirs' ) ) ),
			'the image'              => array(
				function ( $id ) {
					set_post_thumbnail( $id, self::factory()->attachment->create_object( 'theirs.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) ) );
				},
			),
			'the search title'       => array( $meta( '_yoast_wpseo_title' ) ),
			'the search description' => array( $meta( '_yoast_wpseo_metadesc' ) ),
			'the focus keyword'      => array( $meta( '_yoast_wpseo_focuskw' ) ),
			'the canonical address'  => array( $meta( '_yoast_wpseo_canonical' ) ),
			'noindex'                => array( $meta( '_yoast_wpseo_meta-robots-noindex' ) ),
			'nofollow'               => array( $meta( '_yoast_wpseo_meta-robots-nofollow' ) ),
			'by another request'     => array(
				function ( $id ) {
					global $wpdb;
					get_post( $id );
					$wpdb->update( $wpdb->posts, array( 'post_title' => 'Theirs' ), array( 'ID' => $id ) );
				},
			),
			'meta, another request'  => array(
				function ( $id ) {
					global $wpdb;
					get_post_meta( $id );
					$wpdb->update(
						$wpdb->postmeta,
						array( 'meta_value' => 'Theirs' ),
						array(
							'post_id'  => $id,
							'meta_key' => '_yoast_wpseo_title',
						)
					);
				},
			),
		);
	}

	/**
	 * @dataProvider data_changes_on_the_site
	 *
	 * @param callable $change Changes the page with this ID.
	 */
	public function test_a_page_somebody_worked_on_answers_409_and_keeps_their_work( $change ) {
		update_option( 'active_plugins', array( 'wordpress-seo/wp-seo.php' ) );
		$id   = $this->own_page( array( 'seo' => array( 'meta_title' => 'Ours' ) ) );
		$read = $this->version( $id );
		$change( $id );

		$response = $this->update_if( $id, $read );

		$this->assert_refused( $response, 'PUT', 'page_changed' );
		$before = $this->all_of( $id );
		$this->assertNotSame( 'New title & more', $before[0]['post_title'] );
		$this->assertStringContainsString( 'Theirs', wp_json_encode( $before ) . ( has_post_thumbnail( $id ) ? 'Theirs' : '' ) . ( 'theirs' === $before[0]['post_name'] ? 'Theirs' : '' ) );
		// With what is there now, so that nothing has to be read again.
		$now = $this->call( 'GET', '/pages/' . $id )->get_data();
		$this->assertSame( $now['version'], $response->get_data()['version'] );
		$this->assertSame( $now['modified_gmt'], $response->get_data()['modified_gmt'] );

		$this->assertSame( 200, $this->update_if( $id, $response->get_data()['version'] )->get_status() );
		$this->assertSame( 'New title &amp; more', get_post( $id )->post_title );
	}

	public function test_each_answer_has_the_version_the_next_update_asks_for() {
		update_option( 'active_plugins', array( 'wordpress-seo/wp-seo.php' ) );
		// What the site makes of a value as it stores it isn't somebody else's change.
		add_filter( 'sanitize_post_meta__yoast_wpseo_title', 'strtoupper' );
		$shout = function ( $fields ) {
			$fields['post_content'] .= '<p>Added by the site.</p>';
			return $fields;
		};
		add_filter( 'wp_insert_post_data', $shout );

		$created = $this->post_page()->get_data();
		$id      = $created['id'];
		$this->assertSame( $created['version'], $this->version( $id ) );
		$this->assertSame( $created['version'], $this->post_page()->get_data()['version'] );

		$updated = $this->update_if( $id, $created['version'] );
		$this->assertSame( 200, $updated->get_status() );
		$this->assertNotSame( $created['version'], $updated->get_data()['version'] );
		$this->assertSame( $updated->get_data()['version'], $this->version( $id ) );
		$this->assertSame( 200, $this->update_if( $id, $updated->get_data()['version'] )->get_status() );
	}

	/**
	 * The SEO plugins, by their main file, and none.
	 *
	 * @return array[]
	 */
	public function data_seo_plugins() {
		return array(
			'none'           => array( null ),
			'Yoast SEO'      => array( 'wordpress-seo/wp-seo.php' ),
			'Rank Math'      => array( 'seo-by-rank-math/rank-math.php' ),
			'All in One SEO' => array( 'all-in-one-seo-pack/all_in_one_seo_pack.php' ),
			'SEOPress'       => array( 'wp-seopress/seopress.php' ),
		);
	}

	/**
	 * @dataProvider data_seo_plugins
	 *
	 * @param string|null $file The plugin's main file.
	 */
	public function test_with_each_seo_plugin_a_write_answers_the_version_the_next_read_gives( $file ) {
		update_option( 'active_plugins', array_filter( array( $file ) ) );
		// Yoast SEO and SEOPress keep each robots setting by itself, the others a list of words.
		$apart = in_array( $file, array( 'wordpress-seo/wp-seo.php', 'wp-seopress/seopress.php' ), true );
		$seo   = function ( $text ) use ( $apart ) {
			$robots = $apart
				? array(
					'robots_noindex'  => 'one' === $text ? '' : '1',
					'robots_nofollow' => 'one' === $text ? '' : '1',
				)
				: array( 'robots' => 'one' === $text ? 'noindex' : 'noindex, nofollow' );

			return $robots + array(
				'meta_title'       => 'Title & "' . $text . '" \\d',
				'meta_description' => 'Description <b>' . $text . "</b>\n more",
				'focus_keyword'    => 'keyword ' . $text,
				'canonical_url'    => 'https://example.org/' . $text . '?a=1&b=2',
			);
		};

		$created = $this->post_page( array( 'seo' => $seo( 'one' ) ) )->get_data();
		$id      = $created['id'];
		$this->assertSame( $created['version'], $this->version( $id ) );

		$version = $created['version'];
		foreach ( array_keys( $seo( 'two' ) ) as $name ) {
			$updated = $this->call(
				'PUT',
				'/pages/' . $id,
				array(
					'seo'             => array( $name => $seo( 'two' )[ $name ] ),
					'rext_content_id' => self::CONTENT_ID,
					'if_version'      => $version,
				)
			);
			$this->assertSame( 200, $updated->get_status() );
			$this->assertSame( $updated->get_data()['version'], $this->version( $id ), $name );
			// Each is in it, where there is a plugin to keep them.
			$this->assertSame( null === $file, $version === $updated->get_data()['version'], $name );
			$version = $updated->get_data()['version'];
		}
	}

	/**
	 * What each SEO plugin stores for robots when nobody chose anything, and when somebody did.
	 *
	 * @return array[]
	 */
	public function data_robots() {
		return array(
			'Yoast SEO' => array( 'wordpress-seo/wp-seo.php', '_yoast_wpseo_meta-robots-noindex', '0', '1' ),
			'Rank Math' => array( 'seo-by-rank-math/rank-math.php', 'rank_math_robots', array( 'index' ), array( 'noindex' ) ),
			'SEOPress'  => array( 'wp-seopress/seopress.php', '_seopress_robots_index', '', 'yes' ),
		);
	}

	/**
	 * @dataProvider data_robots
	 *
	 * @param string $file    The plugin's main file.
	 * @param string $key     The meta key.
	 * @param mixed  $nothing What a save without a choice stores.
	 * @param mixed  $chosen  What somebody's "keep it out of search engines" stores.
	 */
	public function test_robots_count_once_somebody_chose_them( $file, $key, $nothing, $chosen ) {
		update_option( 'active_plugins', array( $file ) );
		$id   = $this->own_page();
		$read = $this->version( $id );

		update_post_meta( $id, $key, $nothing );
		$this->assertSame( $read, $this->version( $id ) );

		update_post_meta( $id, $key, $chosen );
		$this->assert_refused( $this->update_if( $id, $read ), 'PUT', 'page_changed' );
	}

	/**
	 * Let another request save the page while WordPress works on ours, up to its last filter.
	 *
	 * @param int   $page_id The page.
	 * @param array $fields  What the other request writes.
	 */
	private function meanwhile( $page_id, $fields ) {
		add_filter(
			'wp_insert_post_data',
			function ( $data ) use ( $page_id, $fields ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $page_id ) );
				return $data;
			},
			PHP_INT_MAX
		);
	}

	public function test_an_edit_saved_while_the_update_runs_is_not_written_over() {
		$id   = $this->own_page();
		$read = $this->version( $id );
		$this->meanwhile( $id, array( 'post_content' => 'The client rewrote it.' ) );

		$response = $this->update_if( $id, $read );

		$this->assert_refused( $response, 'PUT', 'page_changed' );
		$this->assertSame( 'The client rewrote it.', $this->all_of( $id )[0]['post_content'] );
		$this->assertSame( 'Rewiring in Leeds', $this->all_of( $id )[0]['post_title'] );
		$this->assertSame( $this->version( $id ), $response->get_data()['version'] );
	}

	public function test_a_page_published_while_the_update_runs_stays_as_it_is() {
		$id = $this->own_page();
		$this->meanwhile( $id, array( 'post_status' => 'publish' ) );

		$this->assert_refused(
			$this->call(
				'PUT',
				'/pages/' . $id,
				array(
					'title'           => 'New title',
					'rext_content_id' => self::CONTENT_ID,
				)
			),
			'live meanwhile'
		);
		$this->assertSame( array( 'publish', 'Rewiring in Leeds' ), array( $this->all_of( $id )[0]['post_status'], $this->all_of( $id )[0]['post_title'] ) );
	}

	public function test_a_refused_update_touches_no_other_page() {
		// WordPress takes a slug from a page in the trash that has it.
		$trashed = $this->hand_made_page();
		$this->store(
			$trashed,
			array(
				'post_status' => 'trash',
				'post_name'   => 'new',
			)
		);
		$id = $this->own_page();

		$this->assert_refused( $this->update_if( $id, 'another' ), 'PUT', 'page_changed' );

		$this->assertSame( 'new', $this->all_of( $trashed )[0]['post_name'] );
	}

	public function test_another_plugins_failure_is_not_taken_for_a_changed_page() {
		$id    = $this->own_page();
		$crash = function () {
			throw new RuntimeException( 'theirs' );
		};
		add_action( 'pre_post_update', $crash );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'theirs' );
		$this->update_if( $id, $this->version( $id ) );
	}

	public function test_a_save_that_an_update_cannot_write_over_leaves_the_version() {
		$id   = $this->own_page();
		$read = $this->version( $id );
		$date = $this->call( 'GET', '/pages/' . $id )->get_data()['modified_gmt'];

		$this->store( $id, array( 'post_modified_gmt' => '2030-01-01 10:00:00' ) );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_excerpt' => 'Theirs',
				'menu_order'   => 3,
			)
		);
		update_post_meta( $id, '_wp_page_template', 'full-width.php' );
		$this->store( $id, array( 'post_modified_gmt' => '2030-01-01 10:00:00' ) );

		$this->assertSame( $read, $this->version( $id ) );
		$this->assertNotSame( $date, $this->call( 'GET', '/pages/' . $id )->get_data()['modified_gmt'] );
		$this->assertSame( 200, $this->update_if( $id, $read )->get_status() );
		$this->assertSame( 'Theirs', get_post( $id )->post_excerpt );
		$this->assertSame( 'full-width.php', get_post_meta( $id, '_wp_page_template', true ) );
	}

	public function test_a_version_never_seen_never_fits_and_an_empty_one_is_a_wrong_field() {
		$id     = $this->own_page();
		$before = $this->all_of( $id );
		$real   = $this->version( $id );

		foreach ( array( str_repeat( '0', 32 ), strtoupper( $real ), $real . ' ', substr( $real, 1 ), 'x', ' ', '0' ) as $version ) {
			$this->assert_refused( $this->update_if( $id, $version ), $version, 'page_changed' );
		}
		foreach ( array( null, '', false, true, 0, 1, array(), array( $real ) ) as $version ) {
			$response = $this->update_if( $id, $version );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $version ) );
			$this->assertSame( 'invalid_field', $response->get_data()['code'] );
			$this->assertStringContainsString( 'if_version', $response->get_data()['message'] );
		}
		$this->assertSame( $before, $this->all_of( $id ) );
	}

	public function test_the_version_lets_nobody_past_the_other_guards() {
		$id   = $this->own_page();
		$read = $this->version( $id );
		$this->store( $id, array( 'post_status' => 'publish' ) );

		$this->assert_refused( $this->update_if( $id, $read ), 'live' );
	}

	public function test_a_new_draft_has_a_date_in_gmt_and_an_update_moves_it() {
		// Where GMT and the site's time differ. WordPress leaves the date in GMT of a new draft empty.
		update_option( 'timezone_string', 'Asia/Karachi' );
		$created = $this->post_page()->get_data();
		$this->assertSame( '0000-00-00 00:00:00', get_post( $created['id'] )->post_modified_gmt );
		$this->assertLessThan( 60, abs( time() - strtotime( $created['modified_gmt'] . 'Z' ) ) );

		$this->store(
			$created['id'],
			array(
				'post_modified'     => '2025-01-01 05:00:00',
				'post_modified_gmt' => '2025-01-01 00:00:00',
			)
		);
		$this->assertSame( '2025-01-01T00:00:00', $this->call( 'GET', '/pages/' . $created['id'] )->get_data()['modified_gmt'] );
		$updated = $this->update_if( $created['id'], $created['version'] )->get_data();
		$this->assertLessThan( 60, abs( time() - strtotime( $updated['modified_gmt'] . 'Z' ) ) );
	}

	// ========== Trashing ==========

	public function test_a_draft_of_rext_ais_goes_to_the_trash_whole() {
		foreach ( array( '/pages/%d', '/posts/%d', '/posts/%d?force' ) as $at => $route ) {
			$id = $this->own_page( array( 'rext_content_id' => 'trash-' . $at ) );
			$this->store( $id, array( 'post_content' => self::EMBED ) );
			$force = false !== strpos( $route, '?force' );

			$response = $this->call( 'DELETE', sprintf( str_replace( '?force', '', $route ), $id ), $force ? array( 'force' => true ) : null );

			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertTrue( $response->get_data()['success'] );
			$this->assertTrue( $response->get_data()['trashed'] );
			clean_post_cache( $id );
			$this->assertSame( 'trash', get_post_status( $id ), $route );
			// An embed the site's people added is still there.
			$this->assertSame( self::EMBED, $this->all_of( $id )[0]['post_content'] );

			wp_untrash_post( $id );
			$this->assertSame( 'rewiring', get_post( $id )->post_name );
		}
	}

	public function test_any_other_page_answers_409_to_a_delete_and_stays_as_it_is() {
		foreach ( $this->other_pages() as $what => list( $id ) ) {
			$before = $this->all_of( $id );
			$this->assert_refused( $this->call( 'DELETE', '/pages/' . $id ), $what );
			$this->assert_refused( $this->call( 'DELETE', '/posts/' . $id ), $what );
			$this->assert_refused( $this->call( 'DELETE', '/posts/' . $id, array( 'force' => true ) ), $what );
			$this->assertSame( $before, $this->all_of( $id ), $what );
		}
	}

	public function test_a_site_without_a_trash_keeps_the_page() {
		$id              = $this->own_page();
		$before          = $this->all_of( $id );
		rext_ai()->pages = new class() extends Rext_AI_Pages {
			/**
			 * As with EMPTY_TRASH_DAYS at 0, which a running WordPress can't be given.
			 */
			protected function has_trash() {
				return false;
			}
		};

		$this->assert_refused( $this->call( 'DELETE', '/pages/' . $id ), 'pages', 'trash_is_off' );
		$this->assert_refused( $this->call( 'DELETE', '/posts/' . $id, array( 'force' => true ) ), 'posts', 'trash_is_off' );
		$this->assertSame( $before, $this->all_of( $id ) );
	}

	public function test_a_page_another_plugin_keeps_out_of_the_trash_is_told() {
		$id = $this->own_page();
		add_filter( 'pre_trash_post', '__return_true' );

		$response = $this->call( 'DELETE', '/pages/' . $id );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'delete_failed', $response->get_data()['code'] );
	}

	public function test_with_the_setting_off_no_page_is_changed() {
		$id   = $this->own_page();
		$hand = $this->hand_made_page();
		$this->set_permission( 'create_pages', false );
		$before = $this->all_of( $id );

		foreach ( array( '/pages/', '/posts/' ) as $route ) {
			foreach ( array( 'PUT', 'DELETE' ) as $method ) {
				$body = array(
					'title'           => 'New',
					'rext_content_id' => self::CONTENT_ID,
				);
				foreach ( array( $id, $hand ) as $page_id ) {
					$response = $this->call( $method, $route . $page_id, $body );
					$this->assertSame( 403, $response->get_status(), $method . $route );
					$this->assertSame( 'pages_not_allowed', $response->get_data()['code'] );
				}
			}
		}
		$this->assertSame( $before, $this->all_of( $id ) );
	}

	// ========== A create sent again ==========

	public function test_a_repeated_create_answers_with_the_draft_that_is_there() {
		$id = $this->own_page();
		$this->store( $id, array( 'post_content' => self::EMBED ) );
		$before = $this->all_of( $id );

		$response = $this->post_page(
			array(
				'title'   => 'Another title',
				'content' => 'Another text',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'success'   => true,
				'id'        => $id,
				'status'    => 'draft',
				'link'      => home_url( '/?page_id=' . $id ),
				'edit_link' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
				'existing'  => true,
			),
			$this->without_state( $response->get_data() )
		);
		$this->assertSame( $before, $this->all_of( $id ) );
	}

	public function test_the_newest_of_two_drafts_is_the_answer() {
		$this->own_page();
		$second = $this->own_page( array( 'rext_content_id' => 'second' ) );
		update_post_meta( $second, '_rext_ai_content_id', self::CONTENT_ID );

		$this->assertSame( $second, $this->post_page()->get_data()['id'] );
	}

	public function test_a_page_that_is_not_a_draft_of_rext_ais_does_not_count() {
		$ids = array();
		foreach ( $this->other_pages() as $what => list( $id, $content_id ) ) {
			if ( 'a copy of ours' === $what ) {
				// The page it was copied from is out of the way.
				wp_trash_post( get_post_meta( $id, '_rext_ai_page_id', true ) );
			}
			$response = $this->post_page( array( 'rext_content_id' => $content_id ) );
			if ( 0 === strpos( $what, 'made by hand' ) && in_array( $response->get_data()['id'], $ids, true ) ) {
				// The second one finds the draft that the first one made.
				continue;
			}
			$this->assertSame( 201, $response->get_status(), $what );
			$this->assertNotSame( $id, $response->get_data()['id'], $what );
			$ids[] = $response->get_data()['id'];
		}
	}

	public function test_a_page_left_half_made_does_not_count() {
		$id = $this->own_page();
		delete_post_meta( $id, '_rext_ai_page_id' );

		$this->assertSame( 201, $this->post_page()->get_status() );
	}

	public function test_another_content_id_makes_another_page() {
		$this->assertNotSame( $this->own_page( array( 'rext_content_id' => 'ABC' ) ), $this->own_page( array( 'rext_content_id' => 'abc' ) ) );
		$this->assertNotSame( $this->own_page( array( 'rext_content_id' => 'a\b' ) ), $this->own_page( array( 'rext_content_id' => 'ab' ) ) );
		$this->assertSame( 200, $this->post_page( array( 'rext_content_id' => 'a\b' ) )->get_status() );
	}

	public function test_two_creates_at_once_do_not_make_two_pages() {
		global $wpdb;
		$quick = new class() extends Rext_AI_Pages {
			/**
			 * No waiting in a test.
			 *
			 * @var int
			 */
			protected $lock_seconds = 0;
		};

		rext_ai()->pages = $quick;
		// Another request, by a connection of its own, is making the page.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = 'rext_ai_' . md5( DB_NAME . $wpdb->prefix . self::CONTENT_ID );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) );

		$this->assert_refused( $this->post_page(), 'busy', 'page_being_saved' );
		$this->own_page( array( 'rext_content_id' => 'another' ) );

		$other->query( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		$this->own_page();
		// Ours is let go as well, also after an answer with the page that was there.
		$this->post_page();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK( %s )', $name ) ) );
		$other->close();
	}

	public function test_a_database_without_locks_still_gets_the_page() {
		$filter = function ( $query ) {
			return str_replace( array( 'GET_LOCK(', 'RELEASE_LOCK(' ), 'NO_SUCH_LOCK(', $query );
		};
		add_filter( 'query', $filter );

		$this->own_page();
		$this->assertSame( 200, $this->post_page()->get_status() );
	}

	public function test_capabilities_reports_the_guards() {
		$this->assertTrue( $this->call( 'GET', '/capabilities' )->get_data()['features']['page_guards'] );
	}

	// ========== Posts ==========

	public function test_posts_go_on_as_before() {
		// Made before Rext AI sent a content id with a post.
		$id = $this->call(
			'POST',
			'/posts',
			array(
				'title'  => 'Worm bins',
				'status' => 'draft',
			)
		)->get_data()['data']['id'];
		$this->assertSame( '', get_post_meta( $id, '_rext_ai_content_id', true ) );

		$this->assertSame( 200, $this->call( 'PUT', '/posts/' . $id, array( 'content' => '<p>A follow-up.</p>' ) )->get_status() );
		$this->assertSame( '<p>A follow-up.</p>', get_post( $id )->post_content );
		$response = $this->call(
			'PUT',
			'/posts/' . $id,
			array(
				'title'           => 'Worm bins at home',
				'status'          => 'publish',
				'rext_content_id' => 'any',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', get_post_status( $id ) );
		// A live one still takes an update, and two creates with one content id still make two.
		$this->assertSame( 200, $this->call( 'PUT', '/posts/' . $id, array( 'title' => 'Live' ) )->get_status() );
		$this->assertSame( 'Live', get_post( $id )->post_title );

		$this->assertSame(
			array(
				'success' => true,
				'message' => 'Post moved to trash.',
			),
			$this->call( 'DELETE', '/posts/' . $id )->get_data()
		);
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertSame(
			array(
				'success' => true,
				'message' => 'Post permanently deleted.',
			),
			$this->call( 'DELETE', '/posts/' . $id, array( 'force' => true ) )->get_data()
		);
		$this->assertNull( get_post( $id ) );
	}
}
