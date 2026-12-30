<?php
/**
 * Rext AI Posts Class
 *
 * Handles post creation, updating, and management.
 *
 * @package Rext_AI
 * @since 1.0.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Rext_AI_Posts
 *
 * Manages post operations for the Rext AI plugin.
 */
class Rext_AI_Posts {

	/**
	 * Constructor
	 */
	public function __construct() {
		// Hook into post status changes for webhooks.
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
	}

	/**
	 * Create a new post
	 *
	 * @param array $data Post data from API request.
	 * @return array|WP_Error Post data on success, WP_Error on failure.
	 */
	public function create_post( $data ) {
		// Sanitize and validate data.
		$title           = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
		$content         = isset( $data['content'] ) ? wp_kses_post( $data['content'] ) : '';
		$excerpt         = isset( $data['excerpt'] ) ? sanitize_textarea_field( $data['excerpt'] ) : '';
		$status          = isset( $data['status'] ) ? sanitize_text_field( $data['status'] ) : 'draft';
		$slug            = isset( $data['slug'] ) ? sanitize_title( $data['slug'] ) : '';
		$rext_content_id = isset( $data['rext_content_id'] ) ? sanitize_text_field( $data['rext_content_id'] ) : '';

		// Validate required fields.
		if ( empty( $title ) ) {
			return new WP_Error( 'missing_title', __( 'Post title is required.', 'rext-ai-publisher' ), array( 'status' => 400 ) );
		}

		// Validate status.
		$allowed_statuses = array( 'publish', 'draft', 'pending', 'future', 'private' );
		if ( ! in_array( $status, $allowed_statuses, true ) ) {
			$status = 'draft';
		}

		// Resolve author.
		$author_id = $this->resolve_author( $data );

		// Prepare post data.
		$post_data = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_status'  => $status,
			'post_author'  => $author_id,
			'post_type'    => 'post',
		);

		// Add slug if provided.
		if ( ! empty( $slug ) ) {
			$post_data['post_name'] = $slug;
		}

		// Handle scheduled posts.
		if ( 'future' === $status && ! empty( $data['scheduled_date'] ) ) {
			$scheduled_date = $this->parse_date( $data['scheduled_date'] );
			if ( $scheduled_date ) {
				$post_data['post_date']     = $scheduled_date;
				$post_data['post_date_gmt'] = get_gmt_from_date( $scheduled_date );
			}
		}

		// Insert post. WordPress takes one level of backslashes away from what it is given.
		$post_id = wp_insert_post( wp_slash( $post_data ), true );

		if ( is_wp_error( $post_id ) ) {
			Rext_AI_Logger::error(
				'Failed to create post',
				array(
					'error' => $post_id->get_error_message(),
					'title' => $title,
				)
			);
			return $post_id;
		}

		// Handle categories.
		if ( ! empty( $data['categories'] ) ) {
			$this->set_categories( $post_id, $data['categories'] );
		}

		// Handle tags.
		if ( ! empty( $data['tags'] ) ) {
			$tags = is_array( $data['tags'] )
				? array_map( 'sanitize_text_field', $data['tags'] )
				: sanitize_text_field( $data['tags'] );
			wp_set_post_tags( $post_id, wp_slash( $tags ) );
		}

		// Handle featured image.
		$featured_image_id = null;
		if ( ! empty( $data['featured_image'] ) ) {
			$featured_image_id = intval( $data['featured_image'] );
			set_post_thumbnail( $post_id, $featured_image_id );
		} elseif ( ! empty( $data['featured_image_url'] ) ) {
			$media  = rext_ai()->media;
			$result = $media->sideload_media(
				array(
					'url'     => $data['featured_image_url'],
					'post_id' => $post_id,
				)
			);
			if ( ! is_wp_error( $result ) ) {
				$featured_image_id = $result['id'];
				set_post_thumbnail( $post_id, $featured_image_id );
			}
		}

		// Handle SEO meta.
		if ( ! empty( $data['seo'] ) ) {
			$seo = rext_ai()->seo;
			$seo->update_meta( $post_id, $data['seo'] );
		}

