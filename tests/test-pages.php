<?php
/**
 * Pages: only ever created as drafts, and only when the site allows it.
 *
 * @package Rext_AI
 */

/**
 * Tests of POST /pages, GET /pages/{id} and the setting "Allow Rext AI to save pages".
 */
class Test_Rext_AI_Pages extends Rext_AI_Test_Case {

	/**
	 * Allow pages, and look for SEO plugins anew.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permission( 'create_pages', true );
		rext_ai()->seo = new Rext_AI_SEO();
	}

	/**
	 * Forget the SEO plugin and the form a test used.
	 */
	public function tear_down() {
		rext_ai()->seo   = new Rext_AI_SEO();
		rext_ai()->admin = null;
		$_POST           = array();
		$_REQUEST        = array();
		parent::tear_down();
	}

	/**
	 * The body of a page create, with every field of the contract but the image.
	 *
	 * @param array $changes Fields to replace.
	 * @return array
	 */
	private function page( $changes = array() ) {
		return array_merge(
			array(
				'title'           => 'Rewiring in Leeds',
				'content'         => '<p>We rewire houses.</p>',
				'slug'            => 'rewiring',
				'seo'             => array(
					'meta_title'       => 'House rewiring in Leeds',
					'meta_description' => 'What a rewire costs.',
					'focus_keyword'    => 'house rewiring',
				),
				'rext_content_id' => 'c0ffee00-1111-2222-3333-444455556666',
			),
			$changes
		);
	}

	/**
	 * Create a page and check that it was taken.
	 *
	 * @param array $changes Fields to replace.
	 * @return WP_Post
	 */
	private function create( $changes = array() ) {
		$response = $this->call( 'POST', '/pages', $this->page( $changes ) );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return get_post( $response->get_data()['id'] );
	}

	/**
	 * Get the ids of all pages, whatever their status.
	 *
	 * @return int[]
	 */
	private function page_ids() {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM $wpdb->posts WHERE post_type = 'page' ORDER BY ID" ) );
	}

	/**
	 * Send a page create and check that it is refused and leaves no page.
	 *
	 * @param array  $body   Body to send.
	 * @param int    $status HTTP status expected.
	 * @param string $code   Error code expected.
	 * @return array The answer.
	 */
	private function assert_not_created( $body, $status, $code ) {
		$before   = $this->page_ids();
		$response = $this->call( 'POST', '/pages', $body );

		$this->assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( $before, $this->page_ids() );

		return $response->get_data();
	}

	/**
	 * Make a plugin look active.
	 *
	 * @param string $file Plugin file.
	 */
	private function activate( $file ) {
		update_option( 'active_plugins', array( $file ) );
	}

	/**
	 * Make an image in the media library.
	 *
	 * @return int
	 */
	private function image() {
		return self::factory()->attachment->create_object(
			'wiring.jpg',
			0,
			array( 'post_mime_type' => 'image/jpeg' )
		);
	}

	// ========== Creating ==========

