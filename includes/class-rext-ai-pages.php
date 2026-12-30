<?php
/**
 * Rext AI Pages Class
 *
 * Creates and reads pages, and changes only those that are Rext AI's own drafts.
 *
 * @package Rext_AI
 * @since 1.2.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Rext_AI_Pages
 *
 * Manages page operations for the Rext AI plugin.
 */
class Rext_AI_Pages {

	/**
	 * Post meta that marks a page as Rext AI's own. The underscore keeps it out of WordPress's REST API
	 * and its Custom Fields box.
	 */
	const CONTENT_ID_META = '_rext_ai_content_id';

	/**
	 * Post meta that holds the page's own ID, written last when a page is created. A copy somebody makes
	 * of the page takes all its meta along, and is known by this: it holds another page's ID.
	 */
	const PAGE_ID_META = '_rext_ai_page_id';

	/**
	 * How long a create waits for another one with the same content id, in seconds
	 *
	 * @var int
	 */
	protected $lock_seconds = 10;

	/**
	 * Create a draft page, or answer with the one that is there
	 *
	 * Takes the title, content, slug, featured_media, seo and rext_content_id; anything else sent,
	 * a status included, is ignored. The page is saved whole or not at all. A draft of Rext AI's with
	 * the same content id is the page of an earlier request whose answer was lost: it is left as it is.
	 *
	 * @param array|null $data Page data from the API request.
	 * @return array|WP_Error Page data on success, with existing when it was there, WP_Error on failure.
	 */
	public function create_page( $data ) {
		$fields = $this->read_fields( is_array( $data ) ? $data : array() );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		$lock = $this->lock( $fields['content_id'] );
		if ( false === $lock ) {
			return new WP_Error( 'page_being_saved', __( 'This page is being saved by another request. Try again in a moment.', 'rext-ai-publisher' ), array( 'status' => 409 ) );
		}

		try {
			$existing = $this->find_own_draft( $fields['content_id'] );
			return $existing
				? $this->describe( $existing ) + array( 'existing' => true )
				: $this->insert_page( $fields );
		} finally {
			$this->unlock( $lock );
		}
	}