		// Store Rext AI meta.
		update_post_meta( $post_id, '_rext_ai_content_id', wp_slash( $rext_content_id ) );
		update_post_meta( $post_id, '_rext_ai_created', current_time( 'mysql' ) );

		// Track in custom table.
		$this->track_post( $post_id, $rext_content_id, $status );

		// Log creation.
		Rext_AI_Logger::info(
			'Post created',
			array(
				'post_id'         => $post_id,
				'title'           => $title,
				'status'          => $status,
				'rext_content_id' => $rext_content_id,
			)
		);

		// Return post data.
		$post = get_post( $post_id );
		return array(
			'id'              => $post_id,
			'title'           => $post->post_title,
			'slug'            => $post->post_name,
			'status'          => $post->post_status,
			'url'             => get_permalink( $post_id ),
			'edit_url'        => get_edit_post_link( $post_id, 'raw' ),
			'author'          => intval( $post->post_author ),
			'published_at'    => $post->post_date,
			'rext_content_id' => $rext_content_id,
			'featured_image'  => $featured_image_id ? wp_get_attachment_url( $featured_image_id ) : null,
		);
	}

	/**
	 * Update an existing post
	 *
	 * @param int         $post_id The post ID.
	 * @param array       $data    Post data to update.
	 * @param string|null $json_ld The json_ld field's JSON text as sent, or null when it wasn't sent.
	 * @return array|WP_Error Updated post data on success, WP_Error on failure.
	 */
	public function update_post( $post_id, $data, $json_ld = null ) {
		// Verify post exists and is a Rext AI post.
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'rext-ai-publisher' ), array( 'status' => 404 ) );
		}

		// This route takes any post type's id. Of pages, Rext AI changes only its own drafts.
		if ( $this->belongs_to_a_page( $post_id ) ) {
			$allowed = $this->check_page( $post_id, $data['rext_content_id'] ?? '' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			// A page stays a draft, whatever is sent.
			unset( $data['status'], $data['scheduled_date'], $data['rext_content_id'] );
		}

		// Check json_ld before anything is written, so a refused one leaves the post as it was.
		$article = null;
		if ( null !== $json_ld ) {
			// WordPress saves a revision's meta on its post, so a revision is no place to store it.
			$article = wp_is_post_revision( $post_id )
				? Rext_AI_JSON_LD::refuse( 'the id is a revision, not a post' )
				: Rext_AI_JSON_LD::parse( $json_ld, $this->belongs_to_a_page( $post_id ) );
			if ( is_wp_error( $article ) ) {
				$error_data = $article->get_error_data();
				Rext_AI_Logger::warning(
					'Structured data refused',
					array(
						'post_id' => $post_id,
						'reason'  => $error_data['reason'],
					)
				);
				return $article;
			}

			// Sent alone, it only touches post meta. Saving the post again would change its modified
			// date and filter its content.
			if ( array( 'json_ld' ) === array_keys( $data ) ) {
				return $this->save_json_ld( $post_id, $article );
			}
		}

		// Prepare update data.
		$update_data = array( 'ID' => $post_id );

		if ( isset( $data['title'] ) ) {
			$update_data['post_title'] = sanitize_text_field( $data['title'] );
		}

		if ( isset( $data['content'] ) ) {
			$update_data['post_content'] = wp_kses_post( $data['content'] );
		}

		if ( isset( $data['excerpt'] ) ) {
			$update_data['post_excerpt'] = sanitize_textarea_field( $data['excerpt'] );
		}

		if ( isset( $data['status'] ) ) {
			$status           = sanitize_text_field( $data['status'] );
			$allowed_statuses = array( 'publish', 'draft', 'pending', 'future', 'private' );
			if ( in_array( $status, $allowed_statuses, true ) ) {
				$update_data['post_status'] = $status;
			}
		}

		if ( isset( $data['slug'] ) ) {
			$update_data['post_name'] = sanitize_title( $data['slug'] );
		}

		// Handle scheduled date.
		if ( isset( $data['scheduled_date'] ) && isset( $update_data['post_status'] ) && 'future' === $update_data['post_status'] ) {
			$scheduled_date = $this->parse_date( $data['scheduled_date'] );
			if ( $scheduled_date ) {
				$update_data['post_date']     = $scheduled_date;
				$update_data['post_date_gmt'] = get_gmt_from_date( $scheduled_date );
				// Without it WordPress dates a draft that had no date yet to now, and publishes it.
				$update_data['edit_date'] = true;
			}
		}

		// A field of its own, not `author`: Rext AI has always sent `author` with an update, also when
		// nobody changed it, and following that would undo a change of author made on the site.
		$author_id = empty( $data['update_author'] ) ? 0 : $this->find_new_author( $data['update_author'] );
		if ( $author_id ) {
			$update_data['post_author'] = $author_id;
		} elseif ( ! empty( $data['update_author'] ) ) {
			// Without the value, which could be an email address.
			Rext_AI_Logger::warning( 'Author not changed: no such author on this site', array( 'post_id' => $post_id ) );
		}

		// Update post.
		$result = $this->save_named_fields( $update_data );

		if ( is_wp_error( $result ) ) {
			Rext_AI_Logger::error(
				'Failed to update post',
				array(
					'post_id' => $post_id,
					'error'   => $result->get_error_message(),
				)
			);
			return $result;
		}

		// Handle categories.
		if ( isset( $data['categories'] ) ) {
			if ( array() === $data['categories'] ) {
				// WordPress files a post without a category under the site's default one.
				wp_set_post_categories( $post_id, array() );
			} else {
				$this->set_categories( $post_id, $data['categories'] );
			}
		}

		// Handle tags.
		if ( isset( $data['tags'] ) ) {
			$tags = is_array( $data['tags'] )
				? array_map( 'sanitize_text_field', $data['tags'] )
				: sanitize_text_field( $data['tags'] );
			wp_set_post_tags( $post_id, wp_slash( $tags ) );
		}

		// Handle featured image.
		if ( isset( $data['featured_image'] ) ) {
			if ( empty( $data['featured_image'] ) ) {
				delete_post_thumbnail( $post_id );
			} else {
				set_post_thumbnail( $post_id, intval( $data['featured_image'] ) );
			}
		} elseif ( isset( $data['featured_image_url'] ) ) {
			$media  = rext_ai()->media;
			$result = $media->sideload_media(
				array(
					'url'     => $data['featured_image_url'],
					'post_id' => $post_id,
				)
			);
			if ( ! is_wp_error( $result ) ) {
				set_post_thumbnail( $post_id, $result['id'] );
			}
		}

		// Handle SEO meta.
		if ( ! empty( $data['seo'] ) ) {
			$seo = rext_ai()->seo;
			$seo->update_meta( $post_id, $data['seo'] );
		}

		if ( null !== $json_ld ) {
			$saved = Rext_AI_JSON_LD::save( $post_id, $article );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		// Update tracking.
		$this->update_tracking( $post_id );

		// Log update.
		Rext_AI_Logger::info(
			'Post updated',
			array(
				'post_id' => $post_id,
				'title'   => get_the_title( $post_id ),
			)
		);

		// Return updated post data.
		return $this->get_post( $post_id );
	}

	/**
	 * Check if an ID is a page's or that of a page's revision, whose meta WordPress saves on the page
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private function belongs_to_a_page( $post_id ) {
		$revision_of = wp_is_post_revision( $post_id );

		return 'page' === get_post_type( $revision_of ? $revision_of : $post_id );
	}

	/**
	 * Check that Rext AI may change a page: the site allows it, and the page is a draft of Rext AI's
	 *
	 * @param int   $page_id    The page ID.
	 * @param mixed $content_id The content id a request names, when it has to name the page's own.
	 * @return true|WP_Error
	 */
	private function check_page( $page_id, $content_id = null ) {
		if ( rext_ai()->auth->has_permission( 'create_pages' ) ) {
			return rext_ai()->pages->check_own_draft( $page_id, $content_id );
		}

		Rext_AI_Logger::warning(
			'Permission denied',
			array(
				'permission' => 'create_pages',
				'post_id'    => $page_id,
			)
		);

		return rext_ai()->auth->pages_not_allowed();
	}

	/**
	 * Save a post's named fields and leave every other as it is stored
	 *
	 * An API request has no WordPress user, so WordPress would filter the stored content again (an
	 * embed an administrator added would go), empty a pending post's slug and move a draft's date.
	 * The rest is as in any update: the modified date, the revisions and what the site's own code does.
	 *
	 * @param array $update_data The post's ID and the fields the request names, by their columns.
	 * @return int|WP_Error The post ID on success, WP_Error on failure.
	 */
	private function save_named_fields( $update_data ) {
		return $this->keep_stored_fields(
			$update_data,
			function () use ( $update_data ) {
				// Left out, WordPress takes the stored template along, and answers with an error when the
				// theme doesn't have it, with half of the update written. Empty, it isn't looked at.
				return wp_update_post( wp_slash( $update_data + array( 'page_template' => '' ) ), true );
			}
		);
	}

	/**
	 * Run a save of a post, and put back the stored fields that it doesn't name
	 *
	 * @param array    $update_data The post's ID and the fields the save names, by their columns.
	 * @param callable $save        The save.
	 * @return mixed What the save returns.
	 */
	public function keep_stored_fields( $update_data, $save ) {
		$keep = function ( $fields, $postarr, $asked ) use ( &$keep, $update_data ) {
			// A site's own code can save another post on the way, or this one again after it.
			if ( (int) $postarr['ID'] !== $update_data['ID'] ) {
				return $fields;
			}
			// Or this one before it, as when WordPress says that a post is about to go to the trash.
			if ( isset( $update_data['post_status'] ) && ( $asked['post_status'] ?? '' ) !== $update_data['post_status'] ) {
				return $fields;
			}
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MIN );

			// As it is stored now: another request may have saved the post since this one read it.
			wp_cache_delete( $update_data['ID'], 'posts' );
			$stored = get_post( $update_data['ID'], ARRAY_A );
			if ( ! $stored ) {
				return $fields;
			}

			$kept = $this->fields_to_keep( $stored, $update_data, $fields['post_status'] );
			return array_merge( $fields, array_intersect_key( wp_slash( $kept ), $fields ) );
		};

		// Before the site's own filters, which have the last word as in any other save.
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MIN, 3 );
		try {
			return $save();
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MIN );
		}
	}

	/**
	 * Move a post or a page to the trash as WordPress does, with its text and other fields as they are stored
	 *
	 * @param int $post_id The post ID.
	 * @return mixed What wp_trash_post() returns.
	 */
	public function trash( $post_id ) {
		return $this->keep_stored_fields(
			array(
				'ID'          => (int) $post_id,
				'post_status' => 'trash',
			),
			function () use ( $post_id ) {
				return wp_trash_post( $post_id );
			}
		);
	}

	/**
	 * Get the stored fields that an update puts back
	 *
	 * All that it doesn't name, but for those a new status or a new text changes with it.
	 *
	 * @param array  $stored      The post as stored.
	 * @param array  $update_data The fields the request names.
	 * @param string $status      The status WordPress gives the post in this update.
	 * @return array Fields by their columns.
	 */
	private function fields_to_keep( $stored, $update_data, $status ) {
		$kept = array_diff_key( $stored, $update_data, array_flip( array( 'post_modified', 'post_modified_gmt' ) ) );

		if ( isset( $update_data['post_content'] ) ) {
			// Where a site's own code keeps the source of the text.
			unset( $kept['post_content_filtered'] );
		}

		if ( ! isset( $update_data['post_status'] ) ) {
			return $kept;
		}

		// Drafts and pending posts need neither a date nor a slug of their own.
		$is_draft = in_array( $status, get_post_stati( array( 'date_floating' => true ) ), true );
		if ( ! $is_draft && '0000-00-00 00:00:00' === $stored['post_date_gmt'] ) {
			unset( $kept['post_date'], $kept['post_date_gmt'] );
		}
		if ( $status !== $stored['post_status'] && ( ! $is_draft || 'trash' === $stored['post_status'] ) ) {
			unset( $kept['post_name'] );
		}
		if ( 'private' === $status ) {
			unset( $kept['post_password'] );
		}

		return $kept;
	}

	/**
	 * Save a post's structured data and nothing else of the post
	 *
	 * @param int        $post_id The post ID.
	 * @param array|null $article The checked Article, or a page's object, or null to delete the stored one.
	 * @return array|WP_Error Post data on success, WP_Error on failure.
	 */
	public function save_json_ld( $post_id, $article ) {
		$saved = Rext_AI_JSON_LD::save( $post_id, $article );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$this->update_tracking( $post_id );

		Rext_AI_Logger::info(
			'Post updated',
			array(
				'post_id' => $post_id,
				'title'   => get_the_title( $post_id ),
				'json_ld' => null === $article ? 'deleted' : 'stored',
			)
		);

		return $this->get_post( $post_id );
	}

	/**
	 * Delete a post
	 *
	 * @param int  $post_id The post ID.
	 * @param bool $force   Whether to permanently delete.
	 * @return true|array|WP_Error True on success, the page's data for a page, WP_Error on failure.
	 */
	public function delete_post( $post_id, $force = false ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'rext-ai-publisher' ), array( 'status' => 404 ) );
		}

		// Of pages, Rext AI trashes only its own drafts, and deletes none.
		if ( $this->belongs_to_a_page( $post_id ) ) {
			$allowed = $this->check_page( $post_id );
			return is_wp_error( $allowed ) ? $allowed : rext_ai()->pages->trash_page( $post_id );
		}

		$title = $post->post_title;

		if ( $force ) {
			$result = wp_delete_post( $post_id, true );
		} else {
			$result = $this->trash( $post_id );
		}

		if ( ! $result ) {
			Rext_AI_Logger::error( 'Failed to delete post', array( 'post_id' => $post_id ) );
			return new WP_Error( 'delete_failed', __( 'Failed to delete post.', 'rext-ai-publisher' ), array( 'status' => 500 ) );
		}

		// Update tracking table.
		$this->update_tracking_status( $post_id, $force ? 'deleted' : 'trashed' );

		// Log deletion.
		Rext_AI_Logger::info(
			$force ? 'Post deleted' : 'Post trashed',
			array(
				'post_id' => $post_id,
				'title'   => $title,
			)
		);

		return true;
	}

	/**
	 * Get a single post
	 *
	 * @param int $post_id The post ID.
	 * @return array|WP_Error Post data on success, WP_Error on failure.
	 */
	public function get_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'rext-ai-publisher' ), array( 'status' => 404 ) );
		}

		$featured_image_id = get_post_thumbnail_id( $post_id );

		return array(
			'id'              => $post->ID,
			'title'           => $post->post_title,
			'content'         => $post->post_content,
			'excerpt'         => $post->post_excerpt,
			'slug'            => $post->post_name,
			'status'          => $post->post_status,
			'url'             => get_permalink( $post_id ),
			'edit_url'        => get_edit_post_link( $post_id, 'raw' ),
			'author'          => array(
				'id'   => intval( $post->post_author ),
				'name' => get_the_author_meta( 'display_name', $post->post_author ),
			),
			'categories'      => wp_get_post_categories( $post_id, array( 'fields' => 'all' ) ),
			'tags'            => wp_get_post_tags( $post_id, array( 'fields' => 'all' ) ),
			'featured_image'  => $featured_image_id ? array(
				'id'  => $featured_image_id,
				'url' => wp_get_attachment_url( $featured_image_id ),
			) : null,
			'rext_content_id' => get_post_meta( $post_id, '_rext_ai_content_id', true ),
			'rext_created_at' => get_post_meta( $post_id, '_rext_ai_created', true ),
			'published_at'    => $post->post_date,
			'modified_at'     => $post->post_modified,
		);
	}

	/**
	 * Get list of Rext AI posts
	 *
	 * @param array $args Query arguments.
	 * @return array Posts data with pagination info.
	 */
	public function get_posts( $args = array() ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'rext_ai_posts';

		$defaults = array(
			'per_page' => 20,
			'page'     => 1,
			'status'   => '',
		);

		$args = wp_parse_args( $args, $defaults );

		// Build query.
		$where  = array( '1=1' );
		$values = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		$where_clause = implode( ' AND ', $where );
		$offset       = ( $args['page'] - 1 ) * $args['per_page'];

		// Get total count.
		if ( ! empty( $values ) ) {
			$count_sql   = 'SELECT COUNT(*) FROM `' . $table_name . '` WHERE ' . $where_clause;
			$count_query = $wpdb->prepare( $count_sql, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			$count_query = 'SELECT COUNT(*) FROM `' . $table_name . '` WHERE 1=1';
		}
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $count_query );

		// Get posts.
		$per_page  = absint( $args['per_page'] );
		$values[]  = $per_page;
		$values[]  = $offset;
		$query_sql = 'SELECT * FROM `' . $table_name . '` WHERE ' . $where_clause . ' ORDER BY created_at DESC LIMIT %d OFFSET %d';
		$query     = $wpdb->prepare(
			$query_sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$per_page,
			$offset
		);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$tracked_posts = $wpdb->get_results( $query );

		// Enrich with WordPress post data.
		$posts = array();
		foreach ( $tracked_posts as $tracked ) {
			$post = get_post( $tracked->wp_post_id );
			if ( $post ) {
				$posts[] = array(
					'id'              => $post->ID,
					'title'           => $post->post_title,
					'status'          => $post->post_status,
					'url'             => get_permalink( $post->ID ),
					'rext_content_id' => $tracked->rext_content_id,
					'published_at'    => $tracked->published_at,
					'last_synced_at'  => $tracked->last_synced_at,
					'created_at'      => $tracked->created_at,
				);
			}
		}

		return array(
			'posts' => $posts,
			'total' => $total,
			'pages' => ceil( $total / $args['per_page'] ),
		);
	}

	/**
	 * Resolve author from provided data
	 *
	 * @param array $data Post data containing author info.
	 * @return int Author user ID.
	 */
	private function resolve_author( $data ) {
		// Try author ID first.
		if ( ! empty( $data['author'] ) ) {
			$user = get_user_by( 'ID', intval( $data['author'] ) );
			if ( $user && user_can( $user, 'edit_posts' ) ) {
				return $user->ID;
			}
		}

		// Try author email.
		if ( ! empty( $data['author_email'] ) ) {
			$user = get_user_by( 'email', sanitize_email( $data['author_email'] ) );
			if ( $user && user_can( $user, 'edit_posts' ) ) {
				return $user->ID;
			}
		}

		return $this->get_default_author();
	}

	/**
	 * Get the author of what is sent without one: the first administrator
	 *
	 * @return int Author user ID.
	 */
	public function get_default_author() {
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		if ( ! empty( $admins ) ) {
			return $admins[0]->ID;
		}

		// Fallback to current user or 1.
		$current_user_id = get_current_user_id();
		return $current_user_id ? $current_user_id : 1;
	}

	/**
	 * Find the user an update names as the post's author
	 *
	 * Unlike resolve_author(), it never falls back to somebody else.
	 *
	 * @param mixed $user_id User ID as sent.
	 * @return int User ID, or 0 when this site has no such author.
	 */
	private function find_new_author( $user_id ) {
		// intval() would make user 1 of true or a list, and user 7 of "7th".
		if ( ! is_int( $user_id ) && ! ( is_string( $user_id ) && ctype_digit( $user_id ) ) ) {
			return 0;
		}

		// On a network, a user of another site is found too, and a super admin can do everything.
		$user = get_user_by( 'id', $user_id );
		if ( ! $user || ! is_user_member_of_blog( $user->ID ) || ! user_can( $user, 'edit_posts' ) ) {
			return 0;
		}

		return $user->ID;
	}

	/**
	 * Set post categories
	 *
	 * @param int   $post_id    The post ID.
	 * @param array $categories Array of category names or IDs.
	 */
	private function set_categories( $post_id, $categories ) {
		$category_ids = array();

		foreach ( $categories as $category ) {
			if ( is_numeric( $category ) ) {
				// It's an ID.
				$term = get_term( intval( $category ), 'category' );
				if ( $term && ! is_wp_error( $term ) ) {
					$category_ids[] = $term->term_id;
				}
			} else {
				// It's a name - find or create.
				$term = get_term_by( 'name', wp_slash( $category ), 'category' );
				if ( $term ) {
					$category_ids[] = $term->term_id;
				} else {
					// Create new category.
					$result = wp_insert_term( wp_slash( sanitize_text_field( $category ) ), 'category' );
					if ( ! is_wp_error( $result ) ) {
						$category_ids[] = $result['term_id'];
						Rext_AI_Logger::info( 'Category created', array( 'name' => $category ) );
					}
				}
			}
		}

		if ( ! empty( $category_ids ) ) {
			wp_set_post_categories( $post_id, $category_ids );
		}
	}

	/**
	 * Parse date string to MySQL format
	 *
	 * @param string $date_string Date string (ISO 8601 or similar).
	 * @return string|false MySQL datetime string or false.
	 */
	private function parse_date( $date_string ) {
		$timestamp = strtotime( $date_string );
		if ( false === $timestamp ) {
			return false;
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Track post in custom table
	 *
	 * @param int    $post_id         WordPress post ID.
	 * @param string $rext_content_id Rext AI content ID.
	 * @param string $status          Post status.
	 */
	private function track_post( $post_id, $rext_content_id, $status ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'rext_ai_posts';

		$published_at = ( 'publish' === $status ) ? current_time( 'mysql' ) : null;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table insert.
		$wpdb->insert(
			$table_name,
			array(
				'wp_post_id'      => $post_id,
				'rext_content_id' => $rext_content_id,
				'status'          => $status,
				'published_at'    => $published_at,
				'last_synced_at'  => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Update post tracking
	 *
	 * @param int $post_id WordPress post ID.
	 */
	private function update_tracking( $post_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'rext_ai_posts';

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
		$wpdb->update(
			$table_name,
			array(
				'status'         => $post->post_status,
				'last_synced_at' => current_time( 'mysql' ),
			),
			array( 'wp_post_id' => $post_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Update tracking status
	 *
	 * @param int    $post_id WordPress post ID.
	 * @param string $status  New status.
	 */
	private function update_tracking_status( $post_id, $status ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'rext_ai_posts';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
		$wpdb->update(
			$table_name,
			array( 'status' => $status ),
			array( 'wp_post_id' => $post_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Handle post status transitions
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public function handle_status_transition( $new_status, $old_status, $post ) {
		// Only handle posts created by Rext AI.
		$rext_content_id = get_post_meta( $post->ID, '_rext_ai_content_id', true );
		if ( empty( $rext_content_id ) ) {
			return;
		}

		// Update tracking.
		$this->update_tracking( $post->ID );

		// Update published_at when post is published.
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			global $wpdb;
			$table_name = $wpdb->prefix . 'rext_ai_posts';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
			$wpdb->update(
				$table_name,
				array( 'published_at' => current_time( 'mysql' ) ),
				array( 'wp_post_id' => $post->ID ),
				array( '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Get post by Rext content ID
	 *
	 * @param string $rext_content_id Rext AI content ID.
	 * @return int|false WordPress post ID or false if not found.
	 */
	public function get_post_by_rext_id( $rext_content_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'rext_ai_posts'; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter

		$rext_content_id = sanitize_text_field( $rext_content_id );

		$post_id = $wpdb->get_var( $wpdb->prepare( 'SELECT wp_post_id FROM `' . $table_name . '` WHERE rext_content_id = %s', $rext_content_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $post_id ? intval( $post_id ) : false;
	}
}