	public function test_a_page_sent_as_publish_is_a_draft_with_its_content_id_and_seo_fields() {
		$this->activate( 'wordpress-seo/wp-seo.php' );
		$image = $this->image();

		$response = $this->call(
			'POST',
			'/pages',
			$this->page(
				array(
					'status'         => 'publish',
					'featured_media' => $image,
				)
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$answer = $response->get_data();
		$page   = get_post( $answer['id'] );
		$this->assertSame(
			array(
				'success'   => true,
				'id'        => $page->ID,
				'status'    => 'draft',
				'link'      => home_url( '/?page_id=' . $page->ID ),
				'edit_link' => admin_url( 'post.php?post=' . $page->ID . '&action=edit' ),
			),
			$this->without_state( $answer )
		);
		$this->assertSame( 'page', $page->post_type );
		$this->assertSame( 'draft', $page->post_status );
		$this->assertSame( 'Rewiring in Leeds', $page->post_title );
		$this->assertSame( '<p>We rewire houses.</p>', $page->post_content );
		$this->assertSame( 'rewiring', $page->post_name );
		$this->assertSame( $image, get_post_thumbnail_id( $page ) );
		$this->assertSame( 'c0ffee00-1111-2222-3333-444455556666', get_post_meta( $page->ID, '_rext_ai_content_id', true ) );
		$this->assertSame( 'House rewiring in Leeds', get_post_meta( $page->ID, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'What a rewire costs.', get_post_meta( $page->ID, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'house rewiring', get_post_meta( $page->ID, '_yoast_wpseo_focuskw', true ) );
	}

	public function test_a_page_is_a_draft_whatever_status_is_sent() {
		foreach ( array( 'publish', 'future', 'private', 'pending', 'inherit', 'trash', 'auto-draft', '', 1, array( 'publish' ) ) as $at => $status ) {
			$page = $this->create(
				array(
					'rext_content_id' => 'page-' . $at,
					'status'          => $status,
					'post_status'     => $status,
					'scheduled_date'  => '2020-01-01T00:00:00Z',
				)
			);
			$this->assertSame( 'draft', $page->post_status );
			$this->assertSame( '0000-00-00 00:00:00', $page->post_date_gmt );
		}
	}

	public function test_a_status_in_the_address_changes_nothing() {
		$request = new WP_REST_Request( 'POST', '/rext-ai/v1/pages' );
		$request->set_header( 'X-Rext-API-Key', get_option( 'rext_ai_api_key' ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_query_params(
			array(
				'status' => 'publish',
				'id'     => self::factory()->post->create(),
			)
		);
		$request->set_body( wp_json_encode( $this->page() ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'draft', get_post_status( $response->get_data()['id'] ) );
	}

	public function test_only_the_fields_of_the_contract_are_taken() {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$term   = self::factory()->category->create();

		$page = $this->create(
			array(
				'ID'            => $parent,
				'id'            => $parent,
				'author'        => $other,
				'post_author'   => $other,
				'author_email'  => get_userdata( $other )->user_email,
				'password'      => 'secret',
				'post_password' => 'secret',
				'parent'        => $parent,
				'post_parent'   => $parent,
				'menu_order'    => 7,
				'template'      => 'full-width.php',
				'page_template' => 'full-width.php',
				'type'          => 'post',
				'post_type'     => 'post',
				'excerpt'       => 'An excerpt',
				'date'          => '2020-01-01T00:00:00Z',
				'post_date'     => '2020-01-01 00:00:00',
				'categories'    => array( $term, 'A new category' ),
				'tags'          => array( 'a-tag' ),
				'meta'          => array( '_wp_page_template' => 'full-width.php' ),
				'meta_input'    => array( '_wp_page_template' => 'full-width.php' ),
			)
		);

		$this->assertNotSame( $parent, $page->ID );
		$this->assertSame( 'page', $page->post_type );
		$this->assertNotSame( $other, (int) $page->post_author );
		$this->assertLessThanOrEqual( $admin, (int) $page->post_author );
		$this->assertGreaterThan( 0, (int) $page->post_author );
		$this->assertSame( '', $page->post_password );
		$this->assertSame( 0, $page->post_parent );
		$this->assertSame( 0, $page->menu_order );
		$this->assertSame( '', $page->post_excerpt );
		$this->assertStringStartsNotWith( '2020', $page->post_date );
		$this->assertSame( '', get_post_meta( $page->ID, '_wp_page_template', true ) );
		$this->assertSame( array(), wp_get_object_terms( $page->ID, array( 'category', 'post_tag' ) ) );
		$this->assertFalse( get_term_by( 'name', 'A new category', 'category' ) );
	}

	public function test_text_is_cleaned_as_a_posts_is_and_its_backslashes_stay() {
		$block = '<!-- wp:acme/note {"text":"a \u0022quoted\u0022 word"} -->' . "\n<p>C:\\Users\\sam</p>\n<!-- /wp:acme/note -->";

		$page = $this->create(
			array(
				'title'   => 'Fuses <script>alert(1)</script>& C:\boards',
				'content' => $block . '<script>alert(1)</script><p onclick="x()">Safe</p>',
				'slug'    => 'Fuse Boards / Leeds',
			)
		);

		$this->assertSame( sanitize_title( 'Fuse Boards / Leeds' ), $page->post_name );
		$this->assertSame( 'Fuses & C:\boards', html_entity_decode( $page->post_title ) );
		$this->assertStringContainsString( '\u0022quoted\u0022', $page->post_content );
		$this->assertStringContainsString( 'C:\Users\sam', $page->post_content );
		$this->assertStringNotContainsString( '<script', $page->post_content );
		$this->assertStringNotContainsString( 'onclick', $page->post_content );
	}

	public function test_scripts_are_removed_even_when_an_administrator_is_signed_in() {
		// WordPress's own filter lets an administrator save scripts.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$page = $this->create( array( 'content' => '<p>Safe</p><script>alert(1)</script>' ) );

		$this->assertStringNotContainsString( '<script', $page->post_content );
	}

	public function test_a_site_without_an_seo_plugin_still_gets_the_page() {
		$page = $this->create();

		$this->assertSame( '', get_post_meta( $page->ID, '_yoast_wpseo_title', true ) );
	}

	public function test_empty_optional_fields_are_taken_as_absent() {
		$this->activate( 'wordpress-seo/wp-seo.php' );

		$page = $this->create(
			array(
				'slug'           => null,
				'featured_media' => 0,
				'seo'            => array(
					'meta_title'       => 'Kept',
					'meta_description' => null,
				),
			)
		);

		$this->assertSame( 'Kept', get_post_meta( $page->ID, '_yoast_wpseo_title', true ) );
		$this->assertFalse( metadata_exists( 'post', $page->ID, '_yoast_wpseo_metadesc' ) );
		$this->assertFalse( has_post_thumbnail( $page ) );
		$this->create(
			array(
				'rext_content_id' => 'another',
				'seo'             => null,
				'featured_media'  => null,
			)
		);
	}

	public function test_wrong_fields_are_refused_before_anything_is_written() {
		$post = self::factory()->post->create();

		$this->assert_not_created( $this->page( array( 'title' => '' ) ), 400, 'missing_title' );
		$this->assert_not_created( $this->page( array( 'title' => '<b></b>' ) ), 400, 'missing_title' );
		$this->assert_not_created( $this->page( array( 'rext_content_id' => null ) ), 400, 'missing_content_id' );
		$this->assert_not_created( $this->page( array( 'rext_content_id' => ' ' ) ), 400, 'missing_content_id' );
		$this->assert_not_created( array(), 400, 'missing_title' );

		$wrong = array(
			array( 'title' => array( 'x' ) ),
			array( 'content' => array( 'x' ) ),
			array( 'slug' => 5 ),
			array( 'rext_content_id' => array( 'x' ) ),
			array( 'featured_media' => 'wiring.jpg' ),
			array( 'featured_media' => -1 ),
			array( 'featured_media' => 999999 ),
			array( 'featured_media' => $post ),
			array( 'seo' => 'House rewiring' ),
			array( 'seo' => array( 'canonical_url' => array( 'x' ) ) ),
		);
		foreach ( $wrong as $change ) {
			$answer = $this->assert_not_created( $this->page( $change ), 400, 'invalid_field' );
			$this->assertStringContainsString( key( $change ), $answer['message'] );
		}
	}

	// ========== Failing half way ==========

	public function test_failing_seo_fields_leave_no_page() {
		// All in One SEO keeps its fields in a table of its own, which this site doesn't have.
		$this->activate( 'all-in-one-seo-pack/all_in_one_seo_pack.php' );

		$answer = $this->assert_not_created( $this->page(), 500, 'page_not_saved' );

		$this->assertStringContainsString( 'nothing was added', $answer['message'] );
		$logs = Rext_AI_Logger::get_logs();
		$this->assertStringContainsString( 'AIOSEO posts table not found', wp_json_encode( $logs ) );
	}

	public function test_an_seo_field_that_is_not_stored_leaves_no_page() {
		$this->activate( 'wordpress-seo/wp-seo.php' );
		$this->refuse_meta( '_yoast_wpseo_title' );

		$this->assert_not_created( $this->page(), 500, 'page_not_saved' );
	}

	public function test_seo_values_a_plugin_leaves_out_or_changes_are_no_failure() {
		$this->activate( 'wordpress-seo/wp-seo.php' );
		// Yoast SEO doesn't store a value that is its default.
		$this->refuse_meta( '_yoast_wpseo_meta-robots-noindex' );
		add_filter( 'sanitize_post_meta__yoast_wpseo_title', 'strtoupper' );

		$page = $this->create(
			array(
				'seo' => array(
					'meta_title'     => 'House rewiring',
					'robots_noindex' => '0',
					'canonical_url'  => '',
				),
			)
		);

		$this->assertSame( 'HOUSE REWIRING', get_post_meta( $page->ID, '_yoast_wpseo_title', true ) );
	}

	public function test_a_failing_image_leaves_no_page() {
		$this->refuse_meta( '_thumbnail_id' );

		$this->assert_not_created( $this->page( array( 'featured_media' => $this->image() ) ), 500, 'page_not_saved' );
	}

	/**
	 * Make WordPress fail to save one meta key.
	 *
	 * @param string $key Meta key.
	 */
	private function refuse_meta( $key ) {
		add_filter(
			'update_post_metadata',
			function ( $check, $post_id, $meta_key ) use ( $key ) {
				return $key === $meta_key ? false : $check;
			},
			10,
			3
		);
	}

	public function test_a_page_another_plugin_publishes_or_strips_of_its_content_id_is_removed() {
		$publish = function ( $data ) {
			$data['post_status'] = 'publish';
			return $data;
		};
		add_filter( 'wp_insert_post_data', $publish );
		$this->assert_not_created( $this->page(), 500, 'page_not_saved' );
		remove_filter( 'wp_insert_post_data', $publish );

		add_action(
			'save_post_page',
			function ( $page_id ) {
				delete_post_meta( $page_id, '_rext_ai_content_id' );
			}
		);
		$this->assert_not_created( $this->page(), 500, 'page_not_saved' );
	}

	public function test_another_plugins_crash_while_saving_leaves_no_page_and_touches_no_other() {
		$earlier = $this->create( array( 'rext_content_id' => 'earlier' ) );
		$crash   = function () {
			throw new Error( 'Call to a member function on null in /srv/site/wp-content/plugins/other.php' );
		};

		// In the order WordPress runs them, from before the first of the page's meta is written.
		foreach ( array( 'update_post_metadata', 'add_post_metadata', 'added_post_meta', 'transition_post_status', 'save_post_page', 'wp_insert_post' ) as $hook ) {
			add_filter( $hook, $crash );
			$answer = $this->assert_not_created( $this->page(), 500, 'page_not_saved' );
			remove_filter( $hook, $crash );

			$this->assertStringContainsString( 'nothing was added', $answer['message'], $hook );
			$this->assertStringNotContainsString( '/srv/site', $answer['message'] );
		}

		$this->assertSame( 'draft', get_post_status( $earlier->ID ) );
	}

	public function test_a_page_that_cannot_be_removed_is_named_in_the_answer() {
		$this->activate( 'all-in-one-seo-pack/all_in_one_seo_pack.php' );
		add_filter( 'pre_delete_post', '__return_false' );

		$response = $this->call( 'POST', '/pages', $this->page() );

		$this->assertSame( 500, $response->get_status() );
		$ids  = $this->page_ids();
		$left = end( $ids );
		$this->assertStringContainsString( 'ID ' . $left, $response->get_data()['message'] );
		$this->assertSame( 'draft', get_post_status( $left ) );
		$this->assertSame( $this->page()['rext_content_id'], get_post_meta( $left, '_rext_ai_content_id', true ) );
	}

	// ========== The setting ==========

	public function test_with_the_setting_off_a_page_create_answers_403_and_makes_nothing() {
		$this->set_permission( 'create_pages', false );

		$this->assert_not_created( $this->page( array( 'status' => 'publish' ) ), 403, 'pages_not_allowed' );
		$this->assert_not_created( array(), 403, 'pages_not_allowed' );
	}

	public function test_with_the_setting_off_a_page_update_through_posts_answers_403_and_changes_nothing() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'About us',
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'           => $page_id,
				'post_content' => 'Changed, so there is a revision.',
			)
		);
		$revisions = wp_get_post_revisions( $page_id );
		$this->assertNotEmpty( $revisions );
		$this->set_permission( 'create_pages', false );
		$before = get_post( $page_id, ARRAY_A );
		$bodies = array(
			array(
				'title'          => 'Taken over',
				'status'         => 'publish',
				'featured_image' => $this->image(),
			),
			array( 'json_ld' => null ),
		);

		foreach ( array( $page_id, reset( $revisions )->ID ) as $id ) {
			foreach ( $bodies as $body ) {
				$response = $this->call( 'PUT', '/posts/' . $id, $body );
				$this->assertSame( 403, $response->get_status() );
				$this->assertSame( 'pages_not_allowed', $response->get_data()['code'] );
			}
		}

		$this->assertSame( $before, get_post( $page_id, ARRAY_A ) );
		$this->assertFalse( has_post_thumbnail( $page_id ) );
	}

	public function test_a_site_that_updated_from_an_older_version_has_the_setting_off() {
		$permissions = get_option( 'rext_ai_permissions' );
		unset( $permissions['create_pages'] );
		update_option( 'rext_ai_permissions', $permissions );

		$this->assert_not_created( $this->page(), 403, 'pages_not_allowed' );
		$answer = $this->call( 'GET', '/capabilities' )->get_data();
		$this->assertTrue( $answer['features']['pages'] );
		$this->assertFalse( $answer['permissions']['create_pages'] );
		$this->assertTrue( $answer['permissions']['create_posts'] );
	}

	public function test_a_fresh_install_reports_pages_as_supported_and_not_allowed_and_publishes_posts() {
		delete_option( 'rext_ai_permissions' );
		rext_ai()->activate();

		$answer = $this->call( 'GET', '/capabilities' )->get_data();
		$this->assertTrue( $answer['features']['pages'] );
		$this->assertSame(
			array(
				'create_posts'      => true,
				'edit_posts'        => true,
				'delete_posts'      => false,
				'upload_media'      => true,
				'manage_categories' => true,
				'manage_tags'       => true,
				'create_pages'      => false,
			),
			$answer['permissions']
		);

		$created = $this->call(
			'POST',
			'/posts',
			array(
				'title'  => 'Worm bins',
				'status' => 'publish',
				'tags'   => array( 'worms' ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$post_id = $created->get_data()['data']['id'];
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'post', get_post_type( $post_id ) );
		$this->assertTrue( has_tag( 'worms', $post_id ) );

		$updated = $this->call( 'PUT', '/posts/' . $post_id, array( 'title' => 'Worm bins at home' ) );
		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( 'Worm bins at home', get_the_title( $post_id ) );
	}

	public function test_capabilities_follow_the_setting() {
		$this->assertTrue( $this->call( 'GET', '/capabilities' )->get_data()['permissions']['create_pages'] );
	}

	public function test_the_settings_page_switches_it_on_and_off() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once REXT_AI_PLUGIN_DIR . 'admin/class-rext-ai-admin.php';
		$this->set_permission( 'create_pages', false );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		rext_ai()->admin = new Rext_AI_Admin();

		$html = get_echo( array( rext_ai()->admin, 'render_settings_page' ) );
		$this->assertStringContainsString( 'Allow Rext AI to save pages', $html );
		$this->assertSame( 0, preg_match( '/name="rext_ai_permissions\[create_pages\]"[^>]*checked/', $html ) );

		$_POST    = array(
			'submit'              => 'Save Settings',
			'rext_ai_enabled'     => '1',
			'rext_ai_nonce'       => wp_create_nonce( 'rext_ai_settings_nonce' ),
			'rext_ai_permissions' => array( 'create_pages' => '1' ),
		);
		$_REQUEST = $_POST;
		$html     = get_echo( array( rext_ai()->admin, 'render_settings_page' ) );
		$this->assertSame( 1, preg_match( '/name="rext_ai_permissions\[create_pages\]"[^>]*checked/', $html ) );
		$this->assertTrue( get_option( 'rext_ai_permissions' )['create_pages'] );

		unset( $_POST['rext_ai_permissions'] );
		get_echo( array( rext_ai()->admin, 'render_settings_page' ) );
		$this->assertFalse( get_option( 'rext_ai_permissions' )['create_pages'] );
	}

	// ========== Reading ==========

	public function test_a_page_can_be_read_with_the_setting_off() {
		$page = $this->create();
		$this->set_permission( 'create_pages', false );

		$response = $this->call( 'GET', '/pages/' . $page->ID );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'success'         => true,
				'id'              => $page->ID,
				'status'          => 'draft',
				'link'            => home_url( '/?page_id=' . $page->ID ),
				'post_type'       => 'page',
				'rext_content_id' => 'c0ffee00-1111-2222-3333-444455556666',
			),
			$this->without_state( $response->get_data() )
		);

		wp_publish_post( $page->ID );
		$this->assertSame( 'publish', $this->call( 'GET', '/pages/' . $page->ID )->get_data()['status'] );
	}

	public function test_a_page_rext_ai_did_not_make_shows_no_more_than_the_contract() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'private',
				'post_title'   => 'Staff only',
				'post_content' => 'The safe is behind the clock.',
			)
		);

		$answer = $this->call( 'GET', '/pages/' . $page_id )->get_data();

		$this->assertSame( array( 'success', 'id', 'status', 'link', 'post_type', 'rext_content_id', 'modified_gmt', 'version' ), array_keys( $answer ) );
		$this->assertSame( '', $answer['rext_content_id'] );
	}

