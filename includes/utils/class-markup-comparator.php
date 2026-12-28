<?php
/**
 * Markup Comparator utility class
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Utils;

use WP_HTML_Tag_Processor;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares markup by the blocks and HTML it holds, not by how it is written.
 *
 * Save-time filters such as kses rewrite the markup they keep: They reorder
 * attributes, requote values, respace inline styles, drop void-element
 * slashes, and change how characters are referenced.
 */
final class Markup_Comparator {

	/**
	 * Tags that browsers parse differently from the tag processor: SVG and
	 * MathML hold foreign content, NOSCRIPT holds text where scripts run, and
	 * PLAINTEXT makes the rest of the markup text.
	 *
	 * @var string[]
	 */
	private const DIVERGENT_TAGS = array(
		'MATH',
		'NOSCRIPT',
		'PLAINTEXT',
		'SVG',
	);

	/**
	 * Checks whether two markup strings hold the same blocks and HTML.
	 *
	 * @param string $a One markup string.
	 * @param string $b The other markup string.
	 * @return bool Whether the markup is equivalent.
	 */
	public static function equivalent( string $a, string $b ): bool {
		if ( $a === $b ) {
			return true;
		}

		$key = self::key( $a );

		return null !== $key && self::key( $b ) === $key;
	}

	/**
	 * Builds a key that only equivalent markup shares.
	 *
	 * Blocks compare by name and parsed attributes, and HTML token by token,
	 * with attributes in name order, style declarations trimmed, and character
	 * references decoded. Tokens are hashed with SHA-256 as they are read, so
	 * memory stays flat and distinct markup cannot be made to share a key.
	 *
	 * @param string $markup Markup to read.
	 * @return string|null Hex digest, or null when the markup ends inside a
	 *                     token or holds one of the DIVERGENT_TAGS.
	 */
	public static function key( string $markup ): ?string {
		if ( self::has_early_closing_block_delimiter( $markup ) ) {
			return null;
		}

		if ( has_blocks( $markup ) ) {
			$markup = serialize_blocks( parse_blocks( $markup ) );
		}

		$processor = new WP_HTML_Tag_Processor( $markup );
		$context   = hash_init( 'sha256' );

		while ( $processor->next_token() ) {
			$tag = $processor->get_tag();

			if ( in_array( $tag, self::DIVERGENT_TAGS, true ) ) {
				return null;
			}

			$attributes = array();
			$names      = $processor->get_attribute_names_with_prefix( '' );
			foreach ( $names ?? array() as $name ) {
				$value               = $processor->get_attribute( $name );
				$attributes[ $name ] = 'style' === $name && is_string( $value )
					? self::join_declarations( $value )
					: $value;
			}
			ksort( $attributes, SORT_STRING );

			$token = wp_json_encode(
				array(
					$processor->get_token_type(),
					$tag,
					$processor->is_tag_closer(),
					$attributes,
					$processor->get_full_comment_text(),
					$processor->get_modifiable_text(),
				)
			);

			if ( false === $token ) {
				return null;
			}

			hash_update( $context, $token );
		}

		if ( $processor->paused_at_incomplete_token() ) {
			return null;
		}

		return hash_final( $context );
	}

	/**
	 * Whether a block delimiter closes inside its attribute JSON.
	 *
	 * On WordPress 7.1 and older, a raw --> or --!> inside an attribute
	 * value ends the delimiter comment early, so parsing and
	 * re-serializing would silently rewrite it to the escaped form.
	 * Such markup must be compared byte-for-byte instead.
	 *
	 * @param string $markup Markup to inspect.
	 * @return bool True when a delimiter closes inside its attributes.
	 */
	public static function has_early_closing_block_delimiter( string $markup ): bool {
		return array() !== self::early_closing_block_delimiters( $markup );
	}

	/**
	 * Marks early-closing block delimiters so parsing keeps them distinct.
	 *
	 * Replacing the early --> or --!> with an entity form lets the block
	 * parser read the full attribute JSON while keeping the raw and
	 * escaped forms, and the two terminators, distinguishable.
	 *
	 * @param string $markup Markup to mark.
	 * @return string Markup with early terminators marked.
	 */
	public static function mark_early_closing_block_delimiters( string $markup ): string {
		$delimiters = self::early_closing_block_delimiters( $markup );

		foreach ( array_reverse( $delimiters ) as $delimiter ) {
			$marked = '-->' === $delimiter['terminator'] ? '--&gt;' : '--!&gt;';
			$markup = substr_replace(
				$markup,
				$marked,
				$delimiter['offset'],
				strlen( $delimiter['terminator'] )
			);
		}

		return $markup;
	}

	/**
	 * Finds block delimiters that close inside their attribute JSON.
	 *
	 * A delimiter whose first --> or --!> arrives before its attribute
	 * JSON is complete has that terminator inside an attribute value.
	 *
	 * @param string $markup Markup to inspect.
	 * @return array<int, array{offset: int, terminator: string}> Early terminators.
	 */
	private static function early_closing_block_delimiters( string $markup ): array {
		$early  = array();
		$offset = 0;
		$length = strlen( $markup );

		while ( $offset < $length && 1 === preg_match( '/<!--\s*\/?wp:[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)?/', $markup, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$after_name = $match[0][1] + strlen( $match[0][0] );

			if ( 1 !== preg_match( '/--!?>/', $markup, $terminator, PREG_OFFSET_CAPTURE, $after_name ) ) {
				break;
			}

			$end        = $terminator[0][1];
			$json_start = strpos( $markup, '{', $after_name );

			if ( false !== $json_start && $json_start < $end ) {
				$json = trim( substr( $markup, $json_start, $end - $json_start ) );

				if ( '/' === substr( $json, -1 ) ) {
					$json = trim( substr( $json, 0, -1 ) );
				}

				json_decode( $json );

				if ( JSON_ERROR_NONE !== json_last_error() ) {
					$early[] = array(
						'offset'     => $end,
						'terminator' => $terminator[0][0],
					);
				}
			}

			$offset = $end + strlen( $terminator[0][0] );
		}

		return $early;
	}

	/**
	 * Joins style declarations without the spacing and empty declarations CSS
	 * ignores, as kses rejoins the declarations it keeps.
	 *
	 * @param string $style Style attribute value.
	 * @return string Declarations joined by semicolons.
	 */
	private static function join_declarations( string $style ): string {
		$declarations = array_map( 'trim', explode( ';', $style ) );

		return implode( ';', array_diff( $declarations, array( '' ) ) );
	}
}
