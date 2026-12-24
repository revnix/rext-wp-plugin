<?php
/**
 * Rext AI JSON-LD Class
 *
 * Checks, stores and prints the Article structured data Rext AI sends for a post.
 *
 * What is sent ends up in a script in the head of a public page, so it is never printed as
 * sent: it is decoded, checked key by key against a fixed list, stored as an array, and encoded
 * again by the plugin when the page is printed.
 *
 * @package Rext_AI
 * @since 1.1.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Rext_AI_JSON_LD
 *
 * Manages the json_ld field of a post.
 */
class Rext_AI_JSON_LD {

	/**
	 * Post meta key the checked object is stored under.
	 */
	const META_KEY = '_rext_ai_json_ld';

	/**
	 * Most bytes the json_ld value may take in the request body, as sent (20 KB).
	 */
	const MAX_BYTES = 20480;

	/**
	 * Most characters in a plain text value.
	 */
	const MAX_TEXT_LENGTH = 500;

	/**
	 * Most addresses in sameAs.
	 */
	const MAX_SAME_AS = 5;

	/**
	 * The keys each type may hold, with the kind of value each one takes.
	 *
	 * @var array
	 */
	private static $types = array(
		'Article' => array(
			'@context'         => 'context',
			'@type'            => 'type',
			'@id'              => 'address',
			'headline'         => 'text',
			'url'              => 'address',
			'mainEntityOfPage' => 'WebPage',
			'datePublished'    => 'text',
			'dateModified'     => 'text',
			'author'           => 'Person',
			'image'            => 'address_or_list',
			'description'      => 'text',
		),
		'WebPage' => array(
			'@type'        => 'type',
			'@id'          => 'address',
			'reviewedBy'   => 'Person',
			'lastReviewed' => 'text',
		),
		'Person'  => array(
			'@type'           => 'type',
			'name'            => 'text',
			'url'             => 'address',
			'honorificPrefix' => 'text',
			'jobTitle'        => 'text',
			'sameAs'          => 'same_as',
			'image'           => 'address',
		),
	);

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'wp_head', array( $this, 'print_script' ) );
	}

	/**
	 * Get one top-level member of a JSON object exactly as it was sent.
	 *
	 * The REST request only offers the decoded body, which has lost the size of a value as sent
	 * and the difference between an object and a list.
	 *
	 * @param string $json JSON text of an object, already known to be valid.
	 * @param string $name Member name.
	 * @return string|null The member's JSON text, or null when the object doesn't hold it. The last
	 *                     one counts when a name is repeated, as in json_decode().
	 */
	public static function get_raw_member( $json, $name ) {
		$length = strlen( $json );
		$found  = null;
		$at     = 0;

		while ( true ) {
			$key_start = strpos( $json, '"', $at );
			if ( false === $key_start ) {
				return $found;
			}

			$key_end = self::skip_string( $json, $key_start );
			$key     = json_decode( substr( $json, $key_start, $key_end - $key_start ) );
			$start   = $key_end + strcspn( $json, ':', $key_end ) + 1;
			$at      = $start;
			$depth   = 0;

			// Walk to the comma or brace that ends this value.
			while ( true ) {
				$at += $at < $length ? strcspn( $json, '"{}[],', $at ) : 0;
				if ( $at >= $length ) {
					return $found;
				}

				$char = $json[ $at ];
				if ( '"' === $char ) {
					$at = self::skip_string( $json, $at );
					continue;
				}
				if ( 0 === $depth && ( ',' === $char || '}' === $char ) ) {
					break;
				}
				if ( '{' === $char || '[' === $char ) {
					++$depth;
				} elseif ( '}' === $char || ']' === $char ) {
					--$depth;
				}
				++$at;
			}

			if ( $name === $key ) {
				$found = trim( substr( $json, $start, $at - $start ), " \t\r\n" );
			}
			if ( '}' === $char ) {
				return $found;
			}
			++$at;
		}
	}

	/**
	 * Get the position just after a JSON string.
	 *
	 * @param string $json  JSON text.
	 * @param int    $start Position of the opening quote.
	 * @return int Position after the closing quote.
	 */
	private static function skip_string( $json, $start ) {
		$length = strlen( $json );
		$at     = $start + 1;

		while ( $at < $length ) {
			$at += strcspn( $json, '"\\', $at );
			if ( $at < $length && '"' === $json[ $at ] ) {
				return $at + 1;
			}
			$at += 2;
		}

		return $length;
	}

	/**
	 * Check a json_ld value.
	 *
	 * @param string $json The value's JSON text, as sent.
	 * @return array|null|WP_Error The checked Article, null when the value is null (delete), or
	 *                             WP_Error when it is refused.
	 */
	public static function parse( $json ) {
		if ( 'null' === $json ) {
			return null;
		}

		if ( strlen( $json ) > self::MAX_BYTES ) {
			return self::refuse( sprintf( 'json_ld is over %d bytes', self::MAX_BYTES ) );
		}

		return self::clean( json_decode( $json ), 'Article', 'json_ld' );
	}

	/**
	 * Check a decoded object against the keys its type may hold.
	 *
	 * @param mixed  $value Value decoded with objects as stdClass.
	 * @param string $type  Type it must be: Article, WebPage or Person.
	 * @param string $path  Where the value stands, for the reason of a refusal.
	 * @return array|WP_Error The checked object as an array, or WP_Error.
	 */
	public static function clean( $value, $type, $path ) {
		if ( ! $value instanceof stdClass ) {
			return self::refuse( $path . ' must be an object' );
		}
		if ( ! isset( $value->{'@type'} ) || $type !== $value->{'@type'} ) {
			return self::refuse( $path . '.@type must be ' . $type );
		}

		$clean = array();
		foreach ( get_object_vars( $value ) as $key => $item ) {
			$key = (string) $key;
			if ( ! isset( self::$types[ $type ][ $key ] ) ) {
				return self::refuse( sprintf( '%s holds a key that is not allowed: %s', $path, mb_substr( sanitize_text_field( $key ), 0, 50 ) ) );
			}

			$item = self::clean_value( $item, self::$types[ $type ][ $key ], $path . '.' . $key );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$clean[ $key ] = $item;
		}

		return $clean;
	}

	/**
	 * Check one value.
	 *
	 * @param mixed  $value Decoded value.
	 * @param string $kind  Kind of value, from the list of types.
	 * @param string $path  Where the value stands.
	 * @return array|string|WP_Error The value, or WP_Error.
	 */
	private static function clean_value( $value, $kind, $path ) {
		switch ( $kind ) {
			case 'type':
				// Already compared by clean().
				return $value;

			case 'context':
				if ( ! in_array( $value, array( 'https://schema.org', 'https://schema.org/' ), true ) ) {
					return self::refuse( $path . ' must be https://schema.org' );
				}
				return $value;

			case 'text':
				// Control characters other than tab and line breaks are not plain text.
				if ( ! is_string( $value ) || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
					return self::refuse( $path . ' must be plain text' );
				}
				if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_TEXT_LENGTH ) {
					return self::refuse( sprintf( '%s is over %d characters', $path, self::MAX_TEXT_LENGTH ) );
				}
				return $value;

			case 'address':
				if ( ! self::is_https_address( $value ) ) {
					return self::refuse( $path . ' must be an https address' );
				}
				return $value;

			case 'address_or_list':
				return is_array( $value ) ? self::clean_addresses( $value, $path ) : self::clean_value( $value, 'address', $path );

			case 'same_as':
				if ( ! is_array( $value ) || count( $value ) > self::MAX_SAME_AS ) {
					return self::refuse( sprintf( '%s must be a list of up to %d https addresses', $path, self::MAX_SAME_AS ) );
				}
				return self::clean_addresses( $value, $path );

			default:
				return self::clean( $value, $kind, $path );
		}
	}

	/**
	 * Check a list of https addresses.
	 *
	 * @param array  $values Decoded list.
	 * @param string $path   Where the list stands.
	 * @return array|WP_Error The list, or WP_Error.
	 */
	private static function clean_addresses( $values, $path ) {
		foreach ( $values as $value ) {
			if ( ! self::is_https_address( $value ) ) {
				return self::refuse( $path . ' must hold only https addresses' );
			}
		}

		return $values;
	}

	/**
	 * Check that a value is an https address.
	 *
	 * Not esc_url_raw() or wp_http_validate_url(): the first can be changed by other plugins
	 * through its filter, the second looks the host up.
	 *
	 * @param mixed $value Decoded value.
	 * @return bool True if it is one.
	 */
	private static function is_https_address( $value ) {
		return is_string( $value )
			&& 1 === preg_match( '#^https://[^\s\x00-\x1F\x7F<>"\\\\]+\z#iu', $value )
			&& ! empty( wp_parse_url( $value, PHP_URL_HOST ) );
	}

	/**
	 * Build the error for a value that is refused.
	 *
	 * @param string $reason What is wrong, for the sender.
	 * @return WP_Error
	 */
	public static function refuse( $reason ) {
		return new WP_Error(
			'json_ld_refused',
			__( 'The structured data was refused, so nothing was changed.', 'rext-ai-publisher' ),
			array(
				'status' => 400,
				'reason' => $reason,
			)
		);
	}

	/**
	 * Store the checked object on a post, or delete the stored one.
	 *
	 * @param int        $post_id The post ID.
	 * @param array|null $data    The checked object, or null to delete.
	 * @return true|WP_Error True once the post holds it, WP_Error otherwise.
	 */
	public static function save( $post_id, $data ) {
		if ( null === $data ) {
			delete_post_meta( $post_id, self::META_KEY );
			$saved = ! metadata_exists( 'post', $post_id, self::META_KEY );
		} else {
			// WordPress removes one level of slashes from what it is given.
			update_post_meta( $post_id, self::META_KEY, wp_slash( $data ) );

			// It answers false both for a failure and for an unchanged value, so read it back.
			$saved = get_post_meta( $post_id, self::META_KEY, true ) === $data;
		}

		if ( ! $saved ) {
			return new WP_Error( 'json_ld_not_saved', __( 'The structured data could not be saved.', 'rext-ai-publisher' ), array( 'status' => 500 ) );
		}

		// Page caches listen to this and drop their copy of the post's page.
		clean_post_cache( $post_id );

		return true;
	}

	/**
	 * Print the stored object in the head of its post's own page.
	 *
	 * Only for a post everyone can read: private, scheduled, draft, previewed and password-protected
	 * posts get nothing, whoever is looking.
	 */
	public function print_script() {
		if ( ! is_singular() || is_preview() || is_feed() || is_embed() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== get_post_status( $post ) ) {
			return;
		}
		if ( '' !== $post->post_password || post_password_required( $post ) ) {
			return;
		}

		$data = get_post_meta( $post->ID, self::META_KEY, true );
		if ( empty( $data ) || ! is_array( $data ) ) {
			return;
		}

		// These print their own Article, and a page must not hold two.
		if ( rext_ai()->seo->has_schema_plugin() ) {
			return;
		}

		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( ! $json ) {
			return;
		}

		// Nothing in it can end the script: <, >, & and quotes inside values are JSON escapes.
		echo '<script type="application/ld+json">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
