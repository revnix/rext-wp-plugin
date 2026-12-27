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
			$response->get_data()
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
			$response->get_data()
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
