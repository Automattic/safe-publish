<?php
/**
 * Post_Import_Service integration tests
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Tests\Integration;

use Safe_Publish\Admin\Attention_Issues_Repository;
use Safe_Publish\Admin\Content_Processor;
use Safe_Publish\Admin\History_Repository;
use Safe_Publish\Admin\Navigation_Ref_Rewriter;
use Safe_Publish\Admin\Post_Import_Service;
use Safe_Publish\Admin\Session_Rollback_Service;
use Safe_Publish\API\Source_Posts_API;
use Safe_Publish\API\HTTP_Client;
use Safe_Publish\API\Meta_Terms_Manager;
use Safe_Publish\Content\Content_Media_Processor;
use Safe_Publish\Content\Shortcode_ID_Rewriter;
use Safe_Publish\Media\Media_Importer;
use Safe_Publish\Tests\Integration\Source_Posts_API\Source_Posts_API_Test_Base;
use Safe_Publish\Utils\Import_Items_Table;
use Safe_Publish\Utils\Options;
use Safe_Publish\Utils\Telemetry_Service;
use WP_Error;
use WP_Post;

/**
 * Post Import Service Test Class.
 *
 * Extends the media-aware base class so that image downloads are intercepted
 * by the existing HTTP mock infrastructure.
 */
class Post_Import_Service_Test extends Source_Posts_API_Test_Base {

	use Failing_Query_Trait;
	use Held_Post_Lock_Trait;
	use Unfiltered_Html_Trait;

	/**
	 * Post import service instance.
	 *
	 * @var Post_Import_Service
	 */
	private Post_Import_Service $import_service;

	/**
	 * History repository instance.
	 *
	 * @var History_Repository
	 */
	private History_Repository $repository;

	/**
	 * Sets up test dependencies.
	 */
	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->grant_current_user_unfiltered_html();

		// Intercept wp/v2/media JSON API calls at higher priority than the
		// base-class image mock (priority 10) so the API endpoint returns
		// valid JSON before the image URL itself is fetched.
		add_filter( 'pre_http_request', array( $this, 'mock_media_api_request' ), 5, 3 );

		$this->repository = new History_Repository();

		$media_importer    = new Media_Importer( new HTTP_Client() );
		$content_processor = new Content_Processor(
			$media_importer,
			new Content_Media_Processor( $media_importer ),
			new Shortcode_ID_Rewriter()
		);