	public function test_a_page_in_the_trash_is_told_as_that_until_it_is_deleted() {
		$page_id = $this->create()->ID;
		wp_trash_post( $page_id );

		$response = $this->call( 'GET', '/pages/' . $page_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'trash', $response->get_data()['status'] );
		$this->assertSame( $page_id, $response->get_data()['id'] );

		wp_untrash_post( $page_id );
		$this->assertSame( 'draft', $this->call( 'GET', '/pages/' . $page_id )->get_data()['status'] );
		wp_delete_post( $page_id, true );
		$this->assertSame( 404, $this->call( 'GET', '/pages/' . $page_id )->get_status() );
	}

	public function test_a_scheduled_page_says_when_it_goes_live_and_no_other_does() {
		update_option( 'timezone_string', 'Asia/Karachi' );
		$next    = (int) gmdate( 'Y' ) + 1;
		$page_id = $this->create()->ID;
		$this->assertArrayNotHasKey( 'date_gmt', $this->call( 'GET', '/pages/' . $page_id )->get_data() );

		wp_update_post(
			array(
				'ID'          => $page_id,
				'post_status' => 'future',
				'edit_date'   => true,
				'post_date'   => "$next-01-14 14:00:00",
			)
		);
		$answer = $this->call( 'GET', '/pages/' . $page_id )->get_data();

		$this->assertSame( 'future', $answer['status'] );
		$this->assertSame( "$next-01-14T09:00:00", $answer['date_gmt'] );
	}

