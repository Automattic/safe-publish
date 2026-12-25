<?php
/**
 * Bulk import hook-error integration tests
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Tests\Integration;

use Safe_Publish\Admin\History_Repository;
use Safe_Publish\Utils\Options;
use WP_Ajax_UnitTestCase;
use WP_Post;

/**
 * Bulk Import Hook Error Test Class.
 *
 * Confirms a destination hook throwing an Error fails only its own post,
 * instead of ending the request and skipping the rest of the batch.
 */
class Bulk_Import_Hook_Error_Test extends WP_Ajax_UnitTestCase {

	use Ajax_Die_Continue_Trait;
	use Per_Source_Id_Post_Api_Mock_Trait;
	use Bulk_Import_Ajax_Trait;

	/**
	 * Sets up the bulk-import harness against the single-site connection.
	 */
	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->set_up_bulk_import_harness( 'https://source.example.com' );
	}

	/**
	 * Tears down the bulk-import harness.
	 */
	#[\Override]
	protected function tearDown(): void {
		$this->tear_down_bulk_import_harness();
		parent::tearDown();
	}

	/**
	 * Builds the per-source-id REST body for the trait, based on the
	 * single-site connection.
	 *
	 * @param int $source_id Source post ID parsed from the request URL.
	 * @return array<string, mixed>|null Mock body, or null when not mocked.
	 */
	#[\Override]
	protected function mock_body_for_source_id( int $source_id ): ?array {
		if ( ! isset( $this->source_payloads[ $source_id ] ) ) {
			return null;
		}

		return $this->bulk_mock_body( $source_id, 'https://source.example.com' );
	}

	/**
	 * Verifies that a save_post listener throwing an Error for one post in
	 * a bulk batch fails that post, imports the rest of the batch, and
	 * completes the session.
	 */
	public function test_bulk_import_continues_when_hook_throws_error(): void {
		// ARRANGE: A two-post batch whose first post trips a throwing
		// destination hook.
		$this->source_payloads = array(
			9106 => array( 'parent' => 0 ),
			9107 => array( 'parent' => 0 ),
		);

		$throw = static function ( int $_post_id, WP_Post $post ): void {
			if ( 'Source Post 9106' === $post->post_title ) {
				throw new \Error( 'Hook failure.' );
			}
		};
		add_action( 'save_post', $throw, 10, 2 );

		// ACT: Dispatch the bulk import.
		try {
			$data = $this->dispatch_bulk_import(
				array(
					array(
						'id'        => 9106,
						'title'     => 'Source Post 9106',
						'link'      => 'https://source.example.com/post-9106',
						'post_type' => 'pages',
					),
					array(
						'id'        => 9107,
						'title'     => 'Source Post 9107',
						'link'      => 'https://source.example.com/post-9107',
						'post_type' => 'pages',
					),
				)
			);
		} finally {
			remove_action( 'save_post', $throw, 10 );
		}

		// ASSERT: One post failed, the other imported.
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 1, $data['successful'] );
		$this->assertSame( 1, $data['failed'] );

		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'any',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '9106',
				)
			),
			'The failed post leaves no draft behind.'
		);

		$this->assertNotSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'any',
					'post_status'      => 'any',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '9107',
				)
			),
			'The rest of the batch still imports.'
		);

		// ASSERT: The session completed instead of staying in progress.
		$session = ( new History_Repository() )->get_session(
			(int) $data['session_id']
		);
		$this->assertNotNull( $session );
		$this->assertSame( 'partial', $session['status'] );
		$this->assertNotSame( '', (string) $session['ended_at_gmt'] );
	}
}
