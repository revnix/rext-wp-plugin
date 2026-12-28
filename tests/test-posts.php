<?php
/**
 * An update's author and categories: what changes, and what stays as it is.
 *
 * @package Rext_AI
 */

/**
 * Tests of PUT /posts/{id} through the REST API.
 */
class Test_Rext_AI_Posts extends Rext_AI_Test_Case {

	/**
	 * The author the post has.
	 *
	 * @var int
	 */
	private $maya;

	/**
	 * Another author of the site.
	 *
	 * @var int
	 */
	private $jonas;

	/**
	 * A published post of Maya's.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Make the authors and the post.
	 */
	public function set_up() {
		parent::set_up();
		// As in a request of Rext AI's: no user, so WordPress filters what is saved.
		wp_set_current_user( 0 );
		$this->maya    = $this->make_user( 'author', 'Maya Lin' );
		$this->jonas   = $this->make_user( 'author', 'Jonas Beck' );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Worm bins',
				'post_author' => $this->maya,
			)
		);
	}

	/**
	 * Make a user of the site.
	 *
	 * @param string $role Role.
	 * @param string $name Display name.
	 * @return int
	 */
	private function make_user( $role, $name ) {
		return self::factory()->user->create(
			array(
				'role'         => $role,
				'display_name' => $name,
			)
		);
	}

	/**
	 * Send an update and check that it was taken.
	 *
	 * @param array $body Fields.
	 * @return array The post as answered.
	 */
	private function update( $body ) {
		$response = $this->call( 'PUT', '/posts/' . $this->post_id, $body );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return $response->get_data()['data'];
	}

	/**
	 * Get the post's row as the database has it.
	 *
	 * @param string[] $without Columns to leave out.
	 * @return array
	 */
	private function row( $without = array() ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $this->post_id ), ARRAY_A );

		return array_diff_key( $row, array_flip( $without ) );
	}

	/**
	 * Get the names of the post's categories.
	 *
	 * @return string[]
	 */
	private function categories() {
		return wp_get_post_categories( $this->post_id, array( 'fields' => 'names' ) );
	}

	/**
	 * Check that an update leaves the post with Maya, and says so.
	 *
	 * @param array $body Fields.
	 */
	private function assert_author_stays( $body ) {
		$users = count_users()['total_users'];

		$answer = $this->update( $body );

		$this->assertSame(
			array(
				'id'   => $this->maya,
				'name' => 'Maya Lin',
			),
			$answer['author'],
			wp_json_encode( $body )
		);
		$this->assertSame( (string) $this->maya, $this->row()['post_author'], wp_json_encode( $body ) );
		$this->assertSame( $users, count_users()['total_users'] );
	}

	// ========== The author ==========

	public function test_an_update_that_names_another_author_credits_them_and_answers_with_them() {
		foreach ( array( $this->jonas, (string) $this->maya ) as $author ) {
			$answer = $this->update( array( 'update_author' => $author ) );

			$this->assertSame( (int) $author, $answer['author']['id'] );
			$this->assertSame( get_userdata( $author )->display_name, $answer['author']['name'] );
			$this->assertSame( (string) $author, $this->row()['post_author'] );
		}
	}

	public function test_every_role_that_can_write_posts_can_be_the_author() {
		foreach ( array( 'contributor', 'author', 'editor', 'administrator' ) as $role ) {
			$user = $this->make_user( $role, 'A ' . $role );
			$this->assertSame( $user, $this->update( array( 'update_author' => $user ) )['author']['id'] );
		}
	}

	public function test_the_author_changes_together_with_other_fields() {
		$answer = $this->update(
			array(
				'title'         => 'Worm bins at home',
				'update_author' => $this->jonas,
			)
		);

		$this->assertSame( 'Worm bins at home', $answer['title'] );
		$this->assertSame( $this->jonas, $answer['author']['id'] );
	}

	public function test_the_author_stays_when_none_is_named() {
		$this->assert_author_stays( array( 'title' => 'Worm bins' ) );
		foreach ( array( null, '', 0, '0', false, array() ) as $none ) {
			$this->assert_author_stays( array( 'update_author' => $none ) );
		}
	}

	public function test_the_author_stays_when_the_site_has_no_such_author() {
		$reader = $this->make_user( 'subscriber', 'A reader' );
		// intval() makes 1, the administrator, of true and of a list.
		foreach ( array( 999999, -$this->jonas, $reader, true, array( $this->jonas ), $this->jonas . 'th', $this->jonas + 0.5, 'Jonas Beck', get_userdata( $this->jonas )->user_email ) as $nobody ) {
			$this->assert_author_stays( array( 'update_author' => $nobody ) );
		}
	}

	public function test_the_author_fields_rext_ai_always_sent_change_nothing() {
		// They come with every update, with an author nobody may have changed.
		$this->assert_author_stays(
			array(
				'title'        => 'Worm bins',
				'content'      => '<p>Text.</p>',
				'status'       => 'publish',
				'author'       => $this->jonas,
				'post_author'  => $this->jonas,
				'author_email' => get_userdata( $this->jonas )->user_email,
			)
		);
	}

	public function test_a_network_user_who_is_no_member_of_the_site_is_not_its_author() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network of sites.' );
		}
		$elsewhere = $this->make_user( 'editor', 'Editor elsewhere' );
		$super     = $this->make_user( 'editor', 'Super admin' );
		grant_super_admin( $super );
		foreach ( array( $elsewhere, $super ) as $user ) {
			remove_user_from_blog( $user, get_current_blog_id() );
			$this->assert_author_stays( array( 'update_author' => $user ) );
		}

		add_user_to_blog( get_current_blog_id(), $elsewhere, 'author' );
		$this->assertSame( $elsewhere, $this->update( array( 'update_author' => $elsewhere ) )['author']['id'] );
	}

	public function test_the_author_needs_the_permission_to_edit_posts() {
		$this->set_permission( 'edit_posts', false );

		$response = $this->call( 'PUT', '/posts/' . $this->post_id, array( 'update_author' => $this->jonas ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( (string) $this->maya, $this->row()['post_author'] );
	}

	public function test_the_log_holds_no_email_address() {
		global $wpdb;
		$this->update( array( 'update_author' => $this->jonas ) );
		$this->update( array( 'update_author' => get_userdata( $this->maya )->user_email ) );

		$log = wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}rext_ai_logs" ) );

		$this->assertStringContainsString( 'Author not changed', $log );
		$this->assertStringNotContainsString( '@', $log );
	}

	// ========== The categories ==========

	public function test_an_empty_list_takes_the_categories_away_and_leaves_the_default_one() {
		$soil = self::factory()->category->create( array( 'name' => 'Soil' ) );
		$home = self::factory()->category->create( array( 'name' => 'Unfiled' ) );
		update_option( 'default_category', $home );
		wp_set_post_categories( $this->post_id, array( $soil ) );

		$answer = $this->update( array( 'categories' => array() ) );

		$this->assertSame( array( 'Unfiled' ), $this->categories() );
		$this->assertSame( array( 'Unfiled' ), wp_list_pluck( $answer['categories'], 'name' ) );
	}

	public function test_the_categories_stay_without_a_list() {
		$soil = self::factory()->category->create( array( 'name' => 'Soil' ) );
		wp_set_post_categories( $this->post_id, array( $soil ) );

		// The last one names a category the site doesn't have, which is not the same as naming none.
		foreach ( array( array( 'title' => 'Worm bins' ), array( 'update_author' => $this->jonas ), array( 'categories' => null ), array( 'categories' => array( 999999 ) ) ) as $body ) {
			$answer = $this->update( $body );
			$this->assertSame( array( 'Soil' ), $this->categories(), wp_json_encode( $body ) );
			$this->assertSame( array( 'Soil' ), wp_list_pluck( $answer['categories'], 'name' ) );
		}
	}

	public function test_a_list_of_categories_replaces_them() {
		$soil = self::factory()->category->create( array( 'name' => 'Soil' ) );

		$this->update( array( 'categories' => array( $soil ) ) );

		$this->assertSame( array( 'Soil' ), $this->categories() );
	}

	// ========== What stays ==========

	/**
	 * Store the post's fields past WordPress's filters, as an administrator's save does.
	 *
	 * @param array $fields Columns.
	 */
	private function store_fields( $fields ) {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array_merge(
				array(
					'post_date'         => '2025-03-01 08:00:00',
					'post_date_gmt'     => '2025-03-01 08:00:00',
					'post_modified'     => '2025-03-02 08:00:00',
					'post_modified_gmt' => '2025-03-02 08:00:00',
					'post_name'         => 'worms-at-home',
					'post_title'        => 'Worm bins <script>1</script>',
					'post_excerpt'      => 'Worms & <iframe src="https://example.org/e"></iframe> "bins"',
					'post_content'      => 'C:\new <iframe src="https://example.org/video"></iframe><script>let a = "\\\\n";</script>',
					'post_password'     => 'secret',
					'comment_status'    => 'open',
					'menu_order'        => 4,
				),
				$fields
			),
			array( 'ID' => $this->post_id )
		);
		clean_post_cache( $this->post_id );
	}

	/**
	 * Posts WordPress would change when it saves them again without a user.
	 *
	 * @return array[]
	 */
	public function data_posts() {
		$soon     = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$floating = array( 'post_date_gmt' => '0000-00-00 00:00:00' );

		return array(
			'a published post'    => array( array( 'post_status' => 'publish' ) ),
			'a private post'      => array( array( 'post_status' => 'private' ) ),
			'a pending post'      => array( array( 'post_status' => 'pending' ) + $floating ),
			'a draft'             => array( array( 'post_status' => 'draft' ) + $floating ),
			'a draft with a date' => array( array( 'post_status' => 'draft' ) ),
			'a scheduled post'    => array(
				array(
					'post_status'   => 'future',
					'post_date'     => $soon,
					'post_date_gmt' => $soon,
				),
			),
			'a post in the trash' => array( array( 'post_status' => 'trash' ) ),
			'a draft page'        => array(
				array(
					'post_status' => 'draft',
					'post_type'   => 'page',
				) + $floating,
			),
		);
	}

	/**
	 * @dataProvider data_posts
	 *
	 * @param array $fields The post's fields.
	 */
	public function test_an_update_changes_only_the_fields_it_names( $fields ) {
		$this->set_permission( 'create_pages', true );
		$article = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Article',
			'headline' => 'Worm bins',
			'author'   => array(
				'@type' => 'Person',
				'name'  => 'Maya Lin',
			),
		);
		$this->update( array( 'json_ld' => $article ) );

		// What Rext AI sends without the text, and the columns that each may change.
		$bodies = array(
			array( array( 'update_author' => $this->jonas ), array( 'post_author' ) ),
			array( array( 'categories' => array() ), array() ),
			array( array( 'tags' => array( 'bins' ) ), array() ),
			array( array( 'seo' => array( 'meta_title' => 'Bins' ) ), array() ),
			array( array( 'featured_media' => 0 ), array() ),
			array( array( 'featured_image' => 0 ), array() ),
			array( array( 'title' => 'Bins' ), array( 'post_title' ) ),
			array( array( 'excerpt' => 'Short.' ), array( 'post_excerpt' ) ),
			array( array( 'excerpt' => '' ), array( 'post_excerpt' ) ),
			array( array( 'slug' => 'bins' ), array( 'post_name' ) ),
			array( array( 'content' => 'Bins.' ), array( 'post_content' ) ),
			array(
				array(
					'title'           => 'All',
					'excerpt'         => 'All.',
					'slug'            => 'all',
					'update_author'   => $this->jonas,
					'author'          => $this->maya,
					'rext_content_id' => 'abc',
				),
				array( 'post_title', 'post_excerpt', 'post_name', 'post_author' ),
			),
		);
		foreach ( $bodies as $body ) {
			list( $sent, $named ) = $body;
			$this->store_fields( $fields + array( 'post_author' => $this->maya ) );
			if ( isset( $fields['post_type'] ) ) {
				// Rext AI changes no page but its own drafts.
				update_post_meta( $this->post_id, '_rext_ai_content_id', 'abc' );
				update_post_meta( $this->post_id, '_rext_ai_page_id', $this->post_id );
				$sent['rext_content_id'] = 'abc';
			}
			$changing = array_flip( array_merge( $named, array( 'post_modified', 'post_modified_gmt' ) ) );
			$before   = $this->row();

			$this->update( $sent );

			$after = $this->row();
			$this->assertSame( array_diff_key( $before, $changing ), array_diff_key( $after, $changing ), wp_json_encode( $sent ) );
			// Those named, and the modified date as in any update.
			foreach ( array_keys( $changing ) as $column ) {
				$this->assertNotSame( $before[ $column ], $after[ $column ], wp_json_encode( $sent ) );
			}
			$this->assertSame( $article, get_post_meta( $this->post_id, '_rext_ai_json_ld', true ) );
		}
	}

	public function test_a_field_saved_by_another_request_meanwhile_stays() {
		$change = function ( $is_empty ) use ( &$change ) {
			global $wpdb;
			// Once: the post's revision is saved after it.
			remove_filter( 'wp_insert_post_empty_content', $change );
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_excerpt' => 'Theirs',
					'post_status'  => 'private',
				),
				array( 'ID' => $this->post_id )
			);
			return $is_empty;
		};
		add_filter( 'wp_insert_post_empty_content', $change );

		$this->update( array( 'title' => 'Bins' ) );

		$this->assertSame( array( 'Bins', 'Theirs', 'private' ), array( $this->row()['post_title'], $this->row()['post_excerpt'], $this->row()['post_status'] ) );
	}

	public function test_a_template_the_theme_does_not_have_stops_no_update_and_stays() {
		// As after the site changed its theme.
		update_post_meta( $this->post_id, '_wp_page_template', 'full-width.php' );

		$this->assertSame( 'Bins', $this->update( array( 'title' => 'Bins' ) )['title'] );

		$this->assertSame( 'full-width.php', get_post_meta( $this->post_id, '_wp_page_template', true ) );
	}

	public function test_the_status_a_post_has_already_changes_nothing_else() {
		// Rext AI sends it with every full update.
		$this->store_fields( array( 'post_status' => 'publish' ) );
		$before = $this->row( array( 'post_modified', 'post_modified_gmt' ) );

		$this->update( array( 'status' => 'publish' ) );

		$this->assertSame( $before, $this->row( array( 'post_modified', 'post_modified_gmt' ) ) );
	}

	/**
	 * Changes to a status that needs no date and no slug of the post's own.
	 *
	 * @return array[]
	 */
	public function data_to_a_draft() {
		$soon = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );

		return array(
			'a pending post taken back'   => array( 'pending', 'draft', '2025-03-01 08:00:00', '0000-00-00 00:00:00' ),
			'a draft sent for review'     => array( 'draft', 'pending', '2025-03-01 08:00:00', '0000-00-00 00:00:00' ),
			'a published post taken back' => array( 'publish', 'draft', '2025-03-01 08:00:00', '2025-03-01 08:00:00' ),
			'a scheduled post taken back' => array( 'future', 'draft', $soon, $soon ),
		);
	}

	/**
	 * @dataProvider data_to_a_draft
	 *
	 * @param string $from     Status before.
	 * @param string $to       Status sent.
	 * @param string $date     The post's date.
	 * @param string $date_gmt The post's date in GMT.
	 */
	public function test_a_post_made_a_draft_keeps_all_but_its_status( $from, $to, $date, $date_gmt ) {
		$this->store_fields(
			array(
				'post_status'   => $from,
				'post_date'     => $date,
				'post_date_gmt' => $date_gmt,
			)
		);
		$without = array( 'post_status', 'post_modified', 'post_modified_gmt' );
		$before  = $this->row( $without );

		$answer = $this->update( array( 'status' => $to ) );

		$this->assertSame( $to, $answer['status'] );
		$this->assertSame( $before, $this->row( $without ) );
	}

	public function test_a_draft_that_goes_out_gets_the_date_and_the_slug_wordpress_gives_it() {
		self::factory()->post->create( array( 'post_name' => 'worms-at-home' ) );
		$this->store_fields(
			array(
				'post_status'   => 'draft',
				'post_date_gmt' => '0000-00-00 00:00:00',
			)
		);
		$content = $this->row()['post_content'];

		$this->update( array( 'status' => 'publish' ) );

		$row = $this->row();
		$this->assertSame( 'publish', $row['post_status'] );
		$this->assertLessThan( 60, abs( time() - strtotime( $row['post_date_gmt'] . ' UTC' ) ) );
		$this->assertSame( 'worms-at-home-2', $row['post_name'] );
		$this->assertSame( $content, $row['post_content'] );
	}

	public function test_a_draft_without_a_slug_gets_one_when_it_goes_out() {
		$this->store_fields(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
				'post_title'  => 'Worm bins',
			)
		);

		$this->update( array( 'status' => 'publish' ) );

		$this->assertSame( 'worm-bins', $this->row()['post_name'] );
		$this->assertSame( '2025-03-01 08:00:00', $this->row()['post_date'] );
	}

	public function test_a_schedule_sets_the_date_it_names() {
		$this->store_fields(
			array(
				'post_status'   => 'draft',
				'post_date_gmt' => '0000-00-00 00:00:00',
			)
		);
		$soon = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );

		$this->update(
			array(
				'status'         => 'future',
				'scheduled_date' => $soon,
			)
		);

		$this->assertSame( array( 'future', $soon ), array( $this->row()['post_status'], $this->row()['post_date'] ) );
		$this->assertStringContainsString( '<iframe', $this->row()['post_content'] );
	}

	public function test_a_post_taken_out_of_the_trash_gets_its_slug_back() {
		$slug = $this->row()['post_name'];
		wp_trash_post( $this->post_id );
		$this->assertNotSame( $slug, $this->row()['post_name'] );

		$this->update( array( 'status' => 'draft' ) );

		$this->assertSame( $slug, $this->row()['post_name'] );
	}

	public function test_a_post_made_private_loses_its_password_as_in_wordpress() {
		$this->store_fields( array( 'post_status' => 'publish' ) );

		$this->update( array( 'status' => 'private' ) );

		$this->assertSame( array( 'private', '' ), array( $this->row()['post_status'], $this->row()['post_password'] ) );
	}

	public function test_the_sites_own_filters_have_the_last_word() {
		$this->store_fields( array( 'post_content_filtered' => 'old source' ) );
		$seen   = array();
		$filter = function ( $fields ) use ( &$seen ) {
			$seen[]               = $fields['post_content'];
			$fields['menu_order'] = 9;
			return $fields;
		};
		add_filter( 'wp_insert_post_data', $filter );

		$this->update( array( 'title' => 'Bins' ) );

		$this->assertSame( array( '9', 'old source' ), array( $this->row()['menu_order'], $this->row()['post_content_filtered'] ) );
		$this->assertStringContainsString( '<iframe', $seen[0] );

		// As code that writes posts in Markdown keeps the source of each text.
		add_filter(
			'content_filtered_save_pre',
			function () {
				return 'new source';
			}
		);
		$this->update( array( 'content' => 'Bins.' ) );
		$this->assertSame( 'new source', $this->row()['post_content_filtered'] );
	}

	public function test_the_text_stays_when_the_sites_own_code_changes_the_status() {
		$this->store_fields( array( 'post_status' => 'draft' ) );
		$content = $this->row()['post_content'];
		// As a site does where somebody has to look at each post first.
		add_filter(
			'status_save_pre',
			function () {
				return 'pending';
			}
		);

		$this->update( array( 'status' => 'publish' ) );

		$this->assertSame( array( 'pending', $content ), array( $this->row()['post_status'], $this->row()['post_content'] ) );
	}

	public function test_what_the_sites_own_code_saves_on_the_way_is_left_alone() {
		$other  = self::factory()->post->create( array( 'post_title' => 'Another post' ) );
		$before = function ( $is_empty ) use ( $other, &$before ) {
			remove_filter( 'wp_insert_post_empty_content', $before );
			wp_update_post(
				array(
					'ID'         => $other,
					'post_title' => 'Another title',
				)
			);
			return $is_empty;
		};
		$after  = function ( $post_id ) use ( &$after ) {
			remove_action( 'save_post_post', $after );
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_excerpt' => 'Added by the site',
				)
			);
		};
		add_filter( 'wp_insert_post_empty_content', $before );
		$this->update( array( 'update_author' => $this->jonas ) );
		add_action( 'save_post_post', $after );
		$answer = $this->update( array( 'update_author' => $this->maya ) );

		$this->assertSame( 'Another title', get_post( $other )->post_title );
		$this->assertSame( 'Worm bins', $answer['title'] );
		$this->assertSame( 'Added by the site', $answer['excerpt'] );
		$this->assertSame( $this->maya, $answer['author']['id'] );
	}

	public function test_the_text_is_filtered_as_before_when_it_is_sent() {
		$answer = $this->update(
			array(
				'content'       => '<p>Text.</p><iframe src="https://example.org/video"></iframe>',
				'update_author' => $this->jonas,
			)
		);

		$this->assertSame( '<p>Text.</p>', $answer['content'] );
	}

	public function test_a_revision_is_made_as_wordpress_does() {
		// WordPress keeps the first version of a post that has no revision yet, and after that only
		// makes one when the title, the text or the excerpt changed.
		$this->update( array( 'update_author' => $this->jonas ) );
		$this->update( array( 'update_author' => $this->maya ) );
		$this->update( array( 'categories' => array() ) );

		$revisions = wp_get_post_revisions( $this->post_id );
		$this->assertCount( 1, $revisions );
		$revision = reset( $revisions );
		$this->assertSame( $this->post_id, $revision->post_parent );
		$this->assertSame( 'inherit', $revision->post_status );
		$this->assertSame( $this->post_id . '-revision-v1', $revision->post_name );
	}

	// ========== The trash ==========

	/**
	 * Send a delete and check that it was taken.
	 *
	 * @param array|null $body Fields.
	 */
	private function trash( $body = null ) {
		$this->set_permission( 'delete_posts', true );
		$response = $this->call( 'DELETE', '/posts/' . $this->post_id, $body );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		clean_post_cache( $this->post_id );
	}

	/**
	 * Restore the post as an administrator does.
	 */
	private function restore() {
		$chief = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $chief );
		}
		wp_set_current_user( $chief );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->assertNotEmpty( wp_untrash_post( $this->post_id ) );
		wp_set_current_user( 0 );
		clean_post_cache( $this->post_id );
	}

	/**
	 * @dataProvider data_posts_to_trash
	 *
	 * @param array $fields The post's fields.
	 */
	public function test_a_trashed_post_is_restored_as_it_was( $fields ) {
		$this->store_fields(
			$fields + array(
				// WordPress takes the password of a private post away when it restores it.
				'post_password' => 'private' === $fields['post_status'] ? '' : 'secret',
				'post_author'   => $this->maya,
				'post_title'    => 'C:\\bins <script>1</script> "a" \\\\ b',
				'post_excerpt'  => 'D:\\worms & <iframe src="https://example.org/e"></iframe> \\\'',
				'post_content'  => '<iframe src="https://example.org/video"></iframe><script>let a = "\\\\n";</script>' .
					'<form action="/send"><input name="q" value="\\d+"></form><p onclick="go()">C:\\new\\table</p>',
			)
		);
		// WordPress gives a draft without a date one when it goes to the trash.
		$changing = array_merge(
			array( 'post_modified', 'post_modified_gmt' ),
			isset( $fields['post_date_gmt'] ) && '0000-00-00 00:00:00' === $fields['post_date_gmt'] ? array( 'post_date', 'post_date_gmt' ) : array()
		);
		$before   = $this->row( $changing );

		$this->trash();

		$this->assertSame(
			array_merge(
				$before,
				array(
					'post_status' => 'trash',
					'post_name'   => 'worms-at-home__trashed',
				)
			),
			$this->row( $changing )
		);

		$this->restore();

		$this->assertSame( $before, $this->row( $changing ) );
	}

	/**
	 * Posts in each status but the trash.
	 *
	 * @return array[]
	 */
	public function data_posts_to_trash() {
		return array_diff_key( $this->data_posts(), array_flip( array( 'a post in the trash', 'a draft page' ) ) );
	}

	public function test_the_comments_go_to_the_trash_with_the_post_and_come_back() {
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $this->post_id ) );

		$this->trash();
		$this->assertSame( 'post-trashed', get_comment( $comment )->comment_approved );

		$this->restore();
		$this->assertSame( '1', get_comment( $comment )->comment_approved );
	}

	public function test_what_the_sites_own_code_saves_before_the_trash_stays_and_so_does_the_text() {
		$this->store_fields( array( 'post_status' => 'publish' ) );
		$content = $this->row()['post_content'];
		$note    = function ( $post_id ) use ( &$note ) {
			remove_action( 'wp_trash_post', $note );
			// As code that may save the text unfiltered does.
			kses_remove_filters();
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_excerpt' => 'Taken down',
				)
			);
			kses_init_filters();
		};
		add_action( 'wp_trash_post', $note );

		$this->trash();

		$this->assertSame( array( 'trash', 'Taken down', $content ), array( $this->row()['post_status'], $this->row()['post_excerpt'], $this->row()['post_content'] ) );
	}

	public function test_a_save_without_a_status_before_the_trash_is_no_trouble() {
		$this->store_fields( array( 'post_status' => 'publish' ) );
		$content = $this->row()['post_content'];
		$note    = function ( $post_id ) use ( &$note, $content ) {
			remove_action( 'wp_trash_post', $note );
			kses_remove_filters();
			// Allowed: WordPress fills in the status itself.
			wp_insert_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_title'   => 'Worm bins',
						'post_excerpt' => 'Taken down',
						'post_content' => $content,
					)
				)
			);
			kses_init_filters();
		};
		add_action( 'wp_trash_post', $note );

		$this->trash();
		$this->assertSame( 'trash', $this->row()['post_status'] );
		$this->restore();

		$this->assertSame( array( 'publish', 'Taken down', $content ), array( $this->row()['post_status'], $this->row()['post_excerpt'], $this->row()['post_content'] ) );
	}

	public function test_the_sites_own_filters_have_the_last_word_at_the_trash() {
		$this->store_fields( array( 'post_status' => 'publish' ) );
		$seen = array();
		add_filter(
			'wp_insert_post_data',
			function ( $fields ) use ( &$seen ) {
				$seen[]               = wp_unslash( $fields['post_content'] );
				$fields['menu_order'] = 9;
				return $fields;
			}
		);
		$content = $this->row()['post_content'];

		$this->trash();

		$this->assertSame( $content, $seen[0] );
		$this->assertSame( '9', $this->row()['menu_order'] );
	}

	public function test_a_delete_for_good_leaves_nothing() {
		$this->trash( array( 'force' => true ) );

		$this->assertNull( get_post( $this->post_id ) );
	}
}
