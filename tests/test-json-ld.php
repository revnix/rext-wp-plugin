<?php
/**
 * The json_ld field: what is taken, what is stored and what is printed.
 *
 * @package Rext_AI
 */

/**
 * Tests of Rext_AI_JSON_LD through the REST API and the page's head.
 */
class Test_Rext_AI_JSON_LD extends Rext_AI_Test_Case {

	const META_KEY = '_rext_ai_json_ld';

	/**
	 * A published post.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Make the post.
	 */
	public function set_up() {
		parent::set_up();
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'Worm bins' ) );
	}

	/**
	 * An Article with every key the contract names.
	 *
	 * @param array $changes Keys to replace.
	 * @return array
	 */
	private function article( $changes = array() ) {
		$person = array(
			'@type'           => 'Person',
			'name'            => 'Maya Lin',
			'url'             => 'https://example.org/author/maya-lin/',
			'honorificPrefix' => 'Dr',
			'jobTitle'        => 'Soil scientist',
			'sameAs'          => array( 'https://www.linkedin.com/in/maya-lin', 'https://de.wikipedia.org/wiki/Käse_(Begriff)' ),
			'image'           => 'https://example.org/maya.jpg',
		);

		return array_merge(
			array(
				'@context'         => 'https://schema.org',
				'@type'            => 'Article',
				'@id'              => 'https://example.org/worm-bins/#rext-ai-article',
				'headline'         => 'Worm bins',
				'url'              => 'https://example.org/worm-bins/',
				'mainEntityOfPage' => array(
					'@type'        => 'WebPage',
					'@id'          => 'https://example.org/worm-bins/',
					'reviewedBy'   => $person,
					'lastReviewed' => '2026-12-20',
				),
				'datePublished'    => '2026-12-24T08:00:00+00:00',
				'dateModified'     => '2026-12-24T09:00:00+00:00',
				'author'           => $person,
				'image'            => array( 'https://example.org/worms.jpg?w=1200&h=630' ),
				'description'      => "Two lines\nabout worms.",
			),
			$changes
		);
	}

	/**
	 * Send a json_ld value to the post.
	 *
	 * @param mixed $value Value, encoded as the request's body is.
	 * @return WP_REST_Response
	 */
	private function send( $value ) {
		return $this->call( 'PUT', '/posts/' . $this->post_id, array( 'json_ld' => $value ) );
	}

	/**
	 * Get the stored value.
	 *
	 * @return mixed
	 */
	private function stored() {
		return get_post_meta( $this->post_id, self::META_KEY, true );
	}

	/**
	 * Store an Article and check that it was taken.
	 *
	 * @param array $article Article.
	 */
	private function store( $article ) {
		$response = $this->send( $article );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'stored', $response->get_data()['json_ld'] );
	}

	/**
	 * Check that a value is refused and that the Article stored before it stays.
	 *
	 * @param mixed  $value  Value to send.
	 * @param string $reason Text the reason holds.
	 */
	private function assert_refused( $value, $reason ) {
		$this->assert_body_refused( wp_json_encode( array( 'json_ld' => $value ) ), $reason );
	}

	/**
	 * As assert_refused(), with the request's body as text.
	 *
	 * @param string $body   Body to send.
	 * @param string $reason Text the reason holds.
	 */
	private function assert_body_refused( $body, $reason ) {
		$before = $this->article( array( 'headline' => 'Stored before' ) );
		$this->store( $before );

		$response = $this->call( 'PUT', '/posts/' . $this->post_id, $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $response->get_data()['success'] );
		$this->assertSame( 'json_ld_refused', $response->get_data()['code'] );
		$this->assertStringContainsString( $reason, $response->get_data()['reason'] );
		$this->assertSame( $before, $this->stored() );
	}

	// ========== Storing and printing ==========

	public function test_an_article_is_stored_and_printed_once_on_its_post_and_not_on_the_archive() {
		$this->store( $this->article() );

		$this->assertSame( $this->article(), $this->stored() );

		$scripts = $this->json_ld_scripts( $this->head_of( get_permalink( $this->post_id ) ) );
		$this->assertCount( 1, $scripts );
		$this->assertSame( $this->article(), json_decode( $scripts[0], true ) );

		$archive = $this->head_of( home_url( '/' ) );
		$this->assertTrue( is_home() );
		$this->assertStringNotContainsString( 'ld+json', $archive );
	}

	public function test_null_deletes_it_and_so_does_a_second_null() {
		$this->store( $this->article() );

		foreach ( array( 1, 2 ) as $time ) {
			$response = $this->call( 'PUT', '/posts/' . $this->post_id, '{ "json_ld" : null }' );
			$this->assertSame( 200, $response->get_status(), "Time $time" );
			$this->assertSame( 'deleted', $response->get_data()['json_ld'] );
			$this->assertFalse( metadata_exists( 'post', $this->post_id, self::META_KEY ) );
		}

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( get_permalink( $this->post_id ) ) );
	}

	public function test_sending_the_same_article_again_is_not_an_error() {
		$this->store( $this->article() );
		$this->store( $this->article() );
	}

	public function test_a_headline_cannot_end_the_script() {
		$headline = 'Worms </script><script>alert(1)</script>';
		$this->store( $this->article( array( 'headline' => $headline ) ) );

		$head = $this->head_of( get_permalink( $this->post_id ) );
		$this->assertStringContainsString( '"headline":"Worms \u003C\/script\u003E\u003Cscript\u003Ealert(1)\u003C\/script\u003E"', $head );
		$this->assertStringNotContainsString( 'alert(1)</script', $head );

		$scripts = $this->json_ld_scripts( $head );
		$this->assertCount( 1, $scripts );
		$this->assertSame( $headline, json_decode( $scripts[0], true )['headline'] );
	}

	public function test_awkward_text_comes_back_identical_and_only_as_json_escapes() {
		$text = 'C:\new\table \u003c \\\\ "double" \'single\' <!-- </script> & &amp; ' . "\u{2028}\u{2029}" . ' Ü 日本 🪱 %s $1';
		$this->store(
			$this->article(
				array(
					'headline' => $text,
					'author'   => array(
						'@type' => 'Person',
						'name'  => $text,
					),
				)
			)
		);

		$this->assertSame( $text, $this->stored()['headline'] );

		$scripts = $this->json_ld_scripts( $this->head_of( get_permalink( $this->post_id ) ) );
		$this->assertCount( 1, $scripts );
		$printed = json_decode( $scripts[0], true );
		$this->assertSame( $text, $printed['headline'] );
		$this->assertSame( $text, $printed['author']['name'] );

		// Quotes stand only as JSON's own, never inside a value.
		$this->assertDoesNotMatchRegularExpression( '/[<>&\']|\x{2028}|\x{2029}|\\\\"/u', $scripts[0] );
	}

	public function test_the_backends_escapes_are_read_as_the_characters_they_stand_for() {
		$response = $this->call(
			'PUT',
			'/posts/' . $this->post_id,
			'{"json_ld": {"@context": "https://schema.org", "@type": "Article", "headline": "Worms \u003c/script\u003e \u0026 more\u2028"}}'
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( "Worms </script> & more\u{2028}", $this->stored()['headline'] );
	}

	public function test_nothing_is_printed_when_the_stored_value_cannot_be_encoded_or_is_not_an_array() {
		foreach ( array( array( 'headline' => NAN ), '</script><script>alert(1)</script>', array() ) as $value ) {
			update_post_meta( $this->post_id, self::META_KEY, $value );
			$head = $this->head_of( get_permalink( $this->post_id ) );
			$this->assertStringNotContainsString( 'ld+json', $head );
			$this->assertStringNotContainsString( 'alert(1)', $head );
		}
	}

	// ========== Where it is printed ==========

	public function test_it_is_not_printed_on_any_page_but_its_own() {
		$category = self::factory()->category->create();
		wp_set_post_categories( $this->post_id, array( $category ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_author' => $author,
			)
		);
		$other = self::factory()->post->create();
		$this->store( $this->article() );

		$pages = array(
			get_permalink( $other ),
			get_category_link( $category ),
			get_author_posts_url( $author ),
			home_url( '/?s=worm' ),
			home_url( '/?feed=rss2' ),
			home_url( '/?feed=rss2&p=' . $this->post_id ),
			home_url( '/?embed=1&p=' . $this->post_id ),
			home_url( '/?p=999999' ),
		);
		foreach ( $pages as $page ) {
			$this->assertStringNotContainsString( 'ld+json', $this->head_of( $page ), $page );
		}
	}

	public function test_the_page_that_lists_the_posts_does_not_print_its_own() {
		// Past the API, which changes no page but Rext AI's own drafts.
		$this->post_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $this->post_id, self::META_KEY, wp_slash( $this->article() ) );
		$this->assertCount( 1, $this->json_ld_scripts( $this->head_of( get_permalink( $this->post_id ) ) ) );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $this->post_id );
		$head = $this->head_of( get_permalink( $this->post_id ) );

		$this->assertSame( $this->post_id, get_queried_object_id() );
		$this->assertStringNotContainsString( 'ld+json', $head );
	}

	public function test_a_loop_on_another_page_does_not_print_it() {
		$this->store( $this->article() );
		$this->go_to( get_permalink( self::factory()->post->create() ) );

		// A theme that loops over other posts before the head leaves the global post on the last one.
		$GLOBALS['post'] = get_post( $this->post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertStringNotContainsString( 'ld+json', get_echo( 'do_action', array( 'wp_head' ) ) );
	}

	public function test_a_post_not_everyone_can_read_prints_nothing_even_to_an_administrator() {
		$this->store( $this->article() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$url = home_url( '/?p=' . $this->post_id );

		$this->assertCount( 1, $this->json_ld_scripts( $this->head_of( $url ) ) );

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( $url . '&preview=true' ) );
		$this->assertTrue( is_singular() );

		foreach ( array( 'private', 'draft', 'pending', 'future' ) as $status ) {
			$changes = array(
				'ID'          => $this->post_id,
				'post_status' => $status,
			);
			if ( 'future' === $status ) {
				$changes['post_date']     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
				$changes['post_date_gmt'] = $changes['post_date'];
			}
			wp_update_post( $changes );

			$this->assertStringNotContainsString( 'ld+json', $this->head_of( $url ), $status );
			$this->assertTrue( is_singular(), "The administrator should see the $status post itself." );
			$this->assertSame( $status, get_post_status( $this->post_id ) );
		}
	}

	public function test_a_password_protected_post_prints_nothing_before_or_after_the_password() {
		$this->store( $this->article() );
		wp_update_post(
			array(
				'ID'            => $this->post_id,
				'post_password' => 'worms',
			)
		);
		$url = get_permalink( $this->post_id );

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( $url ) );
		$this->assertTrue( post_password_required( $this->post_id ) );

		add_filter( 'post_password_required', '__return_false' );
		$this->assertStringNotContainsString( 'ld+json', $this->head_of( $url ) );
	}

	public function test_a_post_another_plugin_locks_prints_nothing() {
		$this->store( $this->article() );
		add_filter( 'post_password_required', '__return_true' );

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( get_permalink( $this->post_id ) ) );
	}

	// ========== SEO plugins ==========

	/**
	 * The main file of every edition of every listed plugin.
	 *
	 * @return array
	 */
	public function schema_plugin_files() {
		$files = array(
			'wordpress-seo/wp-seo.php',
			'wordpress-seo-premium/wp-seo-premium.php',
			'seo-by-rank-math/rank-math.php',
			'seo-by-rank-math-pro/rank-math-pro.php',
			'all-in-one-seo-pack/all_in_one_seo_pack.php',
			'all-in-one-seo-pack-pro/all_in_one_seo_pack.php',
			'wp-seopress/seopress.php',
			'wp-seopress-pro/seopress-pro.php',
			'autodescription/autodescription.php',
			'slim-seo/slim-seo.php',
			'slim-seo-pro/slim-seo-pro.php',
			'slim-seo-schema/slim-seo-schema.php',
			'schema-and-structured-data-for-wp/structured-data-for-wp.php',
			'wp-schema-pro/wp-schema-pro.php',
		);

		return array_combine( $files, array_chunk( $files, 1 ) );
	}

	/**
	 * Nothing is printed while a listed plugin is active, and it is printed again after.
	 *
	 * @dataProvider schema_plugin_files
	 *
	 * @param string $file Plugin's main file.
	 */
	public function test_nothing_is_printed_while_an_seo_plugin_is_active( $file ) {
		$url = get_permalink( $this->post_id );
		update_option( 'active_plugins', array( 'hello.php', $file ) );
		$this->store( $this->article() );

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( $url ) );

		update_option( 'active_plugins', array( 'hello.php' ) );
		$this->assertCount( 1, $this->json_ld_scripts( $this->head_of( $url ) ) );
	}

	public function test_nothing_is_printed_while_an_seo_plugin_is_active_for_the_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs with WP_MULTISITE=1.' );
		}

		$this->store( $this->article() );
		update_site_option( 'active_sitewide_plugins', array( 'slim-seo/slim-seo.php' => time() ) );

		$this->assertStringNotContainsString( 'ld+json', $this->head_of( get_permalink( $this->post_id ) ) );
	}

	public function test_an_seo_plugin_in_another_folder_is_found_by_its_constant() {
		$list = new ReflectionProperty( 'Rext_AI_SEO', 'schema_plugins' );
		if ( PHP_VERSION_ID < 80100 ) {
			$list->setAccessible( true );
		}
		$plugins = $list->getValue( new Rext_AI_SEO() );
		$this->assertSame(
			array(
				'WPSEO_VERSION',
				'RANK_MATH_VERSION',
				'AIOSEO_FILE',
				'AIOSEO_VERSION',
				'SEOPRESS_VERSION',
				'SEOPRESS_PRO_VERSION',
				'THE_SEO_FRAMEWORK_VERSION',
				'SLIM_SEO_VER',
				'SLIM_SEO_PRO_VER',
				'SLIM_SEO_SCHEMA_VER',
				'SASWP_VERSION',
				'BSF_AIOSRS_PRO_VER',
			),
			array_merge( ...array_column( $plugins, 'constants' ) )
		);

		// A constant can't be taken back, so the check runs on one that is always defined.
		$seo = new Rext_AI_SEO();
		$this->assertFalse( $seo->has_schema_plugin() );
		$list->setValue(
			$seo,
			array(
				'Renamed' => array(
					'files'     => array(),
					'constants' => array( 'ABSPATH' ),
				),
			)
		);
		$this->assertTrue( $seo->has_schema_plugin() );
	}

	// ========== What is refused ==========

	/**
	 * Values that are refused, with text their reason holds.
	 *
	 * @return array
	 */
	public function refused_values() {
		$person = array(
			'@type' => 'Person',
			'name'  => 'Maya Lin',
		);
		$page   = array(
			'@type' => 'WebPage',
			'@id'   => 'https://example.org/worm-bins/',
		);
		$deep   = 'deep';
		for ( $level = 0; $level < 100; $level++ ) {
			$deep = array( 'a' => $deep );
		}

		return array(
			'an Organization'                => array( $this->article( array( '@type' => 'Organization' ) ), '@type must be Article' ),
			'a list of types'                => array( $this->article( array( '@type' => array( 'Article' ) ) ), '@type must be Article' ),
			'no type'                        => array( array( 'headline' => 'Worms' ), '@type must be Article' ),
			'a string'                       => array( wp_json_encode( $this->article() ), 'json_ld must be an object' ),
			'a list'                         => array( array( $this->article() ), 'json_ld must be an object' ),
			'an empty list'                  => array( array(), 'json_ld must be an object' ),
			'false'                          => array( false, 'json_ld must be an object' ),
			'a number'                       => array( 0, 'json_ld must be an object' ),
			'an unknown key'                 => array( $this->article( array( 'potentialAction' => 'x' ) ), 'not allowed: potentialAction' ),
			'a key of another type'          => array( $this->article( array( 'sameAs' => array() ) ), 'not allowed: sameAs' ),
			'a key in another case'          => array( $this->article( array( 'Headline' => 'x' ) ), 'not allowed: Headline' ),
			'an unknown key in the author'   => array( $this->article( array( 'author' => $person + array( 'email' => 'maya@example.org' ) ) ), 'json_ld.author holds a key that is not allowed: email' ),
			'an unknown key in the page'     => array( $this->article( array( 'mainEntityOfPage' => $page + array( 'author' => $person ) ) ), 'json_ld.mainEntityOfPage holds a key' ),
			'an unknown key in the reviewer' => array( $this->article( array( 'mainEntityOfPage' => $page + array( 'reviewedBy' => $person + array( 'x' => 'x' ) ) ) ), 'json_ld.mainEntityOfPage.reviewedBy holds a key' ),
			'another context'                => array( $this->article( array( '@context' => 'https://example.org/context.json' ) ), '@context must be https://schema.org' ),
			'a context object'               => array( $this->article( array( '@context' => array( '@vocab' => 'https://example.org/' ) ) ), '@context must be https://schema.org' ),
			'an author as text'              => array( $this->article( array( 'author' => 'Maya Lin' ) ), 'json_ld.author must be an object' ),
			'a list of authors'              => array( $this->article( array( 'author' => array( $person ) ) ), 'json_ld.author must be an object' ),
			'an Organization as the author'  => array( $this->article( array( 'author' => array( '@type' => 'Organization' ) ) ), 'json_ld.author.@type must be Person' ),
			'the page as an address'         => array( $this->article( array( 'mainEntityOfPage' => 'https://example.org/' ) ), 'json_ld.mainEntityOfPage must be an object' ),
			'a headline as a list'           => array( $this->article( array( 'headline' => array( 'Worms' ) ) ), 'json_ld.headline must be plain text' ),
			'a headline as a number'         => array( $this->article( array( 'headline' => 7 ) ), 'json_ld.headline must be plain text' ),
			'a headline as null'             => array( $this->article( array( 'headline' => null ) ), 'json_ld.headline must be plain text' ),
			'a control character'            => array( $this->article( array( 'headline' => "Worms\x00" ) ), 'json_ld.headline must be plain text' ),
			'deep nesting'                   => array( $this->article( array( 'description' => $deep ) ), 'json_ld.description must be plain text' ),
			'deep nesting in an address'     => array( $this->article( array( 'image' => array( array( 'https://example.org/a.jpg' ) ) ) ), 'json_ld.image must hold only https' ),
			'an image object'                => array( $this->article( array( 'image' => array( 'url' => 'https://example.org/a.jpg' ) ) ), 'json_ld.image must be an https address' ),
			'sameAs as an address'           => array( $this->article( array( 'author' => $person + array( 'sameAs' => 'https://example.org/' ) ) ), 'sameAs must be a list of up to 5' ),
			'sameAs as an object'            => array( $this->article( array( 'author' => $person + array( 'sameAs' => array( 'a' => 'https://example.org/' ) ) ) ), 'sameAs must be a list of up to 5' ),
			'six sameAs'                     => array( $this->article( array( 'author' => $person + array( 'sameAs' => array_fill( 0, 6, 'https://example.org/' ) ) ) ), 'sameAs must be a list of up to 5' ),
			'a script in sameAs'             => array( $this->article( array( 'author' => $person + array( 'sameAs' => array( 'https://example.org/', 'javascript:alert(1)' ) ) ) ), 'sameAs must hold only https' ),
		);
	}

	/**
	 * A refused value answers 400 and leaves the stored one.
	 *
	 * @dataProvider refused_values
	 *
	 * @param mixed  $value  Value sent.
	 * @param string $reason Text the reason holds.
	 */
	public function test_anything_else_is_refused_and_the_stored_article_stays( $value, $reason ) {
		$this->assert_refused( $value, $reason );
	}

	public function test_addresses_must_be_https() {
		$refused = array( '', 'http://example.org/', 'example.org', '//example.org/', 'https://', 'https:///path', 'ftp://example.org/', 'javascript:alert(1)//https://', "https://example.org/\n", 'https://example.org/a b', 'https://example.org/"><script>', 'https://example.org/\\', 7, null );
		$place   = array(
			'url'    => function ( $address ) {
				return array( 'url' => $address );
			},
			'@id'    => function ( $address ) {
				return array( '@id' => $address );
			},
			'image'  => function ( $address ) {
				return array( 'image' => $address );
			},
			'author' => function ( $address ) {
				return array(
					'author' => array(
						'@type' => 'Person',
						'url'   => $address,
					),
				);
			},
			'page'   => function ( $address ) {
				return array(
					'mainEntityOfPage' => array(
						'@type' => 'WebPage',
						'@id'   => $address,
					),
				);
			},
		);

		foreach ( $place as $name => $changes ) {
			foreach ( $refused as $address ) {
				$value = wp_json_encode( $this->article( $changes( $address ) ) );
				$error = Rext_AI_JSON_LD::parse( $value );
				$this->assertWPError( $error, $name . ': ' . wp_json_encode( $address ) );
				$this->assertStringContainsString( 'https address', $error->get_error_data()['reason'] );
			}
		}
	}

	public function test_a_single_image_address_and_a_long_address_are_taken() {
		$article = $this->article( array( 'image' => 'https://example.org/' . str_repeat( 'a', 600 ) . '.jpg' ) );
		$this->store( $article );
		$this->assertSame( $article, $this->stored() );
	}

	public function test_text_may_have_500_characters_whatever_their_bytes() {
		$article = $this->article( array( 'headline' => str_repeat( '🪱', 500 ) ) );
		$this->store( $article );
		$this->assertSame( $article, $this->stored() );

		$this->assert_refused( $this->article( array( 'headline' => str_repeat( 'é', 501 ) ) ), 'json_ld.headline is over 500 characters' );
	}

	public function test_the_size_limit_is_20_kb_of_the_value_as_sent() {
		$json = wp_json_encode( $this->article() );
		// Spaces inside the object count, those around the value don't.
		$fits = '{' . str_repeat( ' ', 20480 - strlen( $json ) ) . substr( $json, 1 );

		$response = $this->call( 'PUT', '/posts/' . $this->post_id, '{"json_ld":  ' . $fits . '  }' );
		$this->assertSame( 200, $response->get_status() );

		$this->assert_body_refused( '{"json_ld":{ ' . substr( $fits, 1 ) . '}', 'over 20480 bytes' );
	}

	public function test_a_25_kb_article_is_refused() {
		$this->assert_refused( $this->article( array( 'image' => array_fill( 0, 5, 'https://example.org/' . str_repeat( 'a', 5000 ) ) ) ), 'over 20480 bytes' );
	}

	// ========== Reading the value as sent ==========

	public function test_the_value_is_read_out_of_the_body_as_sent() {
		$cases = array(
			'{"json_ld":{"a":1}}'                          => '{"a":1}',
			" {\n\"json_ld\" :\t[ 1 , {\"b\":[]} ] \r\n} " => '[ 1 , {"b":[]} ]',
			'{"title":"a","json_ld":null}'                 => 'null',
			'{"json_ld":null,"title":"a"}'                 => 'null',
			'{"content":"\"json_ld\":{\"x\":1},}","json_ld":"\\\\"}' => '"\\\\"',
			'{"x":{"json_ld":1},"y":["json_ld",{"json_ld":2}],"json_ld":3}' => '3',
			'{"json_ld":1,"json_ld":2}'                    => '2',
			'{"json\u005fld":true}'                        => 'true',
			'{"x":{"json_ld":1}}'                          => null,
			'{"x":"json_ld"}'                              => null,
			'{}'                                           => null,
		);

		foreach ( $cases as $body => $expected ) {
			$decoded = json_decode( $body, true );
			$this->assertIsArray( $decoded, $body );
			$this->assertSame( $expected, Rext_AI_JSON_LD::get_raw_member( $body, 'json_ld' ), $body );
			if ( null !== $expected ) {
				$this->assertSame( $decoded['json_ld'], json_decode( $expected, true ), $body );
			}
		}
	}

	public function test_text_that_is_not_json_does_not_hang_the_reader() {
		$body = '{"title":"a\"b","json_ld":{"a":["b\\\\"]}}';
		foreach ( range( 0, strlen( $body ) - 1 ) as $length ) {
			$this->assertNull( Rext_AI_JSON_LD::get_raw_member( substr( $body, 0, $length ), 'json_ld' ) );
		}
	}

	// ========== The rest of the post ==========

	public function test_json_ld_alone_changes_nothing_else_of_the_post() {
		global $wpdb;
		$content = '<iframe src="https://example.org/"></iframe><script>var a = "\\\\";</script>';
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_content'      => $content,
				'post_modified'     => '2026-01-02 03:04:05',
				'post_modified_gmt' => '2026-01-02 03:04:05',
			),
			array( 'ID' => $this->post_id )
		);
		clean_post_cache( $this->post_id );
		$before  = get_post( $this->post_id, ARRAY_A );
		$cleaned = did_action( 'clean_post_cache' );

		$this->store( $this->article() );
		$this->assertSame( $before, get_post( $this->post_id, ARRAY_A ) );
		$this->assertGreaterThan( $cleaned, did_action( 'clean_post_cache' ), 'Page caches should drop the page.' );

		$this->send( null );
		$this->assertSame( $before, get_post( $this->post_id, ARRAY_A ) );
		$this->assertSame( array(), wp_get_post_revisions( $this->post_id ) );
	}

	public function test_json_ld_goes_with_other_fields_in_one_update() {
		$response = $this->call(
			'PUT',
			'/posts/' . $this->post_id,
			array(
				'title'   => 'New title',
				'json_ld' => $this->article(),
				'tags'    => array( 'worms' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'stored', $response->get_data()['json_ld'] );
		$this->assertSame( 'New title', $response->get_data()['data']['title'] );
		$this->assertSame( array( 'worms' ), wp_get_post_tags( $this->post_id, array( 'fields' => 'names' ) ) );
		$this->assertSame( $this->article(), $this->stored() );
	}

	public function test_a_refused_json_ld_leaves_the_whole_post_as_it_was() {
		$before = get_post( $this->post_id, ARRAY_A );

		$response = $this->call(
			'PUT',
			'/posts/' . $this->post_id,
			array(
				'title'      => 'New title',
				'content'    => 'New content',
				'status'     => 'draft',
				'categories' => array( 'New category' ),
				'tags'       => array( 'worms' ),
				'json_ld'    => array( '@type' => 'Organization' ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'json_ld_refused', $response->get_data()['code'] );
		$this->assertSame( $before, get_post( $this->post_id, ARRAY_A ) );
		$this->assertSame( array(), wp_get_post_tags( $this->post_id ) );
		$this->assertNull( term_exists( 'New category', 'category' ) );
		$this->assertFalse( metadata_exists( 'post', $this->post_id, self::META_KEY ) );
	}

	public function test_an_update_without_json_ld_answers_as_before_and_leaves_the_stored_one() {
		$this->store( $this->article() );

		$response = $this->call( 'PUT', '/posts/' . $this->post_id, array( 'title' => 'New title' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'success', 'message', 'data' ), array_keys( $response->get_data() ) );
		$this->assertSame( 'New title', get_post( $this->post_id )->post_title );
		$this->assertSame( $this->article(), $this->stored() );

		$missing = $this->call( 'PUT', '/posts/999999', array( 'title' => 'New title' ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( array( 'success', 'message' ), array_keys( $missing->get_data() ) );
	}

	public function test_creating_a_post_takes_no_json_ld() {
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		$response = $this->call(
			'POST',
			'/posts',
			array(
				'title'   => 'Created',
				'json_ld' => $this->article(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayNotHasKey( 'json_ld', $response->get_data() );
		$this->assertFalse( metadata_exists( 'post', $response->get_data()['data']['id'], self::META_KEY ) );
	}

	public function test_a_failed_save_is_not_answered_as_stored() {
		add_filter( 'update_post_metadata', '__return_false' );
		$response = $this->send( $this->article() );

		$this->assertSame( 500, $response->get_status() );
		$this->assertArrayNotHasKey( 'json_ld', $response->get_data() );
	}

	public function test_a_revision_is_refused_and_its_post_untouched() {
		$revision = wp_save_post_revision( $this->post_id );
		if ( ! $revision ) {
			$revision = _wp_put_post_revision( $this->post_id );
		}
		$response = $this->call( 'PUT', '/posts/' . $revision, array( 'json_ld' => $this->article() ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'json_ld_refused', $response->get_data()['code'] );
		$this->assertSame( '', $this->stored() );
	}

	// ========== Who may send it ==========

	public function test_it_needs_the_key_and_the_edit_posts_permission() {
		$body = array( 'json_ld' => $this->article() );

		$this->assertSame( 401, $this->call( 'PUT', '/posts/' . $this->post_id, $body, '' )->get_status() );
		$this->assertSame( 401, $this->call( 'PUT', '/posts/' . $this->post_id, $body, 'rext_wrong' )->get_status() );

		$this->set_permission( 'edit_posts', false );
		$this->assertSame( 403, $this->send( $this->article() )->get_status() );
		$this->assertSame( '', $this->stored() );
	}

	// ========== Removing the plugin ==========

	public function test_uninstalling_removes_it() {
		$this->store( $this->article() );
		update_post_meta( $this->post_id, 'other_meta', 'kept' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'rext-ai-publisher/class-rext-ai.php' );
		}
		require dirname( __DIR__ ) . '/uninstall.php';
		wp_cache_flush();

		$this->assertFalse( metadata_exists( 'post', $this->post_id, self::META_KEY ) );
		$this->assertSame( 'kept', get_post_meta( $this->post_id, 'other_meta', true ) );
	}
}