		$this->import_service = new Post_Import_Service(
			new Source_Posts_API( new HTTP_Client() ),
			$media_importer,
			$content_processor,
			$this->repository,
			new Meta_Terms_Manager(),
			new Telemetry_Service(),
			new Navigation_Ref_Rewriter(),
			new Attention_Issues_Repository()
		);
	}

	/**
	 * Tears down test state.
	 */
	#[\Override]
	protected function tearDown(): void {
		$this->restore_failing_queries();

		remove_filter( 'pre_http_request', array( $this, 'mock_media_api_request' ), 5 );
		parent::tearDown();
	}

	/**
	 * Intercepts wp/v2/media JSON API requests and returns a mock response
	 * whose source_url points to a .jpg URL that the base-class image mock
	 * can then serve as a real fixture file.
	 *
	 * Registered at priority 5 — runs before the base-class image mock at 10.
	 *
	 * @param false|array|WP_Error $preempt Early-return value passed by WP.
	 * @param array                $args    Request arguments (unused).
	 * @param string               $url     Request URL.
	 * @return false|array|WP_Error Preemptive response or false to let later filters run.
	 */
	public function mock_media_api_request(
		false|array|WP_Error $preempt,
		array $args,
		string $url
	): false|array|WP_Error {
		unset( $args );

		if ( ! str_contains( $url, 'wp-json/wp/v2/media/' ) ) {
			return $preempt;
		}

		return array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode(
				array( 'source_url' => 'https://source.example.com/featured.jpg' )
			),
			'headers'  => array( 'content-type' => 'application/json' ),
		);
	}

	/**
	 * Verifies that import_post() fails when an inline image cannot be downloaded.
	 *
	 * When processed content contains an image whose download returns a non-200
	 * response, the import must return success: false with a descriptive error and
	 * must not create a post with the broken staging URL left in the content.
	 */
	public function test_import_fails_when_image_cannot_be_downloaded(): void {
		// ARRANGE: Configure fresh-content response to include a broken image URL.
		// The base-class HTTP mock returns 404 for any URL containing 'nonexistent'.
		$this->mock_post_overrides = array(
			'content' => '<p>See image: <img src="https://source.example.com/nonexistent-broken.jpg" alt="broken"></p>',
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8001,
			'title'     => 'Post With Broken Image',
			'content'   => '<p>Stale snapshot content.</p>',
			'link'      => 'https://source.example.com/post-with-broken-image',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Import should fail when an image cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-broken.jpg',
			$result['error'],
			'Error message should include the failing image URL.'
		);

		// ASSERT: No post should have been created with the broken staging URL in its content.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '8001',
				)
			),
			'No post should be created when an image import fails.'
		);
	}

	/**
	 * Verifies that import fails when a Gutenberg HTML block contains an image
	 * that cannot be downloaded.
	 *
	 * Failures from images processed through content_media_processor inside block
	 * handlers (html, text, embed, default) must be propagated to the import
	 * service so the import can be aborted.
	 */
	public function test_import_fails_when_gutenberg_html_block_image_cannot_be_downloaded(): void {
		// ARRANGE: Configure fresh-content response with a Gutenberg custom HTML block
		// wrapping a broken image. The base-class HTTP mock returns 404 for any URL
		// containing 'nonexistent', causing content_media_processor to record the failure.
		$broken_url                = 'https://source.example.com/nonexistent-gutenberg-html.jpg';
		$this->mock_post_overrides = array(
			'content' => "<!-- wp:html -->\n<img src=\"{$broken_url}\" alt=\"Broken\" />\n<!-- /wp:html -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8002,
			'title'     => 'Post With Broken Gutenberg HTML Block Image',
			'content'   => '<p>Stale snapshot content.</p>',
			'link'      => 'https://source.example.com/post-with-broken-gutenberg-image',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Import should fail when a Gutenberg HTML block image cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-gutenberg-html.jpg',
			$result['error'],
			'Error message should include the failing image URL.'
		);

		// ASSERT: No post should have been created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '8002',
				)
			),
			'No post should be created when a Gutenberg HTML block image import fails.'
		);
	}

	/**
	 * Verifies that import fails when a Gutenberg core/video block contains a
	 * video that cannot be downloaded.
	 *
	 * The core/video block is processed by Content_Processor::process_media_block(),
	 * which calls import_source_media_as_attachment() directly and must track
	 * failures in Content_Processor::$failed_media so the import service aborts.
	 */
	public function test_import_fails_when_gutenberg_video_block_cannot_be_downloaded(): void {
		// ARRANGE: A Gutenberg core/video block whose src URL will return 404.
		$broken_url                = 'https://source.example.com/nonexistent-video.mp4';
		$this->mock_post_overrides = array(
			'content' => '<!-- wp:video {"src":"' . $broken_url . '"} -->'
				. "\n<figure class=\"wp-block-video\"><video controls src=\"{$broken_url}\"></video></figure>"
				. "\n<!-- /wp:video -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8003,
			'title'     => 'Post With Broken Gutenberg Video Block',
			'content'   => '<p>Stale snapshot content.</p>',
			'link'      => 'https://source.example.com/post-with-broken-gutenberg-video',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Import should fail when a Gutenberg video block source cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-video.mp4',
			$result['error'],
			'Error message should include the failing video URL.'
		);

		// ASSERT: No post should have been created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '8003',
				)
			),
			'No post should be created when a Gutenberg video block import fails.'
		);
	}

	/**
	 * Verifies that import fails when re-importing an existing post whose fresh
	 * content contains a broken image.
	 *
	 * The update path (handle_imported_post) must abort before saving and must
	 * leave the existing post content unchanged.
	 */
	public function test_import_fails_on_update_path_when_image_cannot_be_downloaded(): void {
		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		// ARRANGE: Import the post once with clean content so it exists in the DB.
		$post_data = array(
			'id'        => 8004,
			'title'     => 'Post For Update-Path Test',
			'content'   => '<p>Original clean content.</p>',
			'link'      => 'https://source.example.com/post-update-path-test',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'], 'First import should succeed.' );
		$post_id          = $first['post_id'];
		$original_content = get_post_field( 'post_content', $post_id );

		// ARRANGE: Configure fresh content to include a broken image URL.
		$broken_url                = 'https://source.example.com/nonexistent-update-path.jpg';
		$this->mock_post_overrides = array(
			'content' => '<p>New content: <img src="' . $broken_url . '" alt="broken"></p>',
		);

		// ACT: Re-import the same post — hits the update path (handle_imported_post).
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Update import should fail when an image cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-update-path.jpg',
			$result['error'],
			'Error message should include the failing image URL.'
		);

		// ASSERT: The existing post must not have been overwritten.
		$this->assertSame(
			$original_content,
			get_post_field( 'post_content', $post_id ),
			'Existing post content must remain unchanged when update import fails.'
		);
	}

	/**
	 * Verifies that import fails when a Gutenberg core/audio block contains an
	 * audio file that cannot be downloaded.
	 *
	 * The core/audio block is processed by Content_Processor::process_media_block(),
	 * which calls import_source_media_as_attachment() directly and must track
	 * failures in Content_Processor::$failed_media so the import service aborts.
	 */
	public function test_import_fails_when_gutenberg_audio_block_cannot_be_downloaded(): void {
		// ARRANGE: A Gutenberg core/audio block whose src URL will return 404.
		$broken_url                = 'https://source.example.com/nonexistent-audio.mp3';
		$this->mock_post_overrides = array(
			'content' => '<!-- wp:audio {"src":"' . $broken_url . '"} -->'
				. "\n<figure class=\"wp-block-audio\"><audio controls src=\"{$broken_url}\"></audio></figure>"
				. "\n<!-- /wp:audio -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8005,
			'title'     => 'Post With Broken Gutenberg Audio Block',
			'content'   => '<p>Stale snapshot content.</p>',
			'link'      => 'https://source.example.com/post-with-broken-gutenberg-audio',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Import should fail when a Gutenberg audio block source cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-audio.mp3',
			$result['error'],
			'Error message should include the failing audio URL.'
		);

		// ASSERT: No post should have been created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '8005',
				)
			),
			'No post should be created when a Gutenberg audio block import fails.'
		);
	}

	/**
	 * Verifies that import fails when a Gutenberg core/gallery block contains an
	 * image that cannot be downloaded.
	 *
	 * A legacy gallery stores its images only in the block markup. The shared
	 * media pass scans it and records the download failure, which aborts the
	 * import.
	 */
	public function test_import_fails_when_gutenberg_gallery_block_cannot_be_downloaded(): void {
		// ARRANGE: A legacy core/gallery block with a broken image URL.
		$broken_url = 'https://source.example.com/nonexistent-gallery.jpg';

		$this->mock_post_overrides = array(
			'content' => '<!-- wp:gallery -->'
				. "\n<figure class=\"wp-block-gallery\"><ul class=\"blocks-gallery-grid\">"
				. "<li class=\"blocks-gallery-item\"><figure><img src=\"{$broken_url}\" alt=\"\" /></figure></li>"
				. '</ul></figure>'
				. "\n<!-- /wp:gallery -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8006,
			'title'     => 'Post With Broken Gutenberg Gallery Block',
			'content'   => '<p>Stale snapshot content.</p>',
			'link'      => 'https://source.example.com/post-with-broken-gutenberg-gallery',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must fail with a message identifying the broken URL.
		$this->assertFalse( $result['success'], 'Import should fail when a Gutenberg gallery image cannot be downloaded.' );
		$this->assertStringContainsString(
			'nonexistent-gallery.jpg',
			$result['error'],
			'Error message should include the failing gallery image URL.'
		);

		// ASSERT: No post should have been created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '8006',
				)
			),
			'No post should be created when a Gutenberg gallery block image import fails.'
		);
	}

	/**
	 * Verifies that import aborts when no source site URL is configured.
	 *
	 * Covers both the create path (handle_new_post) and the update path
	 * (handle_imported_post) to confirm both abort correctly.
	 */
	public function test_import_aborts_when_source_site_url_is_not_configured(): void {
		// ARRANGE: Remove the source URL configured by the base setUp().
		delete_option( Options::OPTION_CONNECTED_SITE_URL );

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 9901,
			'title'     => 'Fetch Failure Test Post',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/fetch-failure-test',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import a new post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import fails and no post was created.
		$this->assertFalse( $result['success'], 'Import should fail when no source URL is configured.' );
		$this->assertIsString(
			$result['error'],
			'An error message should be returned.'
		);
		$this->assertNotSame(
			'',
			$result['error'],
			'A non-empty error message should be returned.'
		);
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'      => 'post',
					'posts_per_page' => 1,
					'meta_key'       => 'safe_publish_source_post_id',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'     => '9901',
				)
			),
			'No post should be created when the fetch fails.'
		);

		// ACT: Simulate an existing post by re-configuring the URL, importing
		// once to create it, then removing the URL and re-importing.
		update_option( Options::OPTION_CONNECTED_SITE_URL, 'https://source.example.com' );
		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		delete_option( Options::OPTION_CONNECTED_SITE_URL );
		$update_result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Update path also aborts correctly.
		$this->assertFalse( $update_result['success'], 'Re-import should fail when no source URL is configured.' );
		$this->assertIsString( $update_result['error'] );
		$this->assertNotSame( '', $update_result['error'] );
	}

	/**
	 * Verifies that the featured image is imported when bulk re-importing an
	 * existing post.
	 *
	 * This guards the update path in handle_imported_post(): If the
	 * set_post_thumbnail() call were accidentally removed there, the thumbnail
	 * would silently stop being set on re-import and no other test would catch it.
	 */
	public function test_featured_image_is_imported_on_bulk_reimport(): void {
		// ARRANGE: Import a post with a featured image for the first time.
		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'             => 9001,
			'title'          => 'Post With Featured Image',
			'content'        => '<p>Content.</p>',
			'link'           => 'https://source.example.com/featured-image-post',
			'featured_media' => 100,
			'post_type'      => 'posts',
			'excerpt'        => '',
			'meta'           => array(),
			'terms'          => array(),
		);

		$this->mock_post_overrides = array( 'featured_media' => 100 );

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		// Remove the thumbnail so that only the re-import can restore it.
		delete_post_thumbnail( $first['post_id'] );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $first['post_id'] ) );

		// ACT: Re-import the same post (hits the update path).
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: The update path re-applies the featured image.
		$this->assertTrue( $second['success'] );
		$this->assertTrue( $second['existing'] );
		$this->assertGreaterThan(
			0,
			(int) get_post_thumbnail_id( $second['post_id'] ),
			'Bulk re-import must re-apply the featured image via the update path.'
		);
	}

	/**
	 * Verifies that a failed media import from one post does not bleed into the
	 * next post in a bulk import sequence.
	 *
	 * When the import service instance is reused across multiple posts (as in a
	 * bulk loop), a previous post's failed_media must be reset before the next
	 * post is processed. Posts with empty content must not inherit failures from
	 * the preceding import.
	 */
	public function test_failed_media_does_not_bleed_into_subsequent_import(): void {
		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		// ARRANGE: Post 8101 — has a broken image; import must fail.
		$broken_url                = 'https://source.example.com/nonexistent-bleed-test.jpg';
		$this->mock_post_overrides = array(
			'content' => '<p><img src="' . $broken_url . '" alt="broken"></p>',
		);

		$result_a = $this->import_service->import_post(
			array(
				'id'        => 8101,
				'title'     => 'Post With Broken Image',
				'content'   => '<p>Stale content.</p>',
				'link'      => 'https://source.example.com/post-bleed-a',
				'post_type' => 'posts',
			),
			$session_id
		);

		$this->assertFalse( $result_a['success'], 'First import should fail due to broken image.' );

		// ARRANGE: Post 8102 — empty content; import must succeed without inheriting
		// Post 8101's failed_media.
		$this->mock_post_overrides = array( 'content' => '' );

		// ACT: Import the second post using the same service instance (simulating bulk loop).
		$result_b = $this->import_service->import_post(
			array(
				'id'        => 8102,
				'title'     => 'Post With Empty Content',
				'content'   => '<p>Stale content.</p>',
				'link'      => 'https://source.example.com/post-bleed-b',
				'post_type' => 'posts',
			),
			$session_id
		);

		// ASSERT: The second import must succeed — stale failures must not bleed over.
		$this->assertTrue(
			$result_b['success'],
			'Second import must succeed and must not inherit the previous post\'s failed media.'
		);
	}

	/**
	 * Verifies that the production URL is present in both the block comment
	 * JSON attrs and innerHTML after a successful core/video block import.
	 *
	 * Content_Processor::process_media_block() must update attrs['src']/attrs['id'],
	 * innerHTML, and innerContent so the staging URL is fully replaced.
	 */
	public function test_video_block_innerHTML_is_updated_after_successful_import(): void {
		// ARRANGE: Use a .jpg URL so the existing HTTP/fixture mocking handles the
		// sideload end-to-end. The test is about innerHTML updating, not file type.
		$source_url                = 'https://source.example.com/uploads/clip.jpg';
		$this->mock_post_overrides = array(
			'content' => '<!-- wp:video {"src":"' . $source_url . '"} -->'
				. "\n<figure class=\"wp-block-video\"><video controls src=\"{$source_url}\"></video></figure>"
				. "\n<!-- /wp:video -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8201,
			'title'     => 'Post With Gutenberg Video Block',
			'content'   => '<p>Stale content.</p>',
			'link'      => 'https://source.example.com/post-with-video-block',
			'post_type' => 'posts',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must succeed.
		$this->assertTrue( $result['success'], 'Import should succeed for a valid video block.' );

		$saved_content = get_post_field( 'post_content', $result['post_id'] );

		// ASSERT: Production URL must appear in the block comment JSON attrs.
		$this->assertStringContainsString(
			'"src":"' . get_site_url(),
			$saved_content,
			'Production URL must appear in the block comment JSON attrs after a successful video block import.'
		);

		// ASSERT: Production URL must appear in an HTML src attribute.
		$this->assertStringContainsString(
			'src="' . get_site_url(),
			$saved_content,
			'Production URL must appear in an HTML src attribute in saved post content after a successful video block import.'
		);

		// ASSERT: The staging URL must not appear anywhere in saved post content.
		$this->assertStringNotContainsString(
			'source.example.com',
			$saved_content,
			'Staging URL must not remain in saved post content after a successful video block import.'
		);
	}

	/**
	 * Verifies that the production URL is present in both the block comment
	 * JSON attrs and innerHTML after a successful core/audio block import.
	 *
	 * Content_Processor::process_media_block() must update attrs['src']/attrs['id'],
	 * innerHTML, and innerContent so the staging URL is fully replaced.
	 */
	public function test_audio_block_innerHTML_is_updated_after_successful_import(): void {
		// ARRANGE: Use a .jpg URL so the existing HTTP/fixture mocking handles the
		// sideload end-to-end. The test is about innerHTML updating, not file type.
		$source_url                = 'https://source.example.com/uploads/track.jpg';
		$this->mock_post_overrides = array(
			'content' => '<!-- wp:audio {"src":"' . $source_url . '"} -->'
				. "\n<figure class=\"wp-block-audio\"><audio controls src=\"{$source_url}\"></audio></figure>"
				. "\n<!-- /wp:audio -->",
		);

		$session_id = $this->repository->create_session( 'https://source.example.com', 'bulk' );

		$post_data = array(
			'id'        => 8202,
			'title'     => 'Post With Gutenberg Audio Block',
			'content'   => '<p>Stale content.</p>',
			'link'      => 'https://source.example.com/post-with-audio-block',
			'post_type' => 'posts',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import must succeed.
		$this->assertTrue( $result['success'], 'Import should succeed for a valid audio block.' );

		$saved_content = get_post_field( 'post_content', $result['post_id'] );

		// ASSERT: Production URL must appear in the block comment JSON attrs.
		$this->assertStringContainsString(
			'"src":"' . get_site_url(),
			$saved_content,
			'Production URL must appear in the block comment JSON attrs after a successful audio block import.'
		);

		// ASSERT: Production URL must appear in an HTML src attribute.
		$this->assertStringContainsString(
			'src="' . get_site_url(),
			$saved_content,
			'Production URL must appear in an HTML src attribute in saved post content after a successful audio block import.'
		);

		// ASSERT: The staging URL must not appear anywhere in saved post content.
		$this->assertStringNotContainsString(
			'source.example.com',
			$saved_content,
			'Staging URL must not remain in saved post content after a successful audio block import.'
		);
	}

	/**
	 * Verifies that a post with empty content is imported with empty content.
	 */
	public function test_import_preserves_empty_content(): void {
		// ARRANGE: Source post with empty content.
		$this->mock_post_overrides = array(
			'content' => '',
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9300,
			'title'     => 'Empty Content Post',
			'content'   => '',
			'link'      => 'https://source.example.com/empty-content',
			'post_type' => 'posts',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Import must succeed.
		$this->assertTrue(
			$result['success'],
			'Import should succeed for a post with empty content.'
		);

		// ASSERT: Stored content must be empty, not a placeholder.
		$this->assertSame(
			'',
			get_post_field( 'post_content', $result['post_id'] ),
			'Empty source content must remain empty on the destination.'
		);
	}

	/**
	 * Verifies that import fails when the API response lacks raw field values
	 * (view context instead of edit context).
	 *
	 * Without raw values, the rendered variants would silently bake in
	 * display-filter artifacts (smart quotes, wpautop, etc.), breaking
	 * data parity.
	 */
	public function test_import_fails_when_raw_fields_unavailable(): void {
		// ARRANGE: Override the post API response to only include
		// rendered fields (no raw), simulating a view-context response.
		$rendered_only = function ( $preempt, $args, $url ) {
			unset( $args );

			if ( ! str_contains( $url, 'wp-json/wp/v2/posts/' ) ) {
				return $preempt;
			}

			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => (string) wp_json_encode(
					array(
						'id'      => 1,
						'title'   => array(
							'rendered' => 'Rendered Title',
						),
						'content' => array(
							'rendered' => '<p>Rendered content.</p>',
						),
						'excerpt' => array(
							'rendered' => '<p>Rendered excerpt.</p>',
						),
						'link'    => 'https://source.example.com/test',
						'meta'    => array(),
					)
				),
				'headers'  => array(),
			);
		};

		add_filter( 'pre_http_request', $rendered_only, 4, 3 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9200,
			'title'     => 'Should Not Import',
			'content'   => '<p>Stale snapshot.</p>',
			'link'      => 'https://source.example.com/rendered-only',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		remove_filter( 'pre_http_request', $rendered_only, 4 );

		// ASSERT: Import must fail.
		$this->assertFalse(
			$result['success'],
			'Import should fail when raw fields are unavailable.'
		);

		// ASSERT: Error surfaces the specific raw-fields reason, not a generic
		// fetch-failed message.
		$this->assertStringContainsString(
			'missing required raw values',
			$result['error'],
			'Error should surface the specific raw-fields fetch failure.'
		);

		// ASSERT: No post should have been created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '9200',
				)
			),
			'No post should be created when raw fields are missing.'
		);
	}

	/**
	 * Verifies that slug, comment_status, ping_status, and menu_order are
	 * preserved when importing a new post via the bulk path.
	 */
	public function test_import_preserves_slug_and_post_fields(): void {
		// ARRANGE: Source post with specific field values.
		$this->mock_post_overrides = array(
			'slug'           => 'custom-slug',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'menu_order'     => 5,
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9400,
			'title'     => 'Post With Custom Fields',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/custom-slug',
			'post_type' => 'posts',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Import must succeed.
		$this->assertTrue(
			$result['success'],
			'Import should succeed.'
		);

		$post = get_post( $result['post_id'] );

		// ASSERT: Fields must match the source values.
		$this->assertSame(
			'custom-slug',
			$post->post_name,
			'Slug must be preserved from the source post.'
		);
		$this->assertSame(
			'closed',
			$post->comment_status,
			'Comment status must be preserved from the source post.'
		);
		$this->assertSame(
			'closed',
			$post->ping_status,
			'Ping status must be preserved from the source post.'
		);
		$this->assertSame(
			5,
			$post->menu_order,
			'Menu order must be preserved from the source post.'
		);
	}

	/**
	 * Verifies that a newly imported post lands as draft even when the queued
	 * item carries a custom source status; insert hard-codes draft, so the
	 * source status is never propagated.
	 */
	public function test_new_import_always_creates_draft(): void {
		// ARRANGE: A queued item whose source status is a custom editorial
		// status the engine must ignore.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);
		$post_data  = array(
			'id'        => 9500,
			'title'     => 'Custom Status Source Post',
			'content'   => '<p>Body.</p>',
			'link'      => 'https://source.example.com/custom-status',
			'post_type' => 'posts',
			'status'    => 'pitch',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Created as draft.
		$this->assertTrue( $result['success'], 'Import should succeed.' );
		$this->assertSame(
			'draft',
			get_post_status( $result['post_id'] ),
			'A new import must land as draft regardless of source status.'
		);
	}

	/**
	 * Verifies that slug, comment_status, ping_status, and menu_order are
	 * updated when re-importing an existing post via the bulk path.
	 */
	public function test_reimport_updates_slug_and_post_fields(): void {
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		// ARRANGE: Import once with default field values.
		$post_data = array(
			'id'        => 9401,
			'title'     => 'Post For Field Update Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/field-update-test',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post(
			$post_data,
			$session_id
		);
		$this->assertTrue( $first['success'], 'Initial import should succeed.' );

		// ARRANGE: Re-import with updated field values.
		$this->mock_post_overrides = array(
			'slug'           => 'updated-slug',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'menu_order'     => 3,
		);

		// ACT: Re-import the same post.
		$second = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Re-import must succeed.
		$this->assertTrue( $second['success'], 'Re-import should succeed.' );
		$this->assertTrue( $second['existing'], 'Should be flagged as existing.' );

		$post = get_post( $second['post_id'] );

		// ASSERT: Fields must reflect the updated source values.
		$this->assertSame(
			'updated-slug',
			$post->post_name,
			'Slug must be updated on re-import.'
		);
		$this->assertSame(
			'closed',
			$post->comment_status,
			'Comment status must be updated on re-import.'
		);
		$this->assertSame(
			'closed',
			$post->ping_status,
			'Ping status must be updated on re-import.'
		);
		$this->assertSame(
			3,
			$post->menu_order,
			'Menu order must be updated on re-import.'
		);
	}

	/**
	 * Verifies that failed update-history writes surface for single and bulk
	 * imports.
	 *
	 * @dataProvider session_type_provider
	 *
	 * @param string $session_type Import session type under test.
	 */
	public function test_update_warns_when_history_write_fails(
		string $session_type
	): void {
		// ARRANGE: An existing imported post and a session whose item INSERT
		// will fail.
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Existing title',
				'post_content' => '<p>Existing content.</p>',
			)
		);
		update_post_meta( $post_id, Options::META_SOURCE_POST_ID, 9402 );
		update_post_meta(
			$post_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			$session_type
		);
		$this->mock_post_overrides = array(
			'title'   => 'Updated title',
			'content' => '<p>Updated content.</p>',
		);

		$this->fail_table_queries( 'INSERT', Import_Items_Table::table_name() );

		// ACT: Update through the shared single/bulk import service path, then
		// stop the injection before asserting.
		$result = $this->import_service->import_post(
			array(
				'id'        => 9402,
				'title'     => 'Queued title',
				'link'      => 'https://source.example.com/history-write-failure',
				'post_type' => 'posts',
			),
			$session_id
		);
		$this->restore_failing_queries();

		// ASSERT: The update succeeds but explicitly reports that rollback is
		// unavailable.
		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['existing'] );
		$this->assertSame(
			array( array( 'type' => 'history_write_failed' ) ),
			$result['warnings']
		);
		$this->assertSame( array(), $this->repository->get_session_items( $session_id ) );

		$updated_post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $updated_post );
		$this->assertSame( 'Updated title', $updated_post->post_title );
		$this->assertSame( '<p>Updated content.</p>', $updated_post->post_content );
	}

	/**
	 * Provides every controller session type using the shared import service.
	 *
	 * @return array<string, array{string}> Session type cases.
	 */
	public function session_type_provider(): array {
		return array(
			'single import' => array( 'single' ),
			'bulk import'   => array( 'bulk' ),
		);
	}

	/**
	 * Verifies that the update path stores a backslash-bearing source identity
	 * intact, so a later re-import still resolves the same post instead of
	 * creating a duplicate.
	 */
	public function test_reimport_preserves_backslash_in_source_identity(): void {
		// ARRANGE: A connected source whose path carries a backslash.
		$source_site = 'https://source.example.com/bl\og';
		update_option( Options::OPTION_CONNECTED_SITE_URL, $source_site );

		$session_id = $this->repository->create_session( $source_site, 'bulk' );

		$post_data = array(
			'id'        => 9455,
			'title'     => 'Post For Backslash Identity Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/bl\og/backslash-identity',
			'post_type' => 'posts',
		);

		// ACT: Create, re-import to take the update path, then re-import again so
		// the lookup has to read back what the update path wrote.
		try {
			$first  = $this->import_service->import_post( $post_data, $session_id );
			$second = $this->import_service->import_post( $post_data, $session_id );
			$third  = $this->import_service->import_post( $post_data, $session_id );
		} finally {
			delete_option( Options::OPTION_CONNECTED_SITE_URL );
		}

		// ASSERT: The update path wrote the identity intact, so the third import
		// resolved the same post rather than creating a second one.
		$this->assertTrue( $first['success'] );
		$this->assertTrue( $second['success'] );
		$this->assertTrue( $second['existing'] );
		$this->assertTrue( $third['existing'] );
		$this->assertSame( $first['post_id'], $third['post_id'] );
		$this->assertSame(
			$source_site,
			get_post_meta(
				$second['post_id'],
				Options::META_SOURCE_SITE_URL,
				true
			)
		);
	}

	/**
	 * Verifies that import error results use the fresh title from the source
	 * site, not the stale snapshot title from the listing page.
	 *
	 * When the fresh content fetch succeeds but a later content write fails,
	 * the returned error must carry the freshly fetched
	 * title so that log entries and UI messages reference the correct,
	 * up-to-date post name.
	 */
	public function test_import_error_uses_fresh_title_not_snapshot_title(): void {
		// ARRANGE: Use a filtered user so the <form> content is changed. The
		// listing snapshot uses a stale title, but the fresh endpoint does not.
		$author_id = self::factory()->user->create(
			array( 'role' => 'author' )
		);
		wp_set_current_user( $author_id );

		$this->mock_post_overrides = array(
			'title'   => 'Fresh Title From Source',
			'content' => '<p>OK</p><form action="x"><input></form>',
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9501,
			'title'     => 'Stale Snapshot Title',
			'content'   => '<p>Stale content.</p>',
			'link'      => 'https://source.example.com/fresh-title-test',
			'post_type' => 'posts',
		);

		// ACT: Import the post and detect WordPress' filtered result.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Import must fail due to filtering.
		$this->assertFalse(
			$result['success'],
			'Import should fail when content is filtered.'
		);

		// ASSERT: The error result must carry the fresh title, not the stale
		// snapshot title passed in $post_data.
		$this->assertSame(
			'Fresh Title From Source',
			$result['title'],
			'Error result must use the freshly fetched title, '
				. 'not the stale snapshot title.'
		);
	}

	/**
	 * Verifies that an absent fresh title cannot overwrite an existing post.
	 */
	public function test_reimport_rejects_absent_fresh_title(): void {
		// ARRANGE: Import a post with non-empty destination fields.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);
		$post_data  = array(
			'id'        => 9502,
			'title'     => 'Snapshot Title',
			'content'   => '<p>Snapshot content.</p>',
			'link'      => 'https://source.example.com/empty-fresh-title',
			'post_type' => 'posts',
		);
		$first      = $this->import_service->import_post(
			$post_data,
			$session_id
		);
		$this->assertTrue( $first['success'] );

		$this->mock_post_overrides = array(
			'omit_title' => true,
			'content'    => '<p>Replacement content.</p>',
		);

		// ACT: Re-import after the fresh source response omits the title.
		$second = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Validation fails before any destination field is overwritten.
		$this->assertFalse( $second['success'] );
		$this->assertStringContainsString(
			'missing required raw values for supported fields: title',
			$second['error']
		);
		$post = get_post( $first['post_id'] );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( 'Test Post', $post->post_title );
		$this->assertSame( '<p>Test content.</p>', $post->post_content );
	}

	/**
	 * Verifies that the update path preserves the existing post status instead
	 * of resetting it to 'draft', so re-imports never silently unpublish live
	 * posts.
	 */
	public function test_bulk_reimport_preserves_post_status(): void {
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		// ARRANGE: Import a post, then manually publish it.
		$post_data = array(
			'id'        => 9502,
			'title'     => 'Publishable Post',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/preserve-status',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post(
			$post_data,
			$session_id
		);
		$this->assertTrue( $first['success'] );

		wp_update_post(
			array(
				'ID'          => $first['post_id'],
				'post_status' => 'publish',
			)
		);
		$this->assertSame(
			'publish',
			get_post_status( $first['post_id'] )
		);

		// ACT: Bulk re-import the same post.
		$second = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Re-import succeeds and post stays published.
		$this->assertTrue( $second['success'] );
		$this->assertTrue( $second['existing'] );
		$this->assertSame(
			'publish',
			get_post_status( $second['post_id'] ),
			'Bulk re-import must not change post status.'
		);
	}

	/**
	 * Verifies that post_password is preserved when importing a new
	 * password-protected post via the bulk path.
	 */
	public function test_import_preserves_post_password(): void {
		// ARRANGE: Source post with a password.
		$this->mock_post_overrides = array(
			'password' => 's3cret',
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9601,
			'title'     => 'Password Protected Post',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/password-post',
			'post_type' => 'posts',
		);

		// ACT: Import the post.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Import must succeed.
		$this->assertTrue(
			$result['success'],
			'Import should succeed.'
		);

		$post = get_post( $result['post_id'] );

		// ASSERT: Password must match the source value.
		$this->assertSame(
			's3cret',
			$post->post_password,
			'Post password must be preserved from the source post.'
		);
	}

	/**
	 * Verifies that post_password is updated when re-importing an existing post
	 * via the bulk path.
	 */
	public function test_reimport_updates_post_password(): void {
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		// ARRANGE: Import once with a password.
		$this->mock_post_overrides = array(
			'password' => 'original',
		);

		$post_data = array(
			'id'        => 9602,
			'title'     => 'Post For Password Update Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/password-update',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post(
			$post_data,
			$session_id
		);
		$this->assertTrue(
			$first['success'],
			'Initial import should succeed.'
		);
		$this->assertSame(
			'original',
			get_post( $first['post_id'] )->post_password
		);

		// ARRANGE: Re-import with an updated password.
		$this->mock_post_overrides = array(
			'password' => 'changed',
		);

		// ACT: Re-import the same post.
		$second = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Re-import must succeed.
		$this->assertTrue(
			$second['success'],
			'Re-import should succeed.'
		);
		$this->assertTrue(
			$second['existing'],
			'Should be flagged as existing.'
		);

		// ASSERT: Password must reflect the updated source value.
		$this->assertSame(
			'changed',
			get_post( $second['post_id'] )->post_password,
			'Post password must be updated on re-import.'
		);
	}

	/**
	 * Verifies that resolve_post_type() consults the post type's own cap map,
	 * so wp_navigation (which maps every edit cap to edit_theme_options)
	 * imports are permitted for users with edit_theme_options but NOT
	 * edit_posts — the case the hardcoded edit_posts/edit_pages branch missed.
	 */
	public function test_resolve_post_type_grants_wp_navigation_to_theme_options_user(): void {
		// ARRANGE: A subscriber granted edit_theme_options but not edit_posts
		// or edit_pages — verifies the type's own cap map drives the check.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'edit_theme_options' );
		wp_set_current_user( $user_id );

		// ACT: Resolve the wp_navigation post type for this user.
		$result = $this->import_service->resolve_post_type( 'wp_navigation' );

		// ASSERT: The type resolves (import permitted).
		$this->assertSame( 'wp_navigation', $result );
	}

	/**
	 * Verifies that an authenticated user without edit_theme_options is
	 * rejected from importing wp_navigation, exercising the generalized
	 * cap-map branch.
	 */
	public function test_resolve_post_type_rejects_wp_navigation_without_theme_options(): void {
		// ARRANGE: A plain Subscriber lacks both manage_options and edit_theme_options.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		// ACT: Resolve the wp_navigation post type for this user.
		$result = $this->import_service->resolve_post_type( 'wp_navigation' );

		// ASSERT: Resolution is denied with a capability error.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'post_type_capability_denied', $result->get_error_code() );
	}

	/**
	 * Verifies that resolve_post_type() permits wp_block imports for a user with
	 * edit_posts, since wp_block maps its edit cap to edit_posts — so the source
	 * service user's existing grant covers it without a dedicated capability.
	 */
	public function test_resolve_post_type_grants_wp_block_to_edit_posts_user(): void {
		// ARRANGE: A subscriber granted edit_posts but not manage_options.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'edit_posts' );
		wp_set_current_user( $user_id );

		// ACT: Resolve the wp_block post type for this user.
		$result = $this->import_service->resolve_post_type( 'wp_block' );

		// ASSERT: The type resolves (import permitted).
		$this->assertSame( 'wp_block', $result );
	}

	/**
	 * Verifies that import fails when the source post type is not registered on
	 * the destination site.
	 */
	public function test_import_fails_for_unregistered_post_type(): void {
		// ARRANGE: Use a post type that is not registered.
		$post_data = array(
			'id'        => 9801,
			'title'     => 'Unregistered CPT Post',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/unregistered',
			'post_type' => 'gadgets',
		);

		// ACT: Attempt import.
		$result = $this->import_service->import_post(
			$post_data
		);

		// ASSERT: Import fails with a descriptive error.
		$this->assertFalse(
			$result['success'],
			'Import should fail for an unregistered post type.'
		);
		$this->assertStringContainsString(
			'gadgets',
			$result['error'],
			'Error should name the unregistered post type.'
		);
	}

	/**
	 * Verifies that find_imported_post() always scopes by source site URL, so
	 * neither another source's post nor an empty identity resolves.
	 */
	public function test_find_imported_post_scopes_by_source_site_url(): void {
		// ARRANGE: A destination post tagged with source A.
		$dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta( $dest_id, Options::META_SOURCE_POST_ID, 5000 );
		update_post_meta(
			$dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source-a.example.com'
		);

		// ACT + ASSERT: Same-source lookup returns the post.
		$same_source = $this->import_service->find_imported_post(
			5000,
			'https://source-a.example.com'
		);
		$this->assertNotNull( $same_source );
		$this->assertSame( $dest_id, $same_source->ID );

		// ACT + ASSERT: Different-source lookup returns null.
		$wrong_source = $this->import_service->find_imported_post(
			5000,
			'https://source-b.example.com'
		);
		$this->assertNull( $wrong_source );

		// ACT + ASSERT: An empty identity resolves nothing.
		$this->assertNull( $this->import_service->find_imported_post( 5000, '' ) );
	}

	/**
	 * Verifies that fetch_imported_posts_by_source_ids() always scopes by
	 * source site URL, so neither another source's post nor an empty identity
	 * resolves.
	 */
	public function test_fetch_imported_posts_by_source_ids_scopes_by_source_site_url(): void {
		// ARRANGE: A destination post tagged with source A.
		$dest_id = self::factory()->post->create();
		update_post_meta( $dest_id, Options::META_SOURCE_POST_ID, 5100 );
		update_post_meta(
			$dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source-a.example.com'
		);

		// ACT + ASSERT: Same-source lookup maps the source ID to the post.
		$same_source = $this->import_service->fetch_imported_posts_by_source_ids(
			array( 5100 ),
			'https://source-a.example.com'
		);
		$this->assertArrayHasKey( 5100, $same_source );
		$this->assertSame( $dest_id, $same_source[5100]->ID );

		// ACT + ASSERT: Different-source lookup maps nothing.
		$this->assertSame(
			array(),
			$this->import_service->fetch_imported_posts_by_source_ids(
				array( 5100 ),
				'https://source-b.example.com'
			)
		);

		// ACT + ASSERT: An empty identity maps nothing either.
		$this->assertSame(
			array(),
			$this->import_service->fetch_imported_posts_by_source_ids(
				array( 5100 ),
				''
			)
		);
	}

	/**
	 * Verifies that a first import with no connected source fails without
	 * creating a post, so an empty identity cannot reach the insert.
	 *
	 * Locks the fresh-content fetch guard rather than the identity scoping.
	 */
	public function test_import_without_connection_creates_no_post(): void {
		// ARRANGE: Drop the connection the base class configures.
		delete_option( Options::OPTION_CONNECTED_SITE_URL );

		// ACT: Import a source post that has no local counterpart.
		$result = $this->import_service->import_post(
			array(
				'id'        => 5200,
				'title'     => 'Unconnected Import',
				'content'   => '<p>Stale snapshot content.</p>',
				'link'      => 'https://source-a.example.com/unconnected',
				'post_type' => 'posts',
			)
		);

		// ASSERT: The import fails on the fresh-content fetch.
		$this->assertFalse( $result['success'] );

		// ASSERT: No post carries the source ID.
		$this->assertSame( array(), $this->posts_for_source_id( 5200 ) );
	}

	/**
	 * Verifies that a re-import with no connected source leaves a post imported
	 * from another source untouched, rather than updating it as its own.
	 *
	 * Locks the same fetch guard.
	 */
	public function test_import_without_connection_leaves_other_source_post_alone(): void {
		// ARRANGE: A post from source A holding the source ID, and no
		// connection configured.
		$dest_id = self::factory()->post->create(
			array(
				'post_title'   => 'Source A Post',
				'post_content' => '<p>Source A content.</p>',
			)
		);
		update_post_meta( $dest_id, Options::META_SOURCE_POST_ID, 5300 );
		update_post_meta(
			$dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source-a.example.com'
		);
		delete_option( Options::OPTION_CONNECTED_SITE_URL );

		// ACT: Import the same source ID.
		$result = $this->import_service->import_post(
			array(
				'id'        => 5300,
				'title'     => 'Overwriting Import',
				'content'   => '<p>Incoming content.</p>',
				'link'      => 'https://source-b.example.com/overwriting',
				'post_type' => 'posts',
			)
		);

		// ASSERT: The import fails and source A's post is the only one for the
		// source ID, with its title and content intact.
		$this->assertFalse( $result['success'] );
		$this->assertSame( array( $dest_id ), $this->posts_for_source_id( 5300 ) );

		$dest_post = get_post( $dest_id );
		$this->assertInstanceOf( WP_Post::class, $dest_post );
		$this->assertSame( 'Source A Post', $dest_post->post_title );
		$this->assertSame( '<p>Source A content.</p>', $dest_post->post_content );
	}

	/**
	 * Returns the IDs of posts tagged with a source post ID.
	 *
	 * @param int $source_id Source post ID stored in post meta.
	 * @return int[] Matching post IDs.
	 */
	private function posts_for_source_id( int $source_id ): array {
		return get_posts(
			array(
				'fields'           => 'ids',
				'post_type'        => 'any',
				'post_status'      => 'any',
				'posts_per_page'   => 5,
				'suppress_filters' => false,
				'meta_key'         => Options::META_SOURCE_POST_ID,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'       => (string) $source_id,
			)
		);
	}

	/**
	 * Verifies that the bulk import path writes an item row when
	 * post-type resolution returns a WP_Error.
	 */
	public function test_bulk_import_logs_failure_when_post_type_unregistered(): void {
		// ARRANGE: Bulk session targeting an unregistered post type.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9803,
			'title'     => 'Bulk Import With Unregistered CPT',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/bulk-unregistered',
			'post_type' => 'gadgets',
		);

		// ACT: Run the import through the bulk path (real session_id).
		$result = $this->import_service->import_post(
			$post_data,
			$session_id
		);

		// ASSERT: Import fails for the unregistered post type.
		$this->assertFalse(
			$result['success'],
			'Import should fail for an unregistered post type.'
		);

		// ASSERT: An item row was written for the session.
		$items = ( new History_Repository() )->get_session_items( $session_id );

		$this->assertCount(
			1,
			$items,
			'Bulk import must write an item row when post-type resolution fails.'
		);
		$this->assertSame(
			'error',
			$items[0]['status'],
			'Item row must record the import as an error.'
		);
		$this->assertSame(
			9803,
			(int) $items[0]['source_post_id'],
			'Item row must reference the failing source post ID.'
		);
	}

	/**
	 * Verifies that the bulk import path writes an item row and that session
	 * counts reflect the failure when required fields are missing.
	 *
	 * Without this, a malformed payload entry would silently disappear from
	 * the session's projected counts because they are aggregated from the
	 * items table at read time.
	 */
	public function test_bulk_import_logs_failure_for_missing_required_fields(): void {
		// ARRANGE: Bulk session and two malformed payloads — one missing
		// the title, one missing the source post ID.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$missing_title = array(
			'id'        => 9810,
			'title'     => '',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/no-title',
			'post_type' => 'posts',
		);

		$missing_id = array(
			'id'        => 0,
			'title'     => 'Has Title But No ID',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/no-id',
			'post_type' => 'posts',
		);

		// ACT: Import both malformed payloads.
		$result_missing_title = $this->import_service->import_post(
			$missing_title,
			$session_id
		);
		$result_missing_id    = $this->import_service->import_post(
			$missing_id,
			$session_id
		);

		// ASSERT: Both imports fail.
		$this->assertFalse(
			$result_missing_title['success'],
			'Import should fail when title is empty.'
		);
		$this->assertFalse(
			$result_missing_id['success'],
			'Import should fail when source post ID is zero.'
		);

		// ASSERT: Two item rows were written, both with status 'error'.
		$items = $this->get_session_items_for_test( $session_id );

		$this->assertCount(
			2,
			$items,
			'Bulk import must write one item row per validation failure.'
		);
		$this->assertSame( 'error', $items[0]['status'] );
		$this->assertSame( 'error', $items[1]['status'] );

		// ASSERT: source_post_id is preserved when present (missing_title)
		// and stored as null when the source payload lacks an id (missing_id).
		$this->assertSame( 9810, (int) $items[0]['source_post_id'] );
		$this->assertNull( $items[1]['source_post_id'] );

		// ASSERT: Session counts project the failures from the items table.
		$session = $this->repository->get_session( $session_id );
		$this->assertSame( 2, (int) $session['total_items'] );
		$this->assertSame( 2, (int) $session['failed'] );
		$this->assertSame( 0, (int) $session['successful'] );
	}

	/**
	 * Verifies that import fails when the current user lacks the capability
	 * required for the target post type.
	 */
	public function test_import_fails_when_user_lacks_capability(): void {
		// ARRANGE: Switch to a user without edit_posts.
		wp_set_current_user(
			self::factory()->user->create(
				array( 'role' => 'subscriber' )
			)
		);

		$post_data = array(
			'id'        => 9802,
			'title'     => 'Subscriber Import Attempt',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/subscriber',
			'post_type' => 'posts',
		);

		// ACT: Attempt import.
		$result = $this->import_service->import_post(
			$post_data
		);

		// ASSERT: Import fails with a permission error.
		$this->assertFalse(
			$result['success'],
			'Import should fail for a user without edit_posts.'
		);
		$this->assertStringContainsString(
			'permission',
			$result['error'],
			'Error should mention insufficient permission.'
		);
	}

	/**
	 * Verifies that the resolved source author is used as post_author when a
	 * matching destination user exists.
	 */
	public function test_import_sets_post_author_from_matched_destination_user(): void {
		// ARRANGE: Destination user that matches the source author email.
		$destination_author_id = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'jane@source.example',
				'user_login' => 'jane-dest',
			)
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'jane@source.example',
				'login'        => 'jane-source',
				'display_name' => 'Jane Doe',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9900,
			'title'     => 'Post With Author Resolution',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/author-resolution',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Post is attributed to the matched destination user.
		$this->assertTrue( $result['success'], 'Import should succeed when author matches.' );
		$post = get_post( $result['post_id'] );
		$this->assertSame(
			$destination_author_id,
			(int) $post->post_author,
			'post_author must be the matched destination user ID.'
		);
	}

	/**
	 * Verifies that re-importing a post updates post_author to the freshly
	 * matched destination user.
	 */
	public function test_reimport_updates_post_author_from_matched_destination_user(): void {
		// ARRANGE: Two destination users with different emails.
		$first_author_id  = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'first@source.example',
			)
		);
		$second_author_id = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'second@source.example',
			)
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9901,
			'title'     => 'Author Update Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/author-update',
			'post_type' => 'posts',
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'first@source.example',
				'login'        => 'first',
				'display_name' => 'First',
			),
		);

		// ACT: Initial import with the first author.
		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'], 'Initial import should succeed.' );
		$this->assertSame(
			$first_author_id,
			(int) get_post( $first['post_id'] )->post_author
		);

		// ARRANGE: Source now reports the second author.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'second@source.example',
				'login'        => 'second',
				'display_name' => 'Second',
			),
		);

		// ACT: Re-import.
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_author reflects the new match.
		$this->assertTrue( $second['success'], 'Re-import should succeed.' );
		$this->assertSame(
			$second_author_id,
			(int) get_post( $second['post_id'] )->post_author,
			'post_author must be updated to the freshly matched destination user.'
		);
	}

	/**
	 * Verifies that import aborts with a specific error when no destination
	 * user matches the source author email.
	 */
	public function test_import_aborts_when_source_author_has_no_match(): void {
		// ARRANGE: Source author whose email has no destination match.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'unknown@source.example',
				'login'        => 'unknown',
				'display_name' => 'Unknown User',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9902,
			'title'     => 'Unmatched Author Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/unmatched-author',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import fails with a message naming display name, email, and login.
		$this->assertFalse( $result['success'], 'Import must fail when author cannot be matched.' );
		$this->assertStringContainsString( 'Unknown User', $result['error'] );
		$this->assertStringContainsString( 'unknown@source.example', $result['error'] );
		$this->assertStringContainsString( 'login: unknown', $result['error'] );

		// ASSERT: No post was created.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'post',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '9902',
				)
			)
		);
	}

	/**
	 * Verifies that import aborts with a distinct error when the source post
	 * has no resolvable author (deleted user or user ID 0 on the source).
	 */
	public function test_import_aborts_when_source_author_is_deleted(): void {
		// ARRANGE: Empty author payload — source post had no resolvable author.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => '',
				'login'        => '',
				'display_name' => '',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9903,
			'title'     => 'Deleted Author Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/deleted-author',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Failure with the "deleted on source" message.
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'deleted on the source', $result['error'] );
	}

	/**
	 * Verifies that author resolution runs before media download so a failed
	 * resolution does not leave orphan attachments on the destination.
	 */
	public function test_author_resolution_fails_before_media_is_downloaded(): void {
		// ARRANGE: Source content references an importable image, but the
		// safe_publish_author payload does not match any destination user.
		$this->mock_post_overrides = array(
			'content'             => '<p><img src="https://source.example.com/test-image.jpg" alt=""></p>',
			'safe_publish_author' => array(
				'email'        => 'noone@source.example',
				'login'        => 'noone',
				'display_name' => 'No One',
			),
		);

		$attachments_before = get_posts(
			array(
				'post_type'      => 'attachment',
				'posts_per_page' => -1,
				'post_status'    => 'any',
			)
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9905,
			'title'     => 'Media Skipped Test',
			'content'   => '<p>Stale.</p>',
			'link'      => 'https://source.example.com/media-skipped',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import fails with the no-match error.
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'No One', $result['error'] );

		// ASSERT: No new attachments were created.
		$attachments_after = get_posts(
			array(
				'post_type'      => 'attachment',
				'posts_per_page' => -1,
				'post_status'    => 'any',
			)
		);
		$this->assertCount(
			count( $attachments_before ),
			$attachments_after,
			'Author-resolution failure must not produce orphan attachments.'
		);
	}

	/**
	 * Verifies that a Subscriber on the destination is attributed as
	 * post_author when matched by email — no capability check is applied to
	 * the matched user.
	 */
	public function test_subscriber_match_is_attributed_as_post_author(): void {
		// ARRANGE: Destination Subscriber whose email matches the source author.
		$subscriber_id = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'subscriber@source.example',
			)
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'subscriber@source.example',
				'login'        => 'sub-source',
				'display_name' => 'Sub Source',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9906,
			'title'     => 'Subscriber Author Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/subscriber-author',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import succeeds and post_author is the Subscriber.
		$this->assertTrue(
			$result['success'],
			'Subscriber match must succeed — post_author has no capability requirement.'
		);
		$this->assertSame(
			$subscriber_id,
			(int) get_post( $result['post_id'] )->post_author
		);
	}

	/**
	 * Verifies that diagnostic source author meta is written on insert and
	 * refreshed on update.
	 */
	public function test_diagnostic_meta_is_written_and_refreshed(): void {
		// ARRANGE: Two destination users matching two different source emails.
		self::factory()->user->create(
			array(
				'user_email' => 'first@source.example',
			)
		);
		self::factory()->user->create(
			array(
				'user_email' => 'second@source.example',
			)
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'first@source.example',
				'login'        => 'first',
				'display_name' => 'First',
			),
		);

		$post_data = array(
			'id'        => 9907,
			'title'     => 'Diagnostic Meta Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/diagnostic-meta',
			'post_type' => 'posts',
		);

		// ACT: Initial import writes meta from the first source author.
		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		// ASSERT: Meta stored from initial import.
		$this->assertSame(
			'first@source.example',
			get_post_meta( $first['post_id'], Options::META_SOURCE_AUTHOR_EMAIL, true )
		);
		$this->assertSame(
			'first',
			get_post_meta( $first['post_id'], Options::META_SOURCE_AUTHOR_LOGIN, true )
		);

		// ARRANGE: Source now reports a different author.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'second@source.example',
				'login'        => 'second',
				'display_name' => 'Second',
			),
		);

		// ACT: Re-import refreshes the meta.
		$second = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $second['success'] );

		// ASSERT: Meta now reflects the second source author.
		$this->assertSame(
			'second@source.example',
			get_post_meta( $second['post_id'], Options::META_SOURCE_AUTHOR_EMAIL, true )
		);
		$this->assertSame(
			'second',
			get_post_meta( $second['post_id'], Options::META_SOURCE_AUTHOR_LOGIN, true )
		);
	}

	/**
	 * Verifies that the diagnostic source author meta is restored to its
	 * pre-update value when a re-import is rolled back.
	 *
	 * Mirrors the existing tracking_meta rollback behavior so that the meta
	 * describes the post's most recent SUCCESSFUL import, not a failed
	 * attempt.
	 */
	public function test_source_author_meta_is_restored_on_rollback(): void {
		// ARRANGE: Two destination users matching two source emails.
		self::factory()->user->create(
			array( 'user_email' => 'first@source.example' )
		);
		self::factory()->user->create(
			array( 'user_email' => 'second@source.example' )
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9909,
			'title'     => 'Rollback Meta Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/rollback-meta',
			'post_type' => 'posts',
			'meta'      => array( 'custom_field' => 'original' ),
		);

		$this->mock_post_overrides = array(
			'meta'                => array( 'custom_field' => 'original' ),
			'safe_publish_author' => array(
				'email'        => 'first@source.example',
				'login'        => 'first',
				'display_name' => 'First',
			),
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		// ARRANGE: Fresh content reports the second source author, but a
		// custom-meta write will fail and trigger rollback.
		$this->mock_post_overrides = array(
			'meta'                => array( 'custom_field' => 'updated' ),
			'safe_publish_author' => array(
				'email'        => 'second@source.example',
				'login'        => 'second',
				'display_name' => 'Second',
			),
		);

		$block_meta = function ( $check, $object_id, $meta_key ) {
			unset( $object_id );
			if ( 'custom_field' === $meta_key ) {
				return false;
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $block_meta, 10, 3 );

		// ACT: Re-import — must fail and roll back.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter( 'update_post_metadata', $block_meta, 10 );

		// ASSERT: Re-import failed.
		$this->assertFalse( $result['success'] );

		// ASSERT: source_author meta is restored to first-import values.
		$this->assertSame(
			'first@source.example',
			get_post_meta( $first['post_id'], Options::META_SOURCE_AUTHOR_EMAIL, true ),
			'Source author email meta must be rolled back to the pre-update value.'
		);
		$this->assertSame(
			'first',
			get_post_meta( $first['post_id'], Options::META_SOURCE_AUTHOR_LOGIN, true ),
			'Source author login meta must be rolled back to the pre-update value.'
		);
	}

	/**
	 * Verifies that the diagnostic source author meta keys never appear in the
	 * public REST response for a destination post.
	 *
	 * The underscore prefix marks the meta as private and we deliberately do
	 * not register it with show_in_rest, so REST consumers cannot read
	 * imported author PII from the destination site.
	 */
	public function test_diagnostic_meta_is_absent_from_public_rest_response(): void {
		// ARRANGE: Destination user matching the source author and a successful
		// import that writes the diagnostic meta.
		self::factory()->user->create(
			array(
				'user_email' => 'visible@source.example',
			)
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'visible@source.example',
				'login'        => 'visible',
				'display_name' => 'Visible',
			),
		);

		$post_data = array(
			'id'        => 9908,
			'title'     => 'REST Visibility Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/rest-visibility',
			'post_type' => 'posts',
		);

		$result = $this->import_service->import_post( $post_data );
		$this->assertTrue( $result['success'] );

		// ACT: Boot a fresh REST server and fetch the destination post.
		global $wp_rest_server;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, Squiz.PHP.DisallowMultipleAssignments.Found
		$server = $wp_rest_server = new \WP_REST_Server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$response = $server->dispatch(
			new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $result['post_id'] )
		);

		$data = $response->get_data();
		$meta = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : array();

		// ASSERT: Neither private meta key appears in the response or its
		// meta sub-object.
		$encoded = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString(
			Options::META_SOURCE_AUTHOR_EMAIL,
			$encoded,
			'Source author email meta key must not appear in public REST response.'
		);
		$this->assertStringNotContainsString(
			Options::META_SOURCE_AUTHOR_LOGIN,
			$encoded,
			'Source author login meta key must not appear in public REST response.'
		);
		$this->assertArrayNotHasKey(
			Options::META_SOURCE_AUTHOR_EMAIL,
			$meta
		);
		$this->assertArrayNotHasKey(
			Options::META_SOURCE_AUTHOR_LOGIN,
			$meta
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		$wp_rest_server = null;
	}

	/**
	 * Verifies that with the author fallback filter disabled (default), an
	 * unmatched source author aborts the import and persists no warning.
	 */
	public function test_unmatched_author_with_filter_disabled_aborts_without_warning(): void {
		// ARRANGE: Source author with no destination match; author fallback
		// filter not added.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'absent@source.example',
				'login'        => 'absent',
				'display_name' => 'Absent',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9910,
			'title'     => 'Filter Off Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/filter-off',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import fails and the item row carries no warnings.
		$this->assertFalse( $result['success'] );
		$items = $this->get_session_items_for_test( $session_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'error', $items[0]['status'] );
		$this->assertNull( $items[0]['warnings'] );
	}

	/**
	 * Verifies that enabling the author fallback filter has no effect when the
	 * source author already matches a destination user, and no warning is
	 * recorded.
	 */
	public function test_fallback_filter_does_not_warn_when_author_matches(): void {
		// ARRANGE: Destination user that matches the source author email.
		$matched_user_id = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'present@source.example',
			)
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'present@source.example',
				'login'        => 'present',
				'display_name' => 'Present',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9911,
			'title'     => 'Fallback No-Op Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/fallback-noop',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter(
			'safe_publish_import_allow_author_fallback',
			'__return_true'
		);

		// ASSERT: Match path used, no warnings on the result or item row.
		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $result['warnings'] );
		$this->assertSame(
			$matched_user_id,
			(int) get_post( $result['post_id'] )->post_author
		);

		$items = $this->get_session_items_for_test( $session_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'success', $items[0]['status'] );
		$this->assertNull( $items[0]['warnings'] );
	}

	/**
	 * Verifies that with the author fallback filter enabled, a new post with
	 * an unmatched author is attributed to the importing user, and the warning
	 * records that user's ID.
	 */
	public function test_fallback_attributes_new_post_to_importing_user(): void {
		// ARRANGE: Importing user; source author with no destination match.
		$importing_user_id = self::factory()->user->create(
			array( 'role' => 'editor' )
		);
		wp_set_current_user( $importing_user_id );

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'orphan@source.example',
				'login'        => 'orphan',
				'display_name' => 'Orphan',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9912,
			'title'     => 'Insert Fallback Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/insert-fallback',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter(
			'safe_publish_import_allow_author_fallback',
			'__return_true'
		);

		// ASSERT: Import succeeded and the post is attributed to the importer.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			$importing_user_id,
			(int) get_post( $result['post_id'] )->post_author
		);

		// ASSERT: Warning is on the result with the importer's id.
		$this->assertCount( 1, $result['warnings'] );
		$this->assertSame(
			array(
				'type'             => 'author_fallback_applied',
				'source'           => array(
					'email'        => 'orphan@source.example',
					'login'        => 'orphan',
					'display_name' => 'Orphan',
				),
				'fallback_user_id' => $importing_user_id,
			),
			$result['warnings'][0]
		);

		// ASSERT: Warning is persisted on the item row, encoded as JSON.
		$items = $this->get_session_items_for_test( $session_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'success', $items[0]['status'] );
		$persisted = json_decode( (string) $items[0]['warnings'], true );
		$this->assertSame( $result['warnings'], $persisted );
	}

	/**
	 * Verifies that with the author fallback filter enabled, re-importing a
	 * post with an unmatched author preserves the destination's existing
	 * post_author. The warning's fallback_user_id is null in this case.
	 */
	public function test_fallback_preserves_existing_author_on_update(): void {
		// ARRANGE: First import succeeds via a matched destination user.
		$matched_user_id = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'incumbent@source.example',
			)
		);

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'incumbent@source.example',
				'login'        => 'incumbent',
				'display_name' => 'Incumbent',
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9913,
			'title'     => 'Update Fallback Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/update-fallback',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );
		$this->assertSame(
			$matched_user_id,
			(int) get_post( $first['post_id'] )->post_author
		);

		// ARRANGE: Source now reports an unmatched author; enable the author
		// fallback filter.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'gone@source.example',
				'login'        => 'gone',
				'display_name' => 'Gone',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );

		// ACT: Re-import the same source post.
		$second = $this->import_service->import_post( $post_data, $session_id );

		remove_filter(
			'safe_publish_import_allow_author_fallback',
			'__return_true'
		);

		// ASSERT: post_author is unchanged from the first import.
		$this->assertTrue( $second['success'] );
		$this->assertSame(
			$matched_user_id,
			(int) get_post( $second['post_id'] )->post_author,
			'Update path with fallback must preserve the existing post_author.'
		);

		// ASSERT: Warning carries null fallback_user_id (kept-author semantic).
		$this->assertCount( 1, $second['warnings'] );
		$this->assertNull( $second['warnings'][0]['fallback_user_id'] );
		$this->assertSame(
			'gone@source.example',
			$second['warnings'][0]['source']['email']
		);
	}

	/**
	 * Verifies that a post whose author was set via the author fallback is
	 * preserved across subsequent updates that also trigger the fallback —
	 * even when the importing user differs from the one who triggered the
	 * original fallback.
	 */
	public function test_repeated_fallback_on_update_does_not_churn_author(): void {
		// ARRANGE: First importer triggers the author fallback on insert and
		// becomes the post's author.
		$first_importer_id = self::factory()->user->create(
			array( 'role' => 'editor' )
		);
		wp_set_current_user( $first_importer_id );

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'first-unmatched@source.example',
				'login'        => 'first-unmatched',
				'display_name' => 'First Unmatched',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9914,
			'title'     => 'Repeated Fallback Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/repeated-fallback',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );
		$this->assertSame(
			$first_importer_id,
			(int) get_post( $first['post_id'] )->post_author
		);

		// ARRANGE: Switch to a *different* importing user; source still
		// reports an unmatched author (different email to make sure the
		// update path runs).
		$second_importer_id = self::factory()->user->create(
			array( 'role' => 'editor' )
		);
		wp_set_current_user( $second_importer_id );

		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => 'second-unmatched@source.example',
				'login'        => 'second-unmatched',
				'display_name' => 'Second Unmatched',
			),
		);

		// ACT: Re-import the same source post under the second importer.
		$second = $this->import_service->import_post( $post_data, $session_id );

		remove_filter(
			'safe_publish_import_allow_author_fallback',
			'__return_true'
		);

		// ASSERT: post_author is still the first importer — match-or-keep
		// preserved the previously-fallback'd attribution.
		$this->assertTrue( $second['success'] );
		$this->assertSame(
			$first_importer_id,
			(int) get_post( $second['post_id'] )->post_author,
			'Update fallback must not overwrite a previously-applied fallback.'
		);
		$this->assertNull( $second['warnings'][0]['fallback_user_id'] );
	}

	/**
	 * Verifies that the source_author_unresolved error (deleted user on source)
	 * aborts the import even when the author fallback filter is enabled.
	 */
	public function test_fallback_does_not_relax_source_author_unresolved(): void {
		// ARRANGE: Source author with an empty email; author fallback filter on.
		$this->mock_post_overrides = array(
			'safe_publish_author' => array(
				'email'        => '',
				'login'        => '',
				'display_name' => '',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9916,
			'title'     => 'Unresolved Fallback Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/unresolved-fallback',
			'post_type' => 'posts',
		);

		// ACT: Run the bulk import path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter(
			'safe_publish_import_allow_author_fallback',
			'__return_true'
		);

		// ASSERT: Import aborts with the deleted-author message.
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString(
			'deleted on the source',
			$result['error']
		);
	}

	/**
	 * Verifies that a hierarchical post with source parent 0 is imported as
	 * top-level and stores no diagnostic parent meta.
	 */
	public function test_top_level_hierarchical_post_imports_without_parent_meta(): void {
		// ARRANGE: Page with source parent 0.
		$this->mock_post_overrides = array( 'parent' => 0 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9920,
			'title'     => 'Top Level Page',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/top-level-page',
			'post_type' => 'pages',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Imported as top-level with no diagnostic meta.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			0,
			(int) get_post( $result['post_id'] )->post_parent
		);
		$this->assertSame(
			'',
			get_post_meta(
				$result['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Verifies that a non-hierarchical post with a non-zero source parent is
	 * imported as top-level with no diagnostic meta — the field is ignored.
	 */
	public function test_non_hierarchical_post_ignores_source_parent(): void {
		// ARRANGE: 'posts' (non-hierarchical) with a non-zero parent in source.
		$this->mock_post_overrides = array( 'parent' => 555 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9921,
			'title'     => 'Non Hierarchical Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/non-hierarchical',
			'post_type' => 'posts',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_parent stays 0 and diagnostic meta is absent.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			0,
			(int) get_post( $result['post_id'] )->post_parent
		);
		$this->assertSame(
			'',
			get_post_meta(
				$result['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
	}

	/**
	 * Verifies that a hierarchical post whose source parent matches an
	 * already-imported destination post sets post_parent and writes the
	 * diagnostic parent meta.
	 */
	public function test_resolvable_parent_sets_post_parent_and_meta(): void {
		// ARRANGE: A destination page that was previously imported with
		// source post id 700.
		$existing_parent_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$existing_parent_id,
			Options::META_SOURCE_POST_ID,
			700
		);
		update_post_meta(
			$existing_parent_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 700 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9922,
			'title'     => 'Child Page',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/child',
			'post_type' => 'pages',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_parent matches the existing destination post and the
		// diagnostic meta stores the source parent id.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			$existing_parent_id,
			(int) get_post( $result['post_id'] )->post_parent
		);
		$this->assertSame(
			'700',
			get_post_meta(
				$result['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
	}

	/**
	 * Verifies that an unresolvable parent aborts the import with the
	 * "could not be resolved" message when the parent is not part of the
	 * current batch.
	 */
	public function test_unresolvable_parent_not_in_batch_aborts(): void {
		// ARRANGE: Hierarchical post whose source parent has no destination
		// match and is not part of any batch context.
		$this->mock_post_overrides = array( 'parent' => 8888 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9923,
			'title'     => 'Orphaned Child',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/orphaned',
			'post_type' => 'pages',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Failure with the no-match message and no post created.
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString(
			'could not be resolved on this site',
			$result['error']
		);
		$this->assertStringNotContainsString( '"', $result['error'] );

		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'        => 'page',
					'posts_per_page'   => 1,
					'suppress_filters' => false,
					'meta_key'         => Options::META_SOURCE_POST_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'       => '9923',
				)
			)
		);
	}

	/**
	 * Verifies that when the parent is part of the current bulk batch but
	 * never made it to a successful destination import, the error message
	 * uses the in-batch variant carrying the parent's title.
	 */
	public function test_unresolvable_parent_in_batch_uses_failed_in_batch_message(): void {
		// ARRANGE: Pretend the parent's pass-1 fresh data is in scope by
		// passing $batch_fresh_data directly to import_post().
		$batch_fresh_data = array(
			800 => array( 'title' => 'Pending Parent Page' ),
		);

		$this->mock_post_overrides = array( 'parent' => 800 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9924,
			'title'     => 'Child Pending On Parent',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/child-pending',
			'post_type' => 'pages',
		);

		// ACT: Import with batch context but no destination match for 800.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id,
			array( 'batch_fresh_data' => $batch_fresh_data )
		);

		// ASSERT: Failure with the in-batch message including the title.
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString(
			'failed to import earlier in this batch',
			$result['error']
		);
		$this->assertStringContainsString( 'Pending Parent Page', $result['error'] );
	}

	/**
	 * Verifies that the orphan fallback filter relaxes resolution: The post
	 * imports as top-level and records a parent_orphaned warning with
	 * reason 'not_imported' and a null title.
	 */
	public function test_orphan_fallback_not_imported_emits_warning(): void {
		// ARRANGE: Hierarchical post with unresolvable parent + fallback on.
		$this->mock_post_overrides = array( 'parent' => 9999 );

		add_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9925,
			'title'     => 'Orphan Fallback Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/orphan-fallback',
			'post_type' => 'pages',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		// ASSERT: Imported as top-level with a parent_orphaned warning.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			0,
			(int) get_post( $result['post_id'] )->post_parent
		);
		$this->assertCount( 1, $result['warnings'] );
		$this->assertSame( 'parent_orphaned', $result['warnings'][0]['type'] );
		$this->assertSame( 'not_imported', $result['warnings'][0]['reason'] );
		$this->assertSame( 9999, $result['warnings'][0]['source']['parent_id'] );
		$this->assertNull( $result['warnings'][0]['source']['parent_title'] );
	}

	/**
	 * Verifies that the orphan fallback for an in-batch parent records the
	 * 'failed_in_batch' reason with the parent's title populated.
	 */
	public function test_orphan_fallback_failed_in_batch_includes_title(): void {
		// ARRANGE: In-batch parent with no destination match + fallback on.
		$batch_fresh_data = array(
			801 => array( 'title' => 'Failed Parent' ),
		);

		$this->mock_post_overrides = array( 'parent' => 801 );

		add_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9926,
			'title'     => 'Child With Batch Parent',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/child-batch',
			'post_type' => 'pages',
		);

		// ACT: Import with batch context.
		$result = $this->import_service->import_post(
			$post_data,
			$session_id,
			array( 'batch_fresh_data' => $batch_fresh_data )
		);

		remove_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		// ASSERT: Top-level orphan with failed_in_batch warning carrying the
		// parent's title.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			0,
			(int) get_post( $result['post_id'] )->post_parent
		);
		$this->assertSame( 'parent_orphaned', $result['warnings'][0]['type'] );
		$this->assertSame( 'failed_in_batch', $result['warnings'][0]['reason'] );
		$this->assertSame( 801, $result['warnings'][0]['source']['parent_id'] );
		$this->assertSame(
			'Failed Parent',
			$result['warnings'][0]['source']['parent_title']
		);
	}

	/**
	 * Verifies that re-importing a page with the source parent unchanged
	 * leaves post_parent and the diagnostic meta in place.
	 */
	public function test_reimport_with_unchanged_parent_preserves_state(): void {
		// ARRANGE: Destination parent post.
		$parent_dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_POST_ID,
			900
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 900 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9927,
			'title'     => 'Stable Child',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/stable-child',
			'post_type' => 'pages',
		);

		// ACT: Initial import + re-import with no source changes.
		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Same post id, same parent, same diagnostic meta.
		$this->assertTrue( $second['success'] );
		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame(
			$parent_dest_id,
			(int) get_post( $second['post_id'] )->post_parent
		);
		$this->assertSame(
			'900',
			get_post_meta(
				$second['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
	}

	/**
	 * Verifies that re-importing with a changed source parent refreshes both
	 * post_parent and the diagnostic meta.
	 */
	public function test_reimport_with_changed_parent_refreshes_state(): void {
		// ARRANGE: Two destination parent posts.
		$first_parent_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$first_parent_id,
			Options::META_SOURCE_POST_ID,
			910
		);
		update_post_meta(
			$first_parent_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);
		$second_parent_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$second_parent_id,
			Options::META_SOURCE_POST_ID,
			920
		);
		update_post_meta(
			$second_parent_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 910 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9928,
			'title'     => 'Migrating Child',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/migrating',
			'post_type' => 'pages',
		);

		// ACT: Initial import then re-import with a new parent.
		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$this->mock_post_overrides = array( 'parent' => 920 );
		$second                    = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_parent and meta refreshed.
		$this->assertTrue( $second['success'] );
		$this->assertSame(
			$second_parent_id,
			(int) get_post( $second['post_id'] )->post_parent
		);
		$this->assertSame(
			'920',
			get_post_meta(
				$second['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
	}

	/**
	 * Verifies that re-importing a page that becomes top-level on the source
	 * clears the previously-stored diagnostic parent meta so the meta tracks
	 * the current source state.
	 */
	public function test_reimport_clears_parent_meta_when_source_becomes_top_level(): void {
		// ARRANGE: Destination parent + a first import that writes the meta.
		$parent_dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_POST_ID,
			950
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 950 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9933,
			'title'     => 'Now Top-Level',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/now-top-level',
			'post_type' => 'pages',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );
		$this->assertSame(
			'950',
			get_post_meta(
				$first['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			),
			'First import should write the diagnostic parent meta.'
		);

		// ARRANGE: Source post now reports parent = 0 (top-level).
		$this->mock_post_overrides = array( 'parent' => 0 );

		// ACT: Re-import.
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_parent is back to 0 and the diagnostic meta is gone.
		$this->assertTrue( $second['success'] );
		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame(
			0,
			(int) get_post( $second['post_id'] )->post_parent
		);
		$this->assertSame(
			'',
			get_post_meta(
				$second['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			),
			'Diagnostic parent meta must be cleared when the source post is now top-level.'
		);
	}

	/**
	 * Verifies that re-importing a post whose source dropped every term of a
	 * taxonomy removes the stale destination terms, while a taxonomy the source
	 * still populates is unaffected.
	 */
	public function test_reimport_clears_terms_emptied_on_the_source(): void {
		// ARRANGE: A first import that assigns a tag and a category.
		$this->mock_post_overrides = array(
			'safe_publish_terms' => array(
				'post_tag' => array(
					array(
						'id'   => 8801,
						'name' => 'Doomed',
						'slug' => 'doomed',
					),
				),
				'category' => array(
					array(
						'id'   => 8802,
						'name' => 'Kept',
						'slug' => 'kept',
					),
				),
			),
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		$post_data = array(
			'id'        => 9944,
			'title'     => 'Terms Cleared',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/terms-cleared',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );
		$this->assertSame(
			array( 'Doomed' ),
			wp_get_post_terms(
				$first['post_id'],
				'post_tag',
				array( 'fields' => 'names' )
			),
			'First import should assign the source tag.'
		);

		// ARRANGE: The source post now has no tags, keeping its category.
		$this->mock_post_overrides['safe_publish_terms']['post_tag'] = array();

		// ACT: Re-import the same post.
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: The emptied taxonomy is cleared, the populated one intact.
		$this->assertTrue( $second['success'] );
		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame(
			array(),
			wp_get_post_terms(
				$second['post_id'],
				'post_tag',
				array( 'fields' => 'ids' )
			),
			'Terms removed on the source must not survive a re-import.'
		);
		$this->assertSame(
			array( 'Kept' ),
			wp_get_post_terms(
				$second['post_id'],
				'category',
				array( 'fields' => 'names' )
			)
		);
	}

	/**
	 * Verifies that re-importing a previously-orphaned post links it to its
	 * source parent once that parent has been imported on the destination.
	 */
	public function test_reimport_links_orphan_once_parent_exists(): void {
		// ARRANGE: First import with the fallback enabled and no destination
		// match for the parent — the child is imported as an orphan.
		$this->mock_post_overrides = array( 'parent' => 940 );

		add_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9932,
			'title'     => 'Late-Bound Child',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/late-bound',
			'post_type' => 'pages',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		remove_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		$this->assertTrue( $first['success'] );
		$this->assertSame( 0, (int) get_post( $first['post_id'] )->post_parent );

		// ARRANGE: Parent is now imported on the destination.
		$parent_dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_POST_ID,
			940
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		// ACT: Re-import the same source post — strict resolution should now
		// succeed because the parent exists.
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: post_parent and diagnostic meta now point at the parent.
		$this->assertTrue( $second['success'] );
		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame(
			$parent_dest_id,
			(int) get_post( $second['post_id'] )->post_parent
		);
		$this->assertSame(
			'940',
			get_post_meta(
				$second['post_id'],
				Options::META_SOURCE_POST_PARENT_ID,
				true
			)
		);
	}

	/**
	 * Verifies that a strict re-import with an unresolvable parent aborts and
	 * leaves the destination post untouched.
	 */
	public function test_strict_reimport_with_unresolvable_parent_aborts(): void {
		// ARRANGE: Destination parent + successful first import.
		$parent_dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_POST_ID,
			930
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 930 );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9929,
			'title'     => 'Strict Reimport Child',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/strict-reimport',
			'post_type' => 'pages',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );
		$first_title = get_post( $first['post_id'] )->post_title;

		// ARRANGE: Source now reports an unresolvable parent.
		$this->mock_post_overrides = array(
			'parent' => 4242,
			'title'  => 'Should Not Apply',
		);

		// ACT: Re-import must abort and leave state untouched.
		$second = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Failure, original parent preserved, title unchanged.
		$this->assertFalse( $second['success'] );
		$post_after = get_post( $first['post_id'] );
		$this->assertSame(
			$parent_dest_id,
			(int) $post_after->post_parent,
			'Update must not retarget post_parent on a failed re-import.'
		);
		$this->assertSame( $first_title, $post_after->post_title );
	}

	/**
	 * Verifies that an author fallback and a parent orphan applied to the
	 * same import are both persisted as discrete warnings.
	 */
	public function test_author_and_parent_fallback_emit_two_warnings(): void {
		// ARRANGE: No destination user matches the source author and the
		// source parent is unresolvable. Both fallback filters on.
		$this->mock_post_overrides = array(
			'parent'              => 7777,
			'safe_publish_author' => array(
				'email'        => 'nobody@source.example',
				'login'        => 'nobody',
				'display_name' => 'Nobody',
			),
		);

		add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );
		add_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$post_data = array(
			'id'        => 9930,
			'title'     => 'Both Fallbacks Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/both-fallbacks',
			'post_type' => 'pages',
		);

		// ACT: Run the import.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );
		remove_filter( 'safe_publish_import_allow_orphans', '__return_true' );

		// ASSERT: Both warnings present.
		$this->assertTrue( $result['success'] );
		$this->assertCount( 2, $result['warnings'] );

		$types = array_column( $result['warnings'], 'type' );
		$this->assertContains( 'author_fallback_applied', $types );
		$this->assertContains( 'parent_orphaned', $types );
	}

	/**
	 * Verifies that the diagnostic source parent meta key never appears in
	 * the public REST response for a destination post.
	 */
	public function test_source_parent_meta_is_absent_from_public_rest_response(): void {
		// ARRANGE: Hierarchical import with a resolvable parent so the
		// diagnostic meta is written.
		$parent_dest_id = self::factory()->post->create(
			array( 'post_type' => 'page' )
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_POST_ID,
			950
		);
		update_post_meta(
			$parent_dest_id,
			Options::META_SOURCE_SITE_URL,
			'https://source.example.com'
		);

		$this->mock_post_overrides = array( 'parent' => 950 );

		$post_data = array(
			'id'        => 9931,
			'title'     => 'Parent Meta Visibility Test',
			'content'   => '<p>Content.</p>',
			'link'      => 'https://source.example.com/parent-rest-visibility',
			'post_type' => 'pages',
		);

		$result = $this->import_service->import_post( $post_data );
		$this->assertTrue( $result['success'] );

		// ACT: Boot a fresh REST server and fetch the destination page.
		global $wp_rest_server;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, Squiz.PHP.DisallowMultipleAssignments.Found
		$server = $wp_rest_server = new \WP_REST_Server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$response = $server->dispatch(
			new \WP_REST_Request( 'GET', '/wp/v2/pages/' . $result['post_id'] )
		);

		$data    = $response->get_data();
		$meta    = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : array();
		$encoded = (string) wp_json_encode( $data );

		// ASSERT: Key is absent from both the encoded body and the meta map.
		$this->assertStringNotContainsString(
			Options::META_SOURCE_POST_PARENT_ID,
			$encoded
		);
		$this->assertArrayNotHasKey(
			Options::META_SOURCE_POST_PARENT_ID,
			$meta
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		$wp_rest_server = null;
	}

	/**
	 * Verifies that rolling back a bulk-reimported post restores the state the
	 * update replaced.
	 *
	 * The bulk update path captures the pre-update state alongside the single
	 * update path, so rollback is non-destructive in both flows.
	 */
	public function test_bulk_reimport_rollback_restores_previous_post_fields(): void {
		// ARRANGE: Initial import seeds the post in the destination.
		register_taxonomy( 'sp_rollback_topic', array( 'post', 'page' ) );
		register_taxonomy( 'sp_rollback_empty', array( 'post', 'page' ) );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);

		$this->mock_post_overrides = array(
			'title'   => 'Original Title',
			'content' => '<p>Original content.</p>',
			'excerpt' => 'Original excerpt.',
		);

		$post_data = array(
			'id'        => 9601,
			'title'     => 'Snapshot Title',
			'content'   => '<p>Snapshot content.</p>',
			'link'      => 'https://source.example.com/rollback-restore-test',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'], 'Initial import should succeed.' );
		$post_id = (int) $first['post_id'];
		$author  = $this->factory()->user->create();
		$parent  = $this->factory()->post->create(
			array( 'post_type' => 'page' )
		);
		$term    = wp_insert_term( 'Original Topic', 'sp_rollback_topic' );

		$this->assertIsInt( $author );
		$this->assertIsInt( $parent );
		$this->assertIsArray( $term );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_author' => $author,
				'post_parent' => $parent,
				'post_type'   => 'page',
			)
		);
		wp_set_object_terms(
			$post_id,
			array( (int) $term['term_id'] ),
			'sp_rollback_topic'
		);

		$previous       = get_post( $post_id );
		$previous_terms = array( (int) $term['term_id'] );
		$this->assertNotNull( $previous );

		// ARRANGE: Re-importing with new values exercises the bulk update path.
		$this->mock_post_overrides = array(
			'title'              => 'Updated Title',
			'content'            => '<p>Updated content.</p>',
			'excerpt'            => 'Updated excerpt.',
			'safe_publish_terms' => array(
				'sp_rollback_topic' => array(
					array(
						'id'   => 9602,
						'name' => 'Updated Topic',
						'slug' => 'updated-topic',
					),
				),
				'sp_rollback_empty' => array(
					array(
						'id'   => 9603,
						'name' => 'New Topic',
						'slug' => 'new-topic',
					),
				),
			),
		);

		// ACT: Re-import the same source post.
		$second = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $second['success'], 'Re-import should succeed.' );
		$this->assertTrue(
			$second['existing'],
			'Re-import should flag the post as existing.'
		);
		$updated = get_post( $post_id );
		$this->assertNotNull( $updated );
		$this->assertSame( 'Updated Title', $updated->post_title );
		$this->assertSame( 'post', $updated->post_type );
		$this->assertSame( 0, (int) $updated->post_parent );
		$this->assertNotSame( $author, (int) $updated->post_author );
		$this->assertNotSame(
			$previous_terms,
			wp_get_object_terms(
				$post_id,
				'sp_rollback_topic',
				array( 'fields' => 'ids' )
			)
		);

		// ACT: Roll back the most recent item logged for this post.
		$item             = $this->repository->get_item_for_post( $post_id );
		$rollback_service = new Session_Rollback_Service( $this->repository );
		$result           = $rollback_service->rollback_item( (int) $item['id'] );

		// ASSERT: Rollback restored the post instead of deleting it.
		$this->assertIsArray( $result );
		$this->assertSame( 'restored', $result['action'] );
		$restored = get_post( $post_id );
		$this->assertNotNull( $restored );

		// ASSERT: Post fields match the pre-update state.
		$this->assertSame( $previous->post_title, $restored->post_title );
		$this->assertSame( $previous->post_content, $restored->post_content );
		$this->assertSame( $previous->post_excerpt, $restored->post_excerpt );
		$this->assertSame( $author, (int) $restored->post_author );
		$this->assertSame( $parent, (int) $restored->post_parent );
		$this->assertSame( 'page', $restored->post_type );
		$this->assertSame(
			$previous_terms,
			wp_get_object_terms(
				$post_id,
				'sp_rollback_topic',
				array( 'fields' => 'ids' )
			)
		);
		$this->assertSame(
			array(),
			wp_get_object_terms(
				$post_id,
				'sp_rollback_empty',
				array( 'fields' => 'ids' )
			)
		);
	}

	/**
	 * Verifies that import_post() bails with a concurrent-import error when
	 * the post's lock is already held by another request, and that no
	 * destination post is created.
	 */
	public function test_import_post_blocks_when_lock_already_held(): void {
		// ARRANGE: Hold the post's lock as another request mid-flight would.
		$source_id = 9100;
		$this->hold_post_lock( $source_id );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		$post_data = array(
			'id'        => $source_id,
			'title'     => 'Locked Post',
			'link'      => 'https://source.example.com/locked-post',
			'post_type' => 'posts',
		);

		// ACT: Attempt to import while the lock is held.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import is rejected with the concurrent-import message and
		// no destination post is created.
		$this->assertFalse(
			$result['success'],
			'Import should be rejected when the lock is held.'
		);
		$this->assertSame(
			'Another import or rollback of this post is in progress. Try again in a moment.',
			$result['error']
		);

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
					'meta_value'       => (string) $source_id,
				)
			),
			'No post should be created when the lock blocks the import.'
		);

		// ASSERT: The holder's lock stays in place.
		$this->assertIsArray( $this->post_lock_row( $source_id ) );
	}

	/**
	 * Verifies that an import interrupted by an exception releases the post's
	 * lock, so a retry is not refused as concurrent.
	 */
	public function test_import_post_releases_the_lock_when_it_throws(): void {
		// ARRANGE: An import whose source fetch throws.
		$post_data = array(
			'id'        => 9103,
			'title'     => 'Throwing Import',
			'link'      => 'https://source.example.com/throwing-import',
			'post_type' => 'posts',
		);
		$throw     = static function (
			false|array|WP_Error $preempt,
			array $_args,
			string $url
		): false|array|WP_Error {
			if ( str_contains( $url, '/wp/v2/posts/' ) ) {
				throw new \RuntimeException( 'Fetch failure.' );
			}

			return $preempt;
		};
		add_filter( 'pre_http_request', $throw, 0, 3 );

		try {
			$failed = $this->import_service->import_post( $post_data );
		} finally {
			remove_filter( 'pre_http_request', $throw, 0 );
		}

		$this->assertFalse( $failed['success'] );
		$this->assertSame( 'Fetch failure.', $failed['error'] );

		// ACT: Retry the import.
		$result = $this->import_service->import_post( $post_data );

		// ASSERT: The retry ran instead of being refused as concurrent.
		$this->assertTrue( $result['success'] );
	}

	/**
	 * Verifies that a save_post listener throwing an Error fails a new
	 * import, deletes the created draft, and records the failure in the
	 * import history.
	 */
	public function test_import_post_deletes_new_post_when_hook_throws_error(): void {
		// ARRANGE: A destination hook that throws an Error on save.
		$source_id = 9104;
		$throw     = static function (): void {
			throw new \Error( 'Hook failure.' );
		};
		add_action( 'save_post', $throw );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		// ACT: Import a new post.
		try {
			$result = $this->import_service->import_post(
				array(
					'id'        => $source_id,
					'title'     => 'Throwing Hook Post',
					'link'      => 'https://source.example.com/throwing-hook',
					'post_type' => 'posts',
				),
				$session_id
			);
		} finally {
			remove_action( 'save_post', $throw );
		}

		// ASSERT: The import fails with the hook's message.
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Hook failure.', $result['error'] );

		// ASSERT: No draft is left behind.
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
					'meta_value'       => (string) $source_id,
				)
			)
		);

		// ASSERT: The history records the failure.
		$items = $this->repository->get_session_items( $session_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'error', $items[0]['status'] );
		$this->assertSame( $source_id, (int) $items[0]['source_post_id'] );
	}

	/**
	 * Verifies that a save_post listener throwing an Error fails an update
	 * import and undoes the update, keeping the previous content.
	 */
	public function test_import_post_undoes_update_when_hook_throws_error(): void {
		// ARRANGE: An imported post, then a source change to re-import.
		$source_id = 9105;
		$post_data = array(
			'id'        => $source_id,
			'title'     => 'Original Title',
			'link'      => 'https://source.example.com/throwing-update',
			'post_type' => 'posts',
		);

		$this->mock_post_overrides = array(
			'title'   => 'Original Title',
			'content' => '<p>Original content.</p>',
		);

		$first = $this->import_service->import_post( $post_data );
		$this->assertTrue( $first['success'] );
		$post_id = (int) $first['post_id'];

		$this->mock_post_overrides = array(
			'title'   => 'Changed Title',
			'content' => '<p>Changed content.</p>',
		);

		$throw = static function (): void {
			throw new \Error( 'Hook failure.' );
		};
		add_action( 'save_post', $throw );

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		// ACT: Re-import with the throwing hook in place.
		try {
			$result = $this->import_service->import_post(
				$post_data,
				$session_id
			);
		} finally {
			remove_action( 'save_post', $throw );
		}

		// ASSERT: The import fails and the previous content is kept.
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Hook failure.', $result['error'] );

		$post = get_post( $post_id );
		$this->assertNotNull( $post );
		$this->assertSame( 'Original Title', $post->post_title );
		$this->assertStringNotContainsString(
			'Changed content.',
			$post->post_content
		);

		// ASSERT: The history records the failure.
		$items = $this->repository->get_session_items( $session_id );
		$this->assertCount( 1, $items );
		$this->assertSame( 'error', $items[0]['status'] );
	}

	/**
	 * Verifies that persist_new_post() detects a sibling created concurrently
	 * with the same source post ID, force-deletes its own insert, and returns
	 * a duplicate_import error so subsequent find_imported_post() lookups stay
	 * deterministic.
	 *
	 * Calls persist_new_post() directly to exercise the safety net for an
	 * import that outlives the post lock's TTL.
	 */
	public function test_persist_new_post_discards_concurrent_duplicate(): void {
		// ARRANGE: A sibling post already exists for this source post ID and
		// identity, standing in for the winner of a concurrent race.
		$source_id = 9101;
		$winner_id = self::factory()->post->create(
			array(
				'post_title'  => 'Concurrent winner',
				'post_status' => 'draft',
				'meta_input'  => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source.example.com',
				),
			)
		);

		// ACT: Persist a new post for the same source post ID. The new insert
		// gets a higher post ID than the winner, so the verification routes
		// it to cleanup.
		$result = $this->import_service->persist_new_post(
			array(
				'post_title'   => 'Concurrent loser',
				'post_content' => '',
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'meta_input'   => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source.example.com',
					Options::META_SOURCE_LINK     => 'https://source.example.com/loser',
					Options::META_IMPORTED_FROM   => Options::META_IMPORTED_FROM_VALUE,
				),
			),
			0,
			array(),
			array(),
			array(),
			0
		);

		// ASSERT: persist_new_post returns the duplicate_import WP_Error and
		// surfaces the winner's ID in the error data.
		$this->assertWPError(
			$result,
			'Expected a WP_Error when a lower-ID sibling already exists.'
		);
		$this->assertSame( 'duplicate_import', $result->get_error_code() );

		$error_data = $result->get_error_data();
		$this->assertIsArray( $error_data );
		$this->assertSame( $winner_id, (int) $error_data['winning_post_id'] );

		// ASSERT: Winner survives and is the sole post for this source ID.
		$this->assertNotNull(
			get_post( $winner_id ),
			'Winner post should not be affected.'
		);

		$siblings = get_posts(
			array(
				'meta_key'         => Options::META_SOURCE_POST_ID,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'       => (string) $source_id,
				'post_type'        => 'any',
				'post_status'      => 'any',
				'posts_per_page'   => 2,
				'suppress_filters' => false,
			)
		);
		$this->assertCount(
			1,
			$siblings,
			'Loser must be force-deleted, leaving only the winner.'
		);
		$this->assertSame( $winner_id, $siblings[0]->ID );
	}

	/**
	 * Verifies that discarding a concurrent duplicate leaves its featured image
	 * alone, since the sideload returns an existing attachment whenever the
	 * file was already imported.
	 */
	public function test_persist_new_post_keeps_featured_image_of_discarded_duplicate(): void {
		// ARRANGE: A winner for this source post ID, and a featured image the
		// losing run did not create.
		$source_id = 9401;
		$winner_id = self::factory()->post->create(
			array(
				'post_title'  => 'Concurrent winner',
				'post_status' => 'draft',
				'meta_input'  => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source.example.com',
				),
			)
		);

		$featured_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'shared-featured.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);
		set_post_thumbnail( $winner_id, $featured_id );

		// ACT: Persist a losing duplicate holding that featured image.
		$result = $this->import_service->persist_new_post(
			array(
				'post_title'   => 'Concurrent loser',
				'post_content' => '',
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'meta_input'   => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source.example.com',
					Options::META_SOURCE_LINK     => 'https://source.example.com/loser',
					Options::META_IMPORTED_FROM   => Options::META_IMPORTED_FROM_VALUE,
				),
			),
			$featured_id,
			array(),
			array(),
			array(),
			0
		);

		// ASSERT: The duplicate was discarded without taking the shared
		// attachment or the winner's thumbnail with it.
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_import', $result->get_error_code() );
		$this->assertNotNull(
			get_post( $featured_id ),
			'A featured image the losing run did not create must survive.'
		);
		$this->assertSame(
			$featured_id,
			get_post_thumbnail_id( $winner_id ),
			"The winner's featured image must be intact."
		);
	}

	/**
	 * Verifies that the concurrent-duplicate check still discards the loser
	 * when both siblings carry an empty source site identity, so scoping the
	 * lookup by value doesn't disable the safety net.
	 */
	public function test_persist_new_post_discards_duplicate_with_empty_identity(): void {
		// ARRANGE: A winner holding this source post ID and an empty identity.
		$source_id = 9301;
		$winner_id = self::factory()->post->create(
			array(
				'post_title'  => 'Empty identity winner',
				'post_status' => 'draft',
				'meta_input'  => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => '',
				),
			)
		);

		// ACT: Persist a sibling for the same source post ID, also without an
		// identity.
		$result = $this->import_service->persist_new_post(
			array(
				'post_title'   => 'Empty identity loser',
				'post_content' => '',
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'meta_input'   => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => '',
					Options::META_IMPORTED_FROM   => Options::META_IMPORTED_FROM_VALUE,
				),
			),
			0,
			array(),
			array(),
			array(),
			0
		);

		// ASSERT: The loser is discarded in favor of the winner.
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_import', $result->get_error_code() );
		$this->assertSame(
			array( $winner_id ),
			$this->posts_for_source_id( $source_id )
		);
	}

	/**
	 * Verifies that persist_new_post() scopes its concurrent-duplicate check by
	 * source site URL, so a post sharing a source post ID with a prior import
	 * from a different source survives instead of being discarded.
	 */
	public function test_persist_new_post_keeps_cross_source_same_id_post(): void {
		// ARRANGE: A post from source A already holds this source post ID.
		$source_id     = 9201;
		$source_a_post = self::factory()->post->create(
			array(
				'post_title'  => 'Source A post',
				'post_status' => 'draft',
				'meta_input'  => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source-a.example.com',
				),
			)
		);

		// ACT: Persist a new post for the same source post ID, but from
		// source B.
		$result = $this->import_service->persist_new_post(
			array(
				'post_title'   => 'Source B post',
				'post_content' => '',
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'meta_input'   => array(
					Options::META_SOURCE_POST_ID  => $source_id,
					Options::META_SOURCE_SITE_URL => 'https://source-b.example.com',
					Options::META_SOURCE_LINK     => 'https://source-b.example.com/post',
					Options::META_IMPORTED_FROM   => Options::META_IMPORTED_FROM_VALUE,
				),
			),
			0,
			array(),
			array(),
			array(),
			0
		);

		// ASSERT: The source-B post is inserted, not discarded as a duplicate.
		$this->assertIsInt(
			$result,
			'Cross-source same-ID import must not be treated as a duplicate.'
		);
		$this->assertNotSame( $source_a_post, $result );

		// ASSERT: Source A and source B posts coexist for this source ID.
		$siblings = get_posts(
			array(
				'meta_key'         => Options::META_SOURCE_POST_ID,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'       => (string) $source_id,
				'post_type'        => 'any',
				'post_status'      => 'any',
				'posts_per_page'   => 3,
				'suppress_filters' => false,
			)
		);
		$this->assertCount( 2, $siblings );
	}

	/**
	 * Verifies that importing an untitled source post stores an empty
	 * post_title. The listing posts the "(no title)" placeholder, which clears
	 * the required-title gate, but the authoritative fresh fetch restores the
	 * real empty title before persistence, so the placeholder never lands in
	 * stored data.
	 */
	public function test_import_preserves_empty_title(): void {
		// ARRANGE: Fresh source payload has an empty title; the frontend posts
		// the "(no title)" placeholder the listing substitutes for display.
		$this->mock_post_overrides = array(
			'title'   => '',
			'content' => '<p>Body.</p>',
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		$post_data = array(
			'id'        => 9500,
			'title'     => '(no title)',
			'link'      => 'https://source.example.com/untitled',
			'post_type' => 'posts',
		);

		// ACT: Import the untitled post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Import succeeds and the stored title is empty, not the
		// "(no title)" placeholder.
		$this->assertTrue( $result['success'], 'Import should succeed.' );
		$post = get_post( $result['post_id'] );
		$this->assertNotNull( $post );
		$this->assertSame( '', $post->post_title );
	}

	/**
	 * Verifies that backslashes survive the write on both the create and the
	 * update path, and that a re-import does not strip them progressively.
	 *
	 * Covers the block attribute case too: Core escapes a quote or a non-ASCII
	 * character in an attribute as \uXXXX, so an unslashed write turns the
	 * value into literal "u0022" text without breaking the JSON.
	 */
	public function test_backslashes_survive_the_write(): void {
		// ARRANGE: A source post whose title, excerpt, content, meta, and one
		// block attribute all carry backslashes.
		$title    = 'Windows path A\B';
		$excerpt  = 'Backslash sample: C:\builds\out.';
		$content  = '<!-- wp:paragraph '
			. '{"metadata":{"name":"Caf\u00e9 \u0022notes\u0022"}} -->' . "\n"
			. '<p>namespace App\Models; $re = "\d+";</p>' . "\n"
			. '<!-- /wp:paragraph -->';
		$meta     = array( 'custom_field' => 'C:\builds\out' );
		$expected = array( $title, $excerpt, $content );

		$this->mock_post_overrides = array(
			'title'   => $title,
			'excerpt' => $excerpt,
			'content' => $content,
			'meta'    => $meta,
		);

		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);

		$post_data = array(
			'id'        => 9600,
			'title'     => $title,
			'link'      => 'https://source.example.com/backslashes',
			'post_type' => 'posts',
			'meta'      => $meta,
		);

		// ACT: Import the post, creating it.
		$created = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: Every field is stored byte for byte.
		$this->assertTrue( $created['success'], 'Create import should succeed.' );
		$post_id = $created['post_id'];
		$this->assertSame( $expected, $this->stored_fields( $post_id ) );
		$this->assertSame(
			$meta['custom_field'],
			get_post_meta( $post_id, 'custom_field', true )
		);

		// ASSERT: The block attribute decodes to its real value.
		$blocks = parse_blocks( (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame(
			'Café "notes"',
			$blocks[0]['attrs']['metadata']['name']
		);

		// ACT: Re-import the identical payload, hitting the update path.
		$updated = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: The update succeeds and nothing was stripped a second time.
		$this->assertTrue( $updated['success'], 'Update import should succeed.' );
		$this->assertSame( $post_id, $updated['post_id'] );
		$this->assertSame( $expected, $this->stored_fields( $post_id ) );
		$this->assertSame(
			$meta['custom_field'],
			get_post_meta( $post_id, 'custom_field', true )
		);
	}

	/**
	 * Retrieves fields asserted from every item in a test session.
	 *
	 * @param int $session_id Session ID.
	 * @return list<array{source_post_id: ?string, status: string, warnings: ?string}> Item rows.
	 */
	private function get_session_items_for_test( int $session_id ): array {
		global $wpdb;

		$table = Import_Items_Table::table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source_post_id, status, warnings FROM `{$table}`"
					. ' WHERE session_id = %d ORDER BY id ASC',
				$session_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Reads the stored title, excerpt, and content of a post.
	 *
	 * @param int $post_id Destination post ID.
	 * @return list<string> Title, excerpt, and content, in that order.
	 */
	private function stored_fields( int $post_id ): array {
		$post = get_post( $post_id );
		$this->assertNotNull( $post );

		return array(
			$post->post_title,
			$post->post_excerpt,
			$post->post_content,
		);
	}

	/**
	 * Verifies that a reserved key in the source payload is skipped, reported,
	 * and leaves the destination's own state intact on the update path.
	 *
	 * @dataProvider session_type_provider
	 *
	 * @param string $session_type Import session type under test.
	 */
	public function test_import_skips_reserved_meta_and_warns(
		string $session_type
	): void {
		// ARRANGE: Import a post with a featured image once, so the update has
		// a destination post holding its own identity meta and a mapped
		// featured image.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			$session_type
		);

		$post_data = array(
			'id'        => 9500,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/reserved-meta',
			'post_type' => 'posts',
		);

		$this->mock_post_overrides = array( 'featured_media' => 100 );

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$post_id       = (int) $first['post_id'];
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		$this->assertGreaterThan(
			0,
			$attachment_id,
			'The first import should map a featured image.'
		);

		// ARRANGE: The source now sends values for the destination's tracking
		// key and for the featured image pointer, beside a migratable field.
		$this->mock_post_overrides = array(
			'featured_media' => 100,
			'meta'           => array(
				'safe_publish_source_post_id' => 4321,
				'_thumbnail_id'               => 999999,
				'sp_custom_field'             => 'imported',
			),
		);

		// ACT: Re-import through the shared single/bulk import service path.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: The update lands on the same post, the migratable field is
		// written, and the destination keeps its identity meta and the featured
		// image the import mapped.
		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['existing'] );
		$this->assertSame(
			'imported',
			get_post_meta( $post_id, 'sp_custom_field', true )
		);
		$this->assertSame(
			9500,
			(int) get_post_meta( $post_id, Options::META_SOURCE_POST_ID, true )
		);
		$this->assertSame(
			$attachment_id,
			(int) get_post_thumbnail_id( $post_id )
		);

		// ASSERT: The skip is reported on the result and the history row.
		$this->assertSame(
			array(
				array(
					'type' => 'reserved_meta_skipped',
					'keys' => array(
						'safe_publish_source_post_id',
						'_thumbnail_id',
					),
				),
			),
			$result['warnings']
		);

		$items = $this->get_session_items_for_test( $session_id );
		$this->assertCount( 2, $items );
		$this->assertSame(
			$result['warnings'],
			json_decode( (string) $items[1]['warnings'], true )
		);
	}

	/**
	 * Verifies that a new import records its own identity meta even when the
	 * source payload sends values for the plugin's tracking keys, which the
	 * new-post path writes before the custom meta.
	 */
	public function test_new_import_skips_reserved_meta_and_warns(): void {
		// ARRANGE: A source payload naming the plugin's identity keys.
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);
		$this->mock_post_overrides = array(
			'meta' => array(
				'safe_publish_source_post_id'  => 4321,
				'safe_publish_source_site_url' => 'https://other.example.com',
				'sp_custom_field'              => 'imported',
			),
		);

		// ACT: Import a source post the destination does not hold yet.
		$result = $this->import_service->import_post(
			array(
				'id'        => 9501,
				'title'     => 'New title',
				'link'      => 'https://source.example.com/new-reserved-meta',
				'post_type' => 'posts',
			),
			$session_id
		);

		// ASSERT: The post carries its own identity meta, the migratable field
		// lands, and the skip is reported.
		$this->assertTrue( $result['success'] );
		$this->assertFalse( $result['existing'] );
		$post_id = (int) $result['post_id'];
		$this->assertSame(
			'imported',
			get_post_meta( $post_id, 'sp_custom_field', true )
		);
		$this->assertSame(
			9501,
			(int) get_post_meta( $post_id, Options::META_SOURCE_POST_ID, true )
		);
		$this->assertSame(
			Options::get_connected_site_url_with_path(),
			get_post_meta( $post_id, Options::META_SOURCE_SITE_URL, true )
		);
		$this->assertSame(
			array(
				array(
					'type' => 'reserved_meta_skipped',
					'keys' => array(
						'safe_publish_source_post_id',
						'safe_publish_source_site_url',
					),
				),
			),
			$result['warnings']
		);
	}

	/**
	 * Verifies that a re-import refuses the forms of the identity key the write
	 * stores, or lookups read, as that key, and reports each one.
	 */
	public function test_import_refuses_reserved_meta_key_variants(): void {
		// ARRANGE: Import a post once, so the update has a destination post
		// holding its own identity meta.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$post_data  = array(
			'id'        => 9502,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/reserved-meta-variants',
			'post_type' => 'posts',
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		// ARRANGE: The source now sends the identity key uppercased, slashed,
		// and accented.
		$variants                  = array(
			strtoupper( Options::META_SOURCE_POST_ID ),
			'\\' . Options::META_SOURCE_POST_ID,
			"\u{15B}" . substr( Options::META_SOURCE_POST_ID, 1 ),
		);
		$this->mock_post_overrides = array(
			'meta' => array_fill_keys( $variants, 4321 ),
		);

		// ACT: Re-import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		// ASSERT: The update lands on the same post, which keeps its identity
		// meta, and the skip names every variant.
		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['existing'] );
		$this->assertSame(
			9502,
			(int) get_post_meta(
				(int) $first['post_id'],
				Options::META_SOURCE_POST_ID,
				true
			)
		);
		$this->assertSame(
			array(
				array(
					'type' => 'reserved_meta_skipped',
					'keys' => $variants,
				),
			),
			$result['warnings']
		);
	}

	/**
	 * Provides reserved meta payloads, some keys holding only an empty value,
	 * with the warnings an import of each reports.
	 *
	 * @return array<string, array{array<string, mixed>, list<array>}> Payload
	 *                                                                  cases.
	 */
	public function empty_reserved_meta_provider(): array {
		$empty_values = array(
			'_thumbnail_id' => 0,
			'_edit_lock'    => '',
			'_wp_old_slug'  => array(),
			'_pingme'       => false,
			'_encloseme'    => null,
		);

		return array(
			'only empty values'        => array( $empty_values, array() ),
			'one key with a value'     => array(
				$empty_values + array( '_edit_last' => 7 ),
				array(
					array(
						'type' => 'reserved_meta_skipped',
						'keys' => array( '_edit_last' ),
					),
				),
			),
			'a zero string is a value' => array(
				array( '_edit_lock' => '0' ),
				array(
					array(
						'type' => 'reserved_meta_skipped',
						'keys' => array( '_edit_lock' ),
					),
				),
			),
		);
	}

	/**
	 * Verifies that a reserved key holding only an empty value, as REST sends
	 * for a registered key the post stores nothing for, is skipped without a
	 * warning, while one holding a value is still reported.
	 *
	 * @dataProvider empty_reserved_meta_provider
	 *
	 * @param array<string, mixed> $meta     Reserved keys the source sends.
	 * @param list<array>          $warnings Warnings the import reports.
	 */
	public function test_import_reports_only_reserved_meta_with_a_value(
		array $meta,
		array $warnings
	): void {
		// ARRANGE: A source payload sending the reserved keys beside a
		// migratable field.
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'bulk'
		);
		$this->mock_post_overrides = array(
			'meta' => $meta + array( 'sp_custom_field' => 'imported' ),
		);

		// ACT: Import a source post the destination does not hold yet.
		$result = $this->import_service->import_post(
			array(
				'id'        => 9503,
				'title'     => 'New title',
				'link'      => 'https://source.example.com/empty-reserved-meta',
				'post_type' => 'posts',
			),
			$session_id
		);

		// ASSERT: The post imports with its migratable field, and only the
		// reserved key holding a value is reported.
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			'imported',
			get_post_meta( (int) $result['post_id'], 'sp_custom_field', true )
		);
		$this->assertSame( $warnings, $result['warnings'] );
	}

	/**
	 * Verifies that undoing a failed update keeps the identity meta and the
	 * featured image when the payload sent uppercase forms of their keys.
	 */
	public function test_failed_update_undo_keeps_reserved_meta(): void {
		// ARRANGE: Import a post with a featured image once, so the update has
		// a destination post holding its identity meta and a mapped featured
		// image.
		$session_id = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$post_data  = array(
			'id'        => 9503,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/reserved-meta-undo',
			'post_type' => 'posts',
		);

		$this->mock_post_overrides = array( 'featured_media' => 100 );

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$post_id       = (int) $first['post_id'];
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		$this->assertGreaterThan(
			0,
			$attachment_id,
			'The first import should map a featured image.'
		);

		// ARRANGE: The source now sends the identity key and the featured image
		// pointer uppercased, beside a field whose write fails, so the update
		// is undone.
		$this->mock_post_overrides = array(
			'featured_media' => 100,
			'meta'           => array(
				strtoupper( Options::META_SOURCE_POST_ID ) => 4321,
				'_THUMBNAIL_ID'                            => 999999,
				'sp_blocked_field'                         => 'imported',
			),
		);

		$block_meta = static function ( $check, $object_id, $meta_key ) {
			unset( $object_id );
			return 'sp_blocked_field' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block_meta, 10, 3 );

		// ACT: Re-import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter( 'update_post_metadata', $block_meta, 10 );

		// ASSERT: The blocked field failed the update, and the undo kept the
		// identity meta and the featured image the first import mapped.
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			'Failed to update post meta key(s): sp_blocked_field.',
			$result['error']
		);
		$this->assertSame(
			9503,
			(int) get_post_meta( $post_id, Options::META_SOURCE_POST_ID, true )
		);
		$this->assertSame(
			$attachment_id,
			(int) get_post_thumbnail_id( $post_id )
		);
	}

	/**
	 * Verifies that undoing a failed update restores a custom field the source
	 * sends under a key with a backslash, rather than deleting it.
	 */
	public function test_failed_update_undo_restores_slashed_key_meta(): void {
		// ARRANGE: Import a post once with a field the source sends under a key
		// with a backslash, which the write stores without it.
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$post_data                 = array(
			'id'        => 9520,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/slashed-meta-undo',
			'post_type' => 'posts',
		);
		$this->mock_post_overrides = array(
			'meta' => array( 'sp\\color' => 'blue' ),
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$post_id = (int) $first['post_id'];

		// ARRANGE: The source now changes the field and adds one whose write
		// fails, so the update is undone.
		$this->mock_post_overrides = array(
			'meta' => array(
				'sp\\color'        => 'green',
				'sp_blocked_field' => 'imported',
			),
		);

		$block_meta = static function ( $check, $object_id, $meta_key ) {
			unset( $object_id );
			return 'sp_blocked_field' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block_meta, 10, 3 );

		// ACT: Re-import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		remove_filter( 'update_post_metadata', $block_meta, 10 );

		// ASSERT: The blocked field failed the update, and the undo restored
		// the field's previous value.
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			'Failed to update post meta key(s): sp_blocked_field.',
			$result['error']
		);
		$this->assertSame( 'blue', get_post_meta( $post_id, 'spcolor', true ) );
	}

	/**
	 * Verifies that a meta value its sanitizer rejects fails a new import and
	 * leaves no post behind, rather than ending the request.
	 */
	public function test_import_reports_a_rejected_meta_value(): void {
		// ARRANGE: A sanitizer that accepts strings only, and a source payload
		// sending an array for its key.
		$this->register_string_sanitizer( 'sp_tags' );
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$this->mock_post_overrides = array(
			'meta' => array( 'sp_tags' => array( 'a', 'b' ) ),
		);

		// ACT: Import a source post the destination does not hold yet.
		$result = $this->import_service->import_post(
			array(
				'id'        => 9521,
				'title'     => 'New title',
				'link'      => 'https://source.example.com/rejected-meta',
				'post_type' => 'posts',
			),
			$session_id
		);

		unregister_post_meta( 'post', 'sp_tags' );

		// ASSERT: The import reports the key and keeps no draft of the post.
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			'Failed to update post meta key(s): sp_tags.',
			$result['error']
		);
		$this->assertSame( array(), $this->posts_for_source_id( 9521 ) );
	}

	/**
	 * Verifies that a meta value its sanitizer rejects fails an update and
	 * undoes it, rather than keeping what the update wrote before the error.
	 */
	public function test_failed_update_undoes_a_rejected_meta_value(): void {
		// ARRANGE: Import a post once with a migratable field.
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$post_data                 = array(
			'id'        => 9522,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/rejected-meta-undo',
			'post_type' => 'posts',
		);
		$this->mock_post_overrides = array(
			'content' => '<p>Version A.</p>',
			'meta'    => array( 'sp_label' => 'one' ),
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$post_id = (int) $first['post_id'];
		$content = get_post_field( 'post_content', $post_id );

		// ARRANGE: The source now changes the content and the field, and sends
		// an array for a key whose sanitizer accepts strings only.
		$this->register_string_sanitizer( 'sp_tags' );
		$this->mock_post_overrides = array(
			'content' => '<p>Version B.</p>',
			'meta'    => array(
				'sp_label' => 'two',
				'sp_tags'  => array( 'a', 'b' ),
			),
		);

		// ACT: Re-import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		unregister_post_meta( 'post', 'sp_tags' );

		// ASSERT: The rejected key failed the update, and the undo restored the
		// content and the field.
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			'Failed to update post meta key(s): sp_tags.',
			$result['error']
		);
		$this->assertStringContainsString( 'Version A.', $content );
		$this->assertSame(
			$content,
			get_post_field( 'post_content', $post_id )
		);
		$this->assertSame( 'one', get_post_meta( $post_id, 'sp_label', true ) );
	}

	/**
	 * Verifies that undoing a failed update leaves a refused key's row as it
	 * was, so a stored value its sanitizer rejects cannot end the request.
	 */
	public function test_failed_update_undo_leaves_a_refused_key_alone(): void {
		// ARRANGE: Import a post whose field holds an array, before a sanitizer
		// that accepts strings only exists for it.
		$session_id                = $this->repository->create_session(
			'https://source.example.com',
			'single'
		);
		$post_data                 = array(
			'id'        => 9523,
			'title'     => 'Queued title',
			'link'      => 'https://source.example.com/refused-meta-undo',
			'post_type' => 'posts',
		);
		$this->mock_post_overrides = array(
			'content' => '<p>Version A.</p>',
			'meta'    => array(
				'sp_tags'  => array( 'a', 'b' ),
				'sp_label' => 'one',
			),
		);

		$first = $this->import_service->import_post( $post_data, $session_id );
		$this->assertTrue( $first['success'] );

		$post_id = (int) $first['post_id'];
		$content = get_post_field( 'post_content', $post_id );

		// ARRANGE: The sanitizer is registered, and the source changes the
		// content and both fields, still sending an array for the first.
		$this->register_string_sanitizer( 'sp_tags' );
		$this->mock_post_overrides = array(
			'content' => '<p>Version B.</p>',
			'meta'    => array(
				'sp_tags'  => array( 'a', 'b', 'c' ),
				'sp_label' => 'two',
			),
		);

		// ACT: Re-import the post.
		$result = $this->import_service->import_post( $post_data, $session_id );

		unregister_post_meta( 'post', 'sp_tags' );

		// ASSERT: Only the refused key failed the update, and the undo restored
		// the rest without writing that key back.
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			'Failed to update post meta key(s): sp_tags.',
			$result['error']
		);
		$this->assertStringContainsString( 'Version A.', $content );
		$this->assertSame(
			$content,
			get_post_field( 'post_content', $post_id )
		);
		$this->assertSame( 'one', get_post_meta( $post_id, 'sp_label', true ) );
		$this->assertSame(
			array( 'a', 'b' ),
			get_post_meta( $post_id, 'sp_tags', true )
		);
	}
}
