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
	 * Posts WordPress would change when it saves them again without a user.
	 *
	 * @return array[]
	 */
	public function data_posts() {
		$soon = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );

		return array(
			'a published post' => array( array( 'post_status' => 'publish' ) ),
			'a private post'   => array( array( 'post_status' => 'private' ) ),
			'a waiting post'   => array( array( 'post_status' => 'pending' ) ),
			'a draft'          => array(
				array(
					'post_status'   => 'draft',
					'post_date_gmt' => '0000-00-00 00:00:00',
				),
			),
			'a scheduled post' => array(
				array(
					'post_status'   => 'future',
					'post_date'     => $soon,
					'post_date_gmt' => $soon,
				),
			),
		);
	}

	/**
	 * @dataProvider data_posts
	 *
	 * @param array $fields The post's fields.
	 */
	public function test_everything_else_stays_when_only_the_author_or_the_categories_change( $fields ) {
		global $wpdb;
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
		// Written past WordPress's filters, as an administrator can.
		$wpdb->update(
			$wpdb->posts,
			array_merge(
				array(
					'post_date'         => '2025-03-01 08:00:00',
					'post_date_gmt'     => '2025-03-01 08:00:00',
					'post_modified'     => '2025-03-02 08:00:00',
					'post_modified_gmt' => '2025-03-02 08:00:00',
					'post_name'         => 'worms-at-home',
					'post_excerpt'      => 'Worms & "bins"',
					'post_content'      => 'C:\new <iframe src="https://example.org/video"></iframe><script>let a = "\\\\n";</script>',
				),
				$fields
			),
			array( 'ID' => $this->post_id )
		);
		clean_post_cache( $this->post_id );
		$changing = array( 'post_author', 'post_modified', 'post_modified_gmt' );
		$before   = $this->row( $changing );

		$bodies = array(
			array( 'update_author' => $this->jonas ),
			array( 'categories' => array() ),
			// With the fields Rext AI adds to every update.
			array(
				'update_author'   => $this->maya,
				'categories'      => array(),
				'author'          => $this->maya,
				'rext_content_id' => 'abc',
			),
		);
		foreach ( $bodies as $body ) {
			$this->update( $body );
			$this->assertSame( $before, $this->row( $changing ), wp_json_encode( $body ) );
			$this->assertSame( $article, get_post_meta( $this->post_id, '_rext_ai_json_ld', true ) );
		}
		// As in any update.
		$this->assertNotSame( '2025-03-02 08:00:00', $this->row()['post_modified'] );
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
}
