<?php
/**
 * Rext AI Pages Class
 *
 * Creates and reads pages. A page is only ever created as a draft.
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
	 * Create a draft page
	 *
	 * Takes the title, content, slug, featured_media, seo and rext_content_id; anything else sent,
	 * a status included, is ignored. The page is saved whole or not at all.
	 *
	 * @param array|null $data Page data from the API request.
	 * @return array|WP_Error Page data on success, WP_Error on failure.
	 */
	public function create_page( $data ) {
		$fields = $this->read_fields( is_array( $data ) ? $data : array() );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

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

		return array(
			'id'        => $page_id,
			'status'    => 'draft',
			'link'      => get_permalink( $page_id ),
			// WordPress's get_edit_post_link() is empty here: a request with the API key has no user.
			'edit_link' => admin_url( 'post.php?post=' . $page_id . '&action=edit' ),
		);
	}

	/**
	 * Get a page's status, address and content id
	 *
	 * @param int $page_id The page ID.
	 * @return array|WP_Error Page data on success, WP_Error when it isn't a page or is in the trash.
	 */
	public function get_page( $page_id ) {
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type || 'trash' === $page->post_status ) {
			return new WP_Error( 'page_not_found', __( 'Page not found.', 'rext-ai-publisher' ), array( 'status' => 404 ) );
		}

		return array(
			'id'              => $page->ID,
			'status'          => $page->post_status,
			'link'            => get_permalink( $page ),
			'post_type'       => 'page',
			'rext_content_id' => (string) get_post_meta( $page->ID, self::CONTENT_ID_META, true ),
		);
	}

	/**
	 * Check and clean the fields of a new page
	 *
	 * @param array $data Data as sent.
	 * @return array|WP_Error The title, content, slug, image_id, seo and content_id, or why they are refused.
	 */
	private function read_fields( $data ) {
		foreach ( array( 'title', 'content', 'slug' ) as $field ) {
			if ( isset( $data[ $field ] ) && ! is_string( $data[ $field ] ) ) {
				return $this->invalid_field( $field );
			}
		}

		$title = sanitize_text_field( $data['title'] ?? '' );
		if ( '' === $title ) {
			return new WP_Error( 'missing_title', __( 'Page title is required.', 'rext-ai-publisher' ), array( 'status' => 400 ) );
		}

		$content_id = $data['rext_content_id'] ?? '';
		if ( ! is_string( $content_id ) && ! is_int( $content_id ) ) {
			return $this->invalid_field( 'rext_content_id' );
		}
		$content_id = sanitize_text_field( (string) $content_id );
		if ( '' === $content_id ) {
			return new WP_Error( 'missing_content_id', __( 'The Rext AI content ID is required.', 'rext-ai-publisher' ), array( 'status' => 400 ) );
		}

		$image_id = filter_var( $data['featured_media'] ?? 0, FILTER_VALIDATE_INT );
		if ( false === $image_id || $image_id < 0 || ( $image_id > 0 && ! wp_attachment_is_image( $image_id ) ) ) {
			return $this->invalid_field( 'featured_media' );
		}

		$seo = $data['seo'] ?? array();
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

		return array(
			'title'      => $title,
			'content'    => wp_kses_post( $data['content'] ?? '' ),
			'slug'       => sanitize_title( $data['slug'] ?? '' ),
			'image_id'   => $image_id,
			'seo'        => $seo,
			'content_id' => $content_id,
		);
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