	/**
	 * Update a page of Rext AI's that is still a draft
	 *
	 * Takes the fields a create takes, and changes only those it is sent. The content id has to be the
	 * page's own. With if_version, the page has to be as it was when an answer gave that version:
	 * somebody may have worked on it in WordPress since. The structured data is no part of the version.
	 *
	 * @param int         $page_id The page ID.
	 * @param array|null  $data    Page data from the API request.
	 * @param string|null $json_ld The json_ld field's JSON text as sent, or null when it wasn't sent.
	 * @return array|WP_Error Page data on success, WP_Error on failure.
	 * @throws RuntimeException Only one of another plugin's.
	 */
	public function update_page( $page_id, $data, $json_ld = null ) {
		$data = is_array( $data ) ? $data : array();
		if ( ! $this->is_page( $page_id ) ) {
			return $this->not_found();
		}
		$content_id = $data['rext_content_id'] ?? '';
		$allowed    = $this->check_own_draft( $page_id, $content_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$fields = $this->read_changes( $data );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$unchanged = $this->check_version( $page_id, $data );
		if ( is_wp_error( $unchanged ) ) {
			return $unchanged;
		}

		// Checked before anything is written, so a refused one leaves the page as it was.
		$markup = null;
		if ( null !== $json_ld ) {
			$markup = Rext_AI_JSON_LD::parse( $json_ld, true );
			if ( is_wp_error( $markup ) ) {
				Rext_AI_Logger::warning(
					'Structured data refused',
					array(
						'post_id' => $page_id,
						'reason'  => $markup->get_error_data()['reason'],
					)
				);
				return $markup;
			}

			// Sent alone, it only touches post meta: the page isn't saved again, so its date and its text stay.
			if ( array() === $fields ) {
				return $this->save_json_ld( $page_id, $markup );
			}
		}

		// And once more where WordPress is about to write: somebody may save the page in between.
		$refusal = null;
		$look    = function ( $post_id ) use ( &$look, &$refusal, $page_id, $content_id, $data ) {
			if ( (int) $post_id !== $page_id ) {
				return;
			}
			remove_action( 'pre_post_update', $look, PHP_INT_MAX );

			$unchanged = $this->check_version( $page_id, $data );
			$allowed   = $this->check_own_draft( $page_id, $content_id );
			$refusal   = is_wp_error( $allowed ) ? $allowed : $unchanged;
			if ( is_wp_error( $refusal ) ) {
				// The only way to keep WordPress from writing here.
				throw new RuntimeException( 'The page is left as it is.' );
			}
		};
		add_action( 'pre_post_update', $look, PHP_INT_MAX );
		try {
			$result = rext_ai()->posts->update_post( $page_id, $fields + array( 'rext_content_id' => $content_id ) );
		} catch ( RuntimeException $stopped ) {
			if ( ! is_wp_error( $refusal ) ) {
				// Another plugin's.
				throw $stopped;
			}
			return $refusal;
		} finally {
			remove_action( 'pre_post_update', $look, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return null === $json_ld ? $this->describe( $page_id ) : $this->save_json_ld( $page_id, $markup );
	}

	/**
	 * Save a page's structured data and nothing else of the page
	 *
	 * @param int        $page_id The page ID.
	 * @param array|null $markup  The checked object, or null to delete the stored one.
	 * @return array|WP_Error Page data on success, WP_Error on failure.
	 */
	private function save_json_ld( $page_id, $markup ) {
		$saved = rext_ai()->posts->save_json_ld( $page_id, $markup );

		return is_wp_error( $saved )
			? $saved
			: $this->describe( $page_id ) + array( 'json_ld' => null === $markup ? 'deleted' : 'stored' );
	}

	/**
	 * Move a page of Rext AI's that is still a draft to the trash
	 *
	 * Never more than that: a site without a trash keeps the page.
	 *
	 * @param int $page_id The page ID.
	 * @return array|WP_Error Page data on success, WP_Error on failure.
	 */
	public function trash_page( $page_id ) {
		if ( ! $this->is_page( $page_id ) ) {
			return $this->not_found();
		}
		$allowed = $this->check_own_draft( $page_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! $this->has_trash() ) {
			return new WP_Error( 'trash_is_off', __( 'The trash is switched off on this site, so WordPress would delete the page for good. Delete it in WordPress if you no longer need it.', 'rext-ai-publisher' ), array( 'status' => 409 ) );
		}

		$title = get_post( $page_id )->post_title;
		rext_ai()->posts->trash( $page_id );

		// Another plugin can step in, and WordPress doesn't say so.
		if ( 'trash' !== get_post_status( $page_id ) ) {
			Rext_AI_Logger::error( 'Failed to delete page', array( 'post_id' => $page_id ) );
			return new WP_Error( 'delete_failed', __( 'The page could not be moved to the trash.', 'rext-ai-publisher' ), array( 'status' => 500 ) );
		}

		Rext_AI_Logger::info(
			'Page trashed',
			array(
				'post_id' => $page_id,
				'title'   => $title,
			)
		);

		return array(
			'id'      => $page_id,
			'status'  => 'trash',
			'trashed' => true,
		);
	}

	/**
	 * Check that a page is Rext AI's own and still a draft, the only kind that Rext AI changes
	 *
	 * @param int   $page_id    The page ID.
	 * @param mixed $content_id The content id a request names, when it has to name the page's own.
	 * @return true|WP_Error
	 */
	public function check_own_draft( $page_id, $content_id = null ) {
		$this->forget( $page_id );
		$stored = $this->is_page( $page_id ) ? (string) get_post_meta( $page_id, self::CONTENT_ID_META, true ) : '';
		$named  = is_string( $content_id ) || is_int( $content_id ) ? sanitize_text_field( (string) $content_id ) : '';

		if (
			'' !== $stored
			&& (string) get_post_meta( $page_id, self::PAGE_ID_META, true ) === (string) $page_id
			&& ( null === $content_id || $named === $stored )
			&& 'draft' === get_post_status( $page_id )
		) {
			return true;
		}

		Rext_AI_Logger::warning( 'Page left as it is: not a draft of Rext AI\'s', array( 'post_id' => $page_id ) );

		return new WP_Error(
			'page_not_rext_ai_draft',
			__( 'Rext AI only changes a page that it created itself and that is still a draft.', 'rext-ai-publisher' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Check that a page still has the version a request names
	 *
	 * @param int   $page_id The page ID.
	 * @param array $data    Data as sent. An empty version is refused, never taken for none.
	 * @return true|WP_Error
	 */
	private function check_version( $page_id, $data ) {
		if ( ! array_key_exists( 'if_version', $data ) ) {
			return true;
		}
		if ( ! is_string( $data['if_version'] ) || '' === $data['if_version'] ) {
			return $this->invalid_field( 'if_version' );
		}

		$now = $this->read_state( $page_id );
		if ( $now['version'] === $data['if_version'] ) {
			return true;
		}

		Rext_AI_Logger::warning( 'Page left as it is: changed on the site', array( 'post_id' => $page_id ) );

		return new WP_Error(
			'page_changed',
			__( 'The page was changed on the site since Rext AI last read it, so nothing was written.', 'rext-ai-publisher' ),
			array(
				'status' => 409,
				'page'   => $now,
			)
		);
	}

	/**
	 * Have a page read from the database next: another request may have saved it since this one read it
	 *
	 * @param int $page_id The page ID.
	 */
	private function forget( $page_id ) {
		wp_cache_delete( $page_id, 'posts' );
		wp_cache_delete( $page_id, 'post_meta' );
	}

	/**
	 * Read when a page was last saved, and its version
	 *
	 * The version is made of what an update can write over: the title, text, slug, featured image and
	 * every SEO field, as they are stored. A save that changes none of them leaves it. Only its being
	 * the same or another means something.
	 *
	 * @param int $page_id The page ID.
	 * @return array The modified_gmt, in the form of WordPress's own API, and the version.
	 */
	private function read_state( $page_id ) {
		$this->forget( $page_id );
		$page = get_post( $page_id );
		$seo  = rext_ai()->seo->get_meta( $page_id );

		$date = $page->post_modified_gmt;
		if ( '0000-00-00 00:00:00' === $date ) {
			// WordPress leaves it empty on a draft that wasn't saved again since it was made.
			$date = get_gmt_from_date( $page->post_modified );
		}

		$parts = array( $page->post_title, $page->post_content, $page->post_name, (string) get_post_thumbnail_id( $page_id ) );
		foreach ( array( 'meta_title', 'meta_description', 'focus_keyword', 'canonical_url' ) as $name ) {
			$parts[] = (string) ( $seo['data'][ $name ] ?? '' );
		}
		foreach ( array( 'robots', 'robots_noindex', 'robots_nofollow' ) as $name ) {
			$value = $seo['data'][ $name ] ?? '';
			// What an SEO plugin stores for "nothing chosen" when somebody only saves the page.
			$parts[] = in_array( $value, array( '0', 'index', 'index, follow' ), true ) ? '' : (string) $value;
		}

		return array(
			'modified_gmt' => str_replace( ' ', 'T', $date ),
			'version'      => md5( serialize( $parts ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed: JSON has no form for text that isn't UTF-8.
		);
	}

	/**
	 * Insert a draft page with all its fields
	 *
	 * @param array $fields Fields from read_fields().
	 * @return array|WP_Error Page data on success, WP_Error on failure.
	 */
	private function insert_page( $fields ) {
		$page_id = 0;

		// Learns the new page's id as its content id, the first of its meta, is written: before other
		// plugins' meta and save hooks run, in case one of them fails.
		$note_id = function ( $check, $post_id, $meta_key, $meta_value ) use ( &$page_id, $fields ) {
			if ( ! $page_id && self::CONTENT_ID_META === $meta_key && $fields['content_id'] === $meta_value ) {
				$page_id = $post_id;
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $note_id, PHP_INT_MIN, 4 );

		try {
			// WordPress removes one level of slashes from what it is given.
			$result = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'page',
						'post_status'  => 'draft',
						'post_title'   => $fields['title'],
						'post_content' => $fields['content'],
						'post_name'    => $fields['slug'],
						'post_author'  => rext_ai()->posts->get_default_author(),
						// Written with the page, so not even a crash leaves one without its content id.
						'meta_input'   => array(
							self::CONTENT_ID_META => $fields['content_id'],
							'_rext_ai_created'    => current_time( 'mysql' ),
						),
					)
				),
				true
			);

			if ( ! is_wp_error( $result ) ) {
				$page_id = $result;
				$result  = $this->complete_page( $page_id, $fields );
			}
		} catch ( Throwable $error ) {
			$result = new WP_Error( 'exception', $error->getMessage() );
		} finally {
			remove_filter( 'update_post_metadata', $note_id, PHP_INT_MIN );
		}

		if ( is_wp_error( $result ) ) {
			return $this->undo_page( $page_id, $fields, $result );
		}

		Rext_AI_Logger::info(
			'Page created',
			array(
				'post_id'         => $page_id,
				'title'           => $fields['title'],
				'status'          => 'draft',
				'rext_content_id' => $fields['content_id'],
			)
		);

		return $this->describe( $page_id );
	}

	/**
	 * Get what the write routes answer of a page
	 *
	 * @param int $page_id The page ID.
	 * @return array
	 */
	private function describe( $page_id ) {
		$state = $this->read_state( $page_id );

		return array(
			'id'        => $page_id,
			'status'    => get_post_status( $page_id ),
			'link'      => get_permalink( $page_id ),
			// WordPress's get_edit_post_link() is empty here: a request with the API key has no user.
			'edit_link' => admin_url( 'post.php?post=' . $page_id . '&action=edit' ),
		) + $state;
	}

	/**
	 * Find the newest draft that Rext AI made for a content id
	 *
	 * @param string $content_id Rext AI's content id.
	 * @return int The page ID, or 0 when there is none.
	 */
	private function find_own_draft( $content_id ) {
		global $wpdb;

		// Asked of the database itself: another request may have made it a moment ago.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, c.meta_value FROM $wpdb->posts p
				INNER JOIN $wpdb->postmeta c ON c.post_id = p.ID AND c.meta_key = %s AND c.meta_value = %s
				INNER JOIN $wpdb->postmeta o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = p.ID
				WHERE p.post_type = 'page' AND p.post_status = 'draft'
				ORDER BY p.ID DESC",
				self::CONTENT_ID_META,
				$content_id,
				self::PAGE_ID_META
			)
		);
		foreach ( $found as $row ) {
			// The database takes "A" for "a".
			if ( $content_id === $row->meta_value ) {
				return (int) $row->ID;
			}
		}

		return 0;
	}

	/**
	 * Let one create for a content id run at a time
	 *
	 * The database lets the lock go by itself when a request dies.
	 *
	 * @param string $content_id Rext AI's content id.
	 * @return string|false The lock's name, or false when another request holds it.
	 */
	private function lock( $content_id ) {
		global $wpdb;
		$name = 'rext_ai_' . md5( DB_NAME . $wpdb->prefix . $content_id );

		// A database without such locks answers nothing, and the page is saved as it would be without.
		$quiet = $wpdb->suppress_errors( true );
		$got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $this->lock_seconds ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( $quiet );

		return '0' === (string) $got ? false : $name;
	}

	/**
	 * Let a lock go
	 *
	 * @param string $name The lock's name.
	 */
	private function unlock( $name ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( $quiet );
	}

	/**
	 * Check if an ID is a page's
	 *
	 * @param int $page_id ID.
	 * @return bool
	 */
	private function is_page( $page_id ) {
		// WordPress takes 0 for the current post.
		return $page_id > 0 && 'page' === get_post_type( $page_id );
	}

	/**
	 * Check if the site has a trash. Without one, WordPress deletes what it is told to trash.
	 *
	 * @return bool
	 */
	protected function has_trash() {
		return (bool) EMPTY_TRASH_DAYS;
	}

	/**
	 * Build the answer for an ID that isn't a page's
	 *
	 * @return WP_Error
	 */
	private function not_found() {
		return new WP_Error( 'page_not_found', __( 'Page not found.', 'rext-ai-publisher' ), array( 'status' => 404 ) );
	}

	/**
	 * Get a page's status, address, content id, version and when it was last saved
	 *
	 * One in the trash is told as that: it can come back, a deleted one can't. One that is scheduled says when.
	 *
	 * @param int $page_id The page ID.
	 * @return array|WP_Error Page data on success, WP_Error when it isn't a page.
	 */
	public function get_page( $page_id ) {
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type ) {
			return $this->not_found();
		}

		$answer = array(
			'id'              => $page->ID,
			'status'          => $page->post_status,
			'link'            => get_permalink( $page ),
			'post_type'       => 'page',
			'rext_content_id' => (string) get_post_meta( $page->ID, self::CONTENT_ID_META, true ),
		) + $this->read_state( $page->ID );

		if ( 'future' === $page->post_status ) {
			// By the name and in the form of WordPress's own API.
			$answer['date_gmt'] = str_replace( ' ', 'T', $page->post_date_gmt );
		}

		return $answer;
	}

	/**
	 * Check and clean the fields of a new page
	 *
	 * @param array $data Data as sent.
	 * @return array|WP_Error The title, content, slug, image_id, seo and content_id, or why they are refused.
	 */
	private function read_fields( $data ) {
		$sent = $this->read_changes( array( 'title' => $data['title'] ?? '' ) + $data );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		$content_id = $data['rext_content_id'] ?? '';
		if ( ! is_string( $content_id ) && ! is_int( $content_id ) ) {
			return $this->invalid_field( 'rext_content_id' );
		}
		$content_id = sanitize_text_field( (string) $content_id );
		if ( '' === $content_id ) {
			return new WP_Error( 'missing_content_id', __( 'The Rext AI content ID is required.', 'rext-ai-publisher' ), array( 'status' => 400 ) );
		}

		return array(
			'title'      => sanitize_text_field( $sent['title'] ),
			'content'    => wp_kses_post( $sent['content'] ?? '' ),
			'slug'       => sanitize_title( $sent['slug'] ?? '' ),
			'image_id'   => $sent['featured_image'] ?? 0,
			'seo'        => $sent['seo'] ?? array(),
			'content_id' => $content_id,
		);
	}

	/**
	 * Check the fields of a page that a request names
	 *
	 * @param array $data Data as sent. A field that is null counts as not sent.
	 * @return array|WP_Error The title, content, slug, featured_image and seo as update_post() takes them,
	 *                        those that were sent, or why they are refused.
	 */
	private function read_changes( $data ) {
		$sent = array();
		foreach ( array( 'title', 'content', 'slug' ) as $field ) {
			if ( ! isset( $data[ $field ] ) ) {
				continue;
			}
			if ( ! is_string( $data[ $field ] ) ) {
				return $this->invalid_field( $field );
			}
			$sent[ $field ] = $data[ $field ];
		}
		if ( isset( $sent['title'] ) && '' === sanitize_text_field( $sent['title'] ) ) {
			return new WP_Error( 'missing_title', __( 'Page title is required.', 'rext-ai-publisher' ), array( 'status' => 400 ) );
		}

		if ( isset( $data['featured_media'] ) ) {
			$image_id = filter_var( $data['featured_media'], FILTER_VALIDATE_INT );
			if ( false === $image_id || $image_id < 0 || ( $image_id > 0 && ! wp_attachment_is_image( $image_id ) ) ) {
				return $this->invalid_field( 'featured_media' );
			}
			$sent['featured_image'] = $image_id;
		}

		if ( isset( $data['seo'] ) ) {
			$seo = $data['seo'];
			if ( ! is_array( $seo ) ) {
				return $this->invalid_field( 'seo' );
			}
			foreach ( $seo as $name => $value ) {
				if ( null === $value ) {
					unset( $seo[ $name ] );
				} elseif ( ! is_scalar( $value ) ) {
					return $this->invalid_field( 'seo' );
				}
			}
			$sent['seo'] = $seo;
		}

		return $sent;
	}

	/**
	 * Build the error for a field of the wrong kind
	 *
	 * @param string $field Field name.
	 * @return WP_Error
	 */
	private function invalid_field( $field ) {
		return new WP_Error(
			'invalid_field',
			sprintf(
				/* translators: %s: name of a field in the API request */
				__( 'The %s field is not valid.', 'rext-ai-publisher' ),
				$field
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Set a new page's image and SEO fields, and check what WordPress stored
	 *
	 * @param int   $page_id The page ID.
	 * @param array $fields  Fields from read_fields().
	 * @return true|WP_Error
	 */
	private function complete_page( $page_id, $fields ) {
		if ( $fields['image_id'] && ! set_post_thumbnail( $page_id, $fields['image_id'] ) ) {
			return new WP_Error( 'image_not_set', 'The featured image was not set.' );
		}

		if ( $fields['seo'] ) {
			$seo = $this->save_seo( $page_id, $fields['seo'] );
			if ( is_wp_error( $seo ) ) {
				return $seo;
			}
		}

		// Another plugin can change what is saved. Rext AI's page is a draft that carries its content id.
		$page = get_post( $page_id );
		if ( ! $page || 'page' !== $page->post_type || 'draft' !== $page->post_status ) {
			return new WP_Error( 'not_a_draft', 'The site did not keep the page as a draft.' );
		}
		if ( get_post_meta( $page_id, self::CONTENT_ID_META, true ) !== $fields['content_id'] ) {
			return new WP_Error( 'content_id_not_stored', 'The content ID was not stored.' );
		}

		// Last, so that a page an earlier request left half made is never taken for a whole one.
		if ( ! update_post_meta( $page_id, self::PAGE_ID_META, $page_id ) ) {
			return new WP_Error( 'page_id_not_stored', 'The page was not marked as Rext AI\'s own.' );
		}

		return true;
	}

	/**
	 * Set a new page's SEO fields, and check that they were stored
	 *
	 * @param int   $page_id The page ID.
	 * @param array $fields  SEO fields.
	 * @return true|WP_Error
	 */
	private function save_seo( $page_id, $fields ) {
		$seo   = rext_ai()->seo;
		$saved = $seo->update_meta( $page_id, $fields );
		if ( is_wp_error( $saved ) ) {
			// A site without a supported SEO plugin has nowhere to keep them, as with a post.
			return 'no_seo_plugin' === $saved->get_error_code() ? true : $saved;
		}

		// update_meta() doesn't say when a write fails. Only a missing value counts as one: an SEO plugin
		// may store a value in its own form.
		$stored = $seo->get_meta( $page_id );
		foreach ( $saved['updated'] as $name => $value ) {
			if ( ! empty( $value ) && empty( $stored['data'][ $name ] ) ) {
				return new WP_Error( 'seo_not_stored', 'The SEO field ' . $name . ' was not stored.' );
			}
		}

		return true;
	}

	/**
	 * Remove a page that could not be saved whole, and say so
	 *
	 * @param int      $page_id The page ID, or 0 when none was made.
	 * @param array    $fields  Fields from read_fields().
	 * @param WP_Error $cause   What went wrong, for the activity log.
	 * @return WP_Error
	 */
	private function undo_page( $page_id, $fields, $cause ) {
		try {
			$removed = ! $page_id || wp_delete_post( $page_id, true );
		} catch ( Throwable $error ) {
			// Another plugin's delete hook failed; the page may be gone all the same.
			$removed = ! get_post( $page_id );
		}

		Rext_AI_Logger::error(
			'Failed to create page',
			array(
				'error'           => $cause->get_error_message(),
				'title'           => $fields['title'],
				'rext_content_id' => $fields['content_id'],
				'left_behind'     => $removed ? null : $page_id,
			)
		);

		$message = $removed
			? __( 'The page could not be saved, so nothing was added to the site. The activity log says why.', 'rext-ai-publisher' )
			: sprintf(
				/* translators: %d: page ID */
				__( 'The page could not be saved, and its unfinished draft (ID %d) could not be removed. The activity log says why.', 'rext-ai-publisher' ),
				$page_id
			);

		return new WP_Error( 'page_not_saved', $message, array( 'status' => 500 ) );
	}
}
