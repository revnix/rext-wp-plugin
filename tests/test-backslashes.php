<?php
/**
 * Backslashes, which WordPress takes away from what it isn't given with one more.
 *
 * @package Rext_AI
 */

/**
 * Tests of the routes that write posts, search fields and media, through the REST API.
 */
class Test_Rext_AI_Backslashes extends Rext_AI_Test_Case {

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
	 * Start without a user, as in a request of Rext AI's, and without an SEO plugin.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 0 );
		rext_ai()->seo = new Rext_AI_SEO();
	}

	/**
	 * Forget the SEO plugin and the files of the test.
	 */
	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
		rext_ai()->seo = new Rext_AI_SEO();
	}

	/**
	 * Texts with backslashes.
	 *
	 * @return array[]
	 */
	public function data_texts() {
		return array(
			'a line break'         => array( 'print("a\nb") and \'\t\'' ),
			'a character code'     => array( 'let a = "\u0041";' ),
			'a regular expression' => array( '/^\d{2,}\.(\w+)\\\\$/' ),
			'a Windows path'       => array( 'C:\new\table\users' ),
			'a double one'         => array( '\\\\\\\\server\\\\share' ),
			'escaped quotes'       => array( 'echo "say \"hi\"" . \'it\\\'s\';' ),
			'one at the end'       => array( 'cd C:\\' ),
			'none, but quotes'     => array( 'It\'s "fine"' ),
		);
	}

	/**
	 * Send a post, make it or update it, and check the answer.
	 *
	 * @param array    $body    Fields.
	 * @param int|null $post_id The post to update.
	 * @return WP_Post The post as stored.
	 */
	private function send( $body, $post_id = null ) {
		$response = null === $post_id ? $this->call( 'POST', '/posts', $body ) : $this->call( 'PUT', '/posts/' . $post_id, $body );
		$this->assertSame( null === $post_id ? 201 : 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$id = $response->get_data()['data']['id'];
		clean_post_cache( $id );

		return get_post( $id );
	}

	/**
	 * Get the fields that hold a text, as sent and as stored.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	private function fields( $text ) {
		$html = str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );

		return array(
			'title'   => $text,
			'excerpt' => $text,
			'content' => '<p>' . $html . '</p><pre><code class="language-php">' . $html . "\n</code></pre>",
		);
	}

	/**
	 * Check that a post has the fields as they were sent.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   The post.
	 */
	private function assert_stored( $fields, $post ) {
		$this->assertSame(
			$fields,
			array(
				'title'   => $post->post_title,
				'excerpt' => $post->post_excerpt,
				'content' => $post->post_content,
			)
		);
	}

	// ========== The post ==========

	/**
	 * @dataProvider data_texts
	 *
	 * @param string $text Text.
	 */
	public function test_a_new_post_and_an_updated_one_have_the_text_as_it_was_sent( $text ) {
		$fields = $this->fields( $text );
		$post   = $this->send( $fields + array( 'rext_content_id' => 'a\b' ) );

		$this->assert_stored( $fields, $post );
		$this->assertSame( 'a\b', get_post_meta( $post->ID, '_rext_ai_content_id', true ) );

		$other = $this->send( array( 'title' => 'Another' ) );
		$this->assert_stored( $fields, $this->send( $fields, $other->ID ) );
		// The same once more: nothing is doubled.
		$this->assert_stored( $fields, $this->send( $fields, $other->ID ) );
		$this->assertSame( $fields['content'], $this->call( 'GET', '/posts/' . $other->ID )->get_data()['data']['content'] );
	}

	/**
	 * @dataProvider data_texts
	 *
	 * @param string $text Text.
	 */
	public function test_a_field_that_is_not_sent_keeps_its_backslashes( $text ) {
		$fields = $this->fields( $text );
		$post   = $this->send( $fields );

		foreach ( array( 'title', 'excerpt', 'content' ) as $name ) {
			$this->send( array( $name => 'New \n' ), $post->ID );
			$fields[ $name ] = 'New \n';
			$this->assert_stored( $fields, $this->send( array( 'tags' => array( 'bins' ) ), $post->ID ) );
		}
	}

	/**
	 * Count the terms of a taxonomy, those without a post too.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private function count_terms_of( $taxonomy ) {
		return wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
	}

	public function test_the_names_of_tags_and_categories_keep_them_and_are_found_again() {
		$body = array(
			'title'      => 'Paths',
			'tags'       => array( 'C:\new', 'a "b"' ),
			'categories' => array( 'D:\old' ),
		);
		$post = $this->send( $body );
		$made = $this->count_terms_of( 'post_tag' ) . ' ' . $this->count_terms_of( 'category' );

		foreach ( array( $post->ID, $post->ID, null ) as $post_id ) {
			$post = $this->send( $body, $post_id );
			$this->assertEqualSets( $body['tags'], wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) );
			$this->assertSame( $body['categories'], wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ) );
		}

		$this->assertSame( $made, $this->count_terms_of( 'post_tag' ) . ' ' . $this->count_terms_of( 'category' ) );

		// Names the site doesn't have yet, by an update.
		$this->send(
			array(
				'tags'       => array( 'E:\data' ),
				'categories' => array( 'F:\data' ),
			),
			$post->ID
		);
		$this->assertSame( array( 'E:\data' ), wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'F:\data' ), wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ) );
	}

	public function test_the_log_has_the_title_as_it_was_sent() {
		global $wpdb;
		$this->send( array( 'title' => 'C:\new' ) );

		$data = $wpdb->get_var( "SELECT data FROM {$wpdb->prefix}rext_ai_logs WHERE message = 'Post created' ORDER BY id DESC LIMIT 1" );

		$this->assertSame( 'C:\new', json_decode( $data, true )['title'] );
	}

	// ========== The search fields ==========

	/**
	 * The SEO plugins, by their main file.
	 *
	 * @return array[]
	 */
	public function data_seo_plugins() {
		return array(
			'Yoast SEO'      => array( 'wordpress-seo/wp-seo.php' ),
			'Rank Math'      => array( 'seo-by-rank-math/rank-math.php' ),
			'All in One SEO' => array( 'all-in-one-seo-pack/all_in_one_seo_pack.php' ),
			'SEOPress'       => array( 'wp-seopress/seopress.php' ),
		);
	}

	/**
	 * @dataProvider data_seo_plugins
	 *
	 * @param string $file The plugin's main file.
	 */
	public function test_the_search_fields_have_them_as_they_were_sent( $file ) {
		update_option( 'active_plugins', array( $file ) );

		$post_id = $this->send( array( 'title' => 'Paths' ) )->ID;
		foreach ( array( 'C:\new "x"', '/\d+\\\\$/', 'C:\new "x"' ) as $at => $text ) {
			$seo = array(
				'meta_title'       => 'Title ' . $text,
				'meta_description' => 'Description ' . $text,
				'focus_keyword'    => 'keyword ' . $text,
			);
			// By an update, by the route of their own, and with a new post.
			if ( 0 === $at ) {
				$this->send( array( 'seo' => $seo ), $post_id );
			} elseif ( 1 === $at ) {
				$this->assertSame( 200, $this->call( 'POST', '/seo-meta/' . $post_id, $seo )->get_status() );
			} else {
				$post_id = $this->send(
					array(
						'title' => 'More paths',
						'seo'   => $seo,
					)
				)->ID;
			}
			$stored = $this->call( 'GET', '/seo-meta/' . $post_id )->get_data()['data']['data'];
			foreach ( $seo as $name => $value ) {
				$this->assertSame( $value, $stored[ $name ] );
			}
		}
	}

	// ========== The images ==========

	/**
	 * Write a small image.
	 *
	 * @param string $path Where.
	 */
	private function write_image( $path ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions
		file_put_contents( $path, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) );
	}

	/**
	 * Answer each download with the image.
	 */
	private function serve_images() {
		add_filter(
			'pre_http_request',
			function ( $answer, $args ) {
				$this->write_image( $args['filename'] );
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array( 'code' => 200 ),
					'cookies'  => array(),
				);
			},
			10,
			2
		);
	}

	/**
	 * Get an image's fields with a text in each.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	private function image_fields( $text ) {
		return array(
			'title'       => 'Title ' . $text,
			'alt_text'    => 'Alt ' . $text,
			'caption'     => 'Caption ' . $text,
			'description' => 'Description ' . $text,
		);
	}

	/**
	 * Check that an answer and the media library have the fields as they were sent.
	 *
	 * @param array $fields Fields.
	 * @param array $answer The image as answered.
	 */
	private function assert_image( $fields, $answer ) {
		clean_post_cache( $answer['id'] );
		$image = get_post( $answer['id'] );

		foreach ( $fields as $name => $value ) {
			$this->assertSame( $value, $answer[ $name ] );
		}
		$this->assertSame(
			$fields,
			array(
				'title'       => $image->post_title,
				'alt_text'    => get_post_meta( $image->ID, '_wp_attachment_image_alt', true ),
				'caption'     => $image->post_excerpt,
				'description' => $image->post_content,
			)
		);
		// The one Rext AI reads before it uses the image again.
		$this->assertSame( $fields['alt_text'], $this->call( 'GET', '/media/' . $image->ID )->get_data()['data']['alt_text'] );
	}

	/**
	 * @dataProvider data_texts
	 *
	 * @param string $text Text.
	 */
	public function test_an_uploaded_image_has_them_as_they_were_sent( $text ) {
		// The part after WordPress took the file, as it takes none that a running request didn't upload.
		$file = wp_upload_dir()['path'] . '/heap.png';
		$this->write_image( $file );
		$uploaded = array(
			'file' => $file,
			'url'  => wp_upload_dir()['url'] . '/heap.png',
			'type' => 'image/png',
		);
		// With its post, for which the image is saved once more.
		$post   = $this->send( array( 'title' => 'Paths' ) );
		$params = $this->image_fields( $text ) + array( 'post_id' => $post->ID );
		$create = function () use ( $uploaded, $params ) {
			return $this->create_attachment( $uploaded, $params );
		};

		$id = $create->call( rext_ai()->media );

		$this->assert_image( $this->image_fields( $text ), rext_ai()->media->get_single_media( $id ) );
		$this->assertSame( $post->ID, get_post( $id )->post_parent );
	}

	/**
	 * @dataProvider data_texts
	 *
	 * @param string $text Text.
	 */
	public function test_an_image_by_its_address_has_them_as_they_were_sent( $text ) {
		$this->serve_images();

		$response = $this->call( 'POST', '/media/upload-from-url', $this->image_fields( $text ) + array( 'url' => 'https://files.example.org/heap.png' ) );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_image( $this->image_fields( $text ), $response->get_data()['data'] );
	}

	public function test_a_featured_image_by_its_address_goes_with_a_text_that_has_them() {
		$this->serve_images();
		$fields = $this->fields( 'C:\new' );
		$image  = array( 'featured_image_url' => 'https://files.example.org/heap.png' );

		$post = $this->send( $fields + $image );
		$this->assert_stored( $fields, $post );
		$first = get_post_thumbnail_id( $post );
		$this->assertStringStartsWith( 'heap', get_post( $first )->post_title );

		$this->assert_stored( $fields, $this->send( $image, $post->ID ) );
		$this->assertNotSame( $first, get_post_thumbnail_id( $post ) );
		$this->assertStringStartsWith( 'heap', get_post( get_post_thumbnail_id( $post ) )->post_title );
	}
}
