<?php
/**
 * Reference implementation of the Yoast SEO restrict recipe
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Tests\Integration;

/**
 * Registers the destination-side filter from the "Optional: restrict to a
 * known set on the destination" section of docs/extending/yoast.md.
 *
 * The restrict_yoast_meta body must stay identical to that snippet, so the
 * integration tests exercise the documented recipe.
 */
final class Yoast_Restrict_Recipe_Fixture {

	/**
	 * Adds the recipe's meta filter.
	 */
	public static function register(): void {
		add_filter(
			'safe_publish_source_post_meta',
			array( self::class, 'restrict_yoast_meta' ),
			PHP_INT_MAX
		);
	}

	/**
	 * Drops every Yoast SEO key outside the allowlist from the meta array.
	 *
	 * @param array $meta Meta from the REST meta object.
	 * @return array Meta without the excluded Yoast SEO keys.
	 */
	public static function restrict_yoast_meta( array $meta ): array {
		global $wpdb;
		static $value = null;

		$prefix  = '_yoast_wpseo_';
		$allowed = array(
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'_yoast_wpseo_focuskw',
		);

		foreach ( array_keys( $meta ) as $key ) {
			// Compare the key as the import stores it, ignoring case.
			$stored = strtolower(
				wp_unslash( sanitize_text_field( (string) $key ) )
			);

			$excluded = str_starts_with( $stored, $prefix )
				&& ! in_array( $stored, $allowed, true );

			// The meta_key column's collation can also ignore accents, character
			// width, and invisible characters, so the database compares a key
			// with other characters. SQLite folds only ASCII case.
			/** @psalm-suppress UndefinedClass */
			if (
				1 === preg_match( '/[^\x20-\x7E]/', $stored )
				&& ! is_a( $wpdb, 'WP_SQLite_DB' )
			) {
				if ( null === $value ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$column = $wpdb->get_row(
						$wpdb->prepare(
							'SHOW FULL COLUMNS FROM %i WHERE Field = %s',
							$wpdb->postmeta,
							'meta_key'
						),
						ARRAY_A
					);
					$name   = (string) ( $column['Collation'] ?? '' );
					$ok     = preg_match( '/^(\w+?)_\w+$/', $name, $match );
					$value  = 1 === $ok
						? "CONVERT( %s USING {$match[1]} ) COLLATE {$name}"
						: '%s';
				}

				$weight = "WEIGHT_STRING( {$value} )";
				$list   = implode(
					', ',
					array_fill( 0, count( $allowed ), '%s' )
				);

				// A failed comparison drops the key.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$excluded = '0' !== $wpdb->get_var(
					$wpdb->prepare(
						"SELECT LEFT( {$weight}, LENGTH( {$weight} ) )
						= {$weight} AND {$value} NOT IN ( {$list} )",
						$stored,
						$prefix,
						$prefix,
						$stored,
						...$allowed
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			if ( $excluded ) {
				unset( $meta[ $key ] );
			}
		}

		return $meta;
	}
}