	public function test_what_is_not_a_page_is_not_found() {
		$deleted = $this->create()->ID;
		wp_delete_post( $deleted, true );
		$page = $this->create()->ID;
		wp_update_post(
			array(
				'ID'           => $page,
				'post_content' => 'Changed, so there is a revision.',
			)
		);
		$revisions = wp_get_post_revisions( $page );
		$post      = self::factory()->post->create();

		// WordPress's get_post( 0 ) gives the current post.
		$GLOBALS['post'] = get_post( $page );
		$ids             = array( $deleted, reset( $revisions )->ID, $post, $this->image(), 0, 999999 );
		foreach ( $ids as $id ) {
			$response = $this->call( 'GET', '/pages/' . $id );
			$this->assertSame( 404, $response->get_status(), "ID $id" );
			$this->assertSame( 'page_not_found', $response->get_data()['code'] );
		}
		unset( $GLOBALS['post'] );
	}

	public function test_both_routes_need_the_key() {
		$page = $this->create();

		$this->assertSame( 401, $this->call( 'POST', '/pages', $this->page(), 'rext_wrong' )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/pages/' . $page->ID, null, 'rext_wrong' )->get_status() );
		update_option( 'rext_ai_enabled', 0 );
		$this->assertSame( 503, $this->call( 'POST', '/pages', $this->page() )->get_status() );
	}

	// ========== The content id ==========

	public function test_the_content_id_is_neither_shown_nor_taken_by_wordpresss_own_api() {
		$page = $this->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$read = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $page->ID );
		$read->set_param( 'context', 'edit' );
		$response = rest_get_server()->dispatch( $read );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( $this->page()['rext_content_id'], wp_json_encode( $response->get_data() ) );

		$write = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page->ID );
		$write->set_body_params( array( 'meta' => array( '_rext_ai_content_id' => 'another' ) ) );
		rest_get_server()->dispatch( $write );
		$this->assertSame( $this->page()['rext_content_id'], get_post_meta( $page->ID, '_rext_ai_content_id', true ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $page->ID, '_rext_ai_content_id' ) );
	}

	public function test_pages_stay_out_of_the_list_of_posts() {
		$before = $this->call( 'GET', '/posts' )->get_data();
		$this->create();

		$this->assertSame( $before, $this->call( 'GET', '/posts' )->get_data() );
	}
}
