<?php
/**
 * Integration tests for static media-block attachment-ID remapping
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Tests\Integration;

use Safe_Publish\Admin\Content_Processor;
use Safe_Publish\API\HTTP_Client;
use Safe_Publish\Content\Content_Media_Processor;
use Safe_Publish\Content\Shortcode_ID_Rewriter;
use Safe_Publish\Media\Media_Importer;
use WP_Error;
use WP_HTML_Tag_Processor;

/**
 * Exercises the core/cover, core/file, core/media-text, core/video, and
 * core/audio handlers via the public process_content() entry point, asserting
 * that each block's sideloaded media URL and attachment-ID attr point at the
 * destination attachment, as does any wp-image class.
 * An ID that is absent or zero at the source is kept, and
 * third-party and failed imports leave the ID untouched.
 */
class Content_Processor_Static_Media_Id_Remap_Test extends Integration_Test_Case {

	use Mock_Media_HTTP_Trait;

	private const SOURCE      = 'https://source.example.com';
	private const THIRD_PARTY = 'https://cdn.example.org';
	private const MP4_FIXTURE = '/fixtures/media/test-tiny.mp4';

	/**
	 * System under test.
	 *
	 * @var Content_Processor
	 */
	private Content_Processor $processor;

	/**
	 * Media importer, reused to resolve destination attachment IDs from URLs.
	 *
	 * @var Media_Importer
	 */
	private Media_Importer $media_importer;

	/**
	 * Builds a Content_Processor with real dependencies and wires the fixture
	 * HTTP mocks that stand in for live media downloads.
	 */
	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->media_importer = new Media_Importer( new HTTP_Client() );
		$this->processor      = new Content_Processor(
			$this->media_importer,
			new Content_Media_Processor( $this->media_importer ),
			new Shortcode_ID_Rewriter()
		);

		add_filter( 'pre_http_request', array( $this, 'serve_source_fixture' ), 10, 3 );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'fix_empty_temp_files' ), 10, 1 );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'fill_empty_mp4_temp' ), 10, 1 );
	}

	/**
	 * Removes the HTTP mocks.
	 */
	#[\Override]
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'serve_source_fixture' ), 10 );
		remove_filter( 'wp_handle_sideload_prefilter', array( $this, 'fix_empty_temp_files' ), 10 );
		remove_filter( 'wp_handle_sideload_prefilter', array( $this, 'fill_empty_mp4_temp' ), 10 );
		parent::tearDown();
	}

	/**
	 * Serves fixture bytes for source-site image and mp4 URLs; other URLs fall
	 * through so downloads of them fail rather than hit the network.
	 *
	 * @param false|array|WP_Error $preempt Preemptive return value.
	 * @param array                $args    HTTP arguments (unused).
	 * @param string               $url     Request URL.
	 * @return false|array|WP_Error
	 */
	public function serve_source_fixture(
		false|array|WP_Error $preempt,
		array $args,
		string $url
	): false|array|WP_Error {
		unset( $args );

		if ( false !== $preempt || ! str_contains( $url, 'source.example.com' ) ) {
			return $preempt;
		}

		$extension = strtolower(
			pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION )
		);

		$images = array(
			'jpg' => 'image/jpeg',
			'png' => 'image/png',
			'gif' => 'image/gif',
		);

		if ( isset( $images[ $extension ] ) ) {
			return $this->get_fixture_response( 'test-1x1.' . $extension, $images[ $extension ] );
		}

		if ( 'mp4' === $extension ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$bytes = (string) file_get_contents( dirname( __DIR__ ) . self::MP4_FIXTURE );
			return array(
				'headers'       => array(
					'content-type'   => 'video/mp4',
					'content-length' => (string) strlen( $bytes ),
				),
				'body'          => $bytes,
				'response'      => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'       => array(),
				'filename'      => null,
				'http_response' => null,
			);
		}

		return $preempt;
	}

	/**
	 * Populates the empty temp file download_url() leaves behind for an mp4
	 * sideload with the fixture's bytes.
	 *
	 * @param array $file File array with 'tmp_name' and 'name' keys.
	 * @return array File array.
	 */
	public function fill_empty_mp4_temp( array $file ): array {
		$temp_path = $file['tmp_name'] ?? '';

		if ( ! file_exists( $temp_path ) || filesize( $temp_path ) > 0 ) {
			return $file;
		}

		if ( 'mp4' !== strtolower( pathinfo( $file['name'] ?? '', PATHINFO_EXTENSION ) ) ) {
			return $file;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		file_put_contents(
			$temp_path,
			// phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			(string) file_get_contents( dirname( __DIR__ ) . self::MP4_FIXTURE )
		);
		clearstatcache( true, $temp_path );

		return $file;
	}

	/**
	 * Verifies that a core/cover image background has its url sideloaded, and
	 * its id attr and wp-image class repointed at the destination attachment.
	 */
	public function test_remaps_cover_image_id(): void {
		// ARRANGE: A cover block whose background image and id reference the source.
		$source_id = 900001;
		$url       = self::SOURCE . '/bg.jpg';
		$content   = $this->cover_block( $url, $source_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment, and url, id, and class all point at it.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/cover' );
		$this->assertStringStartsWith(
			$this->uploads_url(),
			(string) $attrs['url']
		);
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( (string) $attrs['url'] ),
			$attrs['id']
		);
		$this->assertNotSame( $source_id, $attrs['id'] );
		$this->assertStringContainsString(
			'class="wp-block-cover__image-background wp-image-'
				. (int) $attrs['id'] . '"',
			$result
		);
		$this->assertStringNotContainsString( $url, $result );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Provides cover id attrs from which save() renders no wp-image class.
	 *
	 * @return array<string, array{int|null}>
	 */
	public static function classless_cover_id_provider(): array {
		return array(
			'inserted by URL' => array( null ),
			'zero id'         => array( 0 ),
		);
	}

	/**
	 * Verifies that a core/cover image whose id renders no class has its url
	 * sideloaded but keeps that id, which save() would otherwise render as a
	 * missing class.
	 *
	 * @dataProvider classless_cover_id_provider
	 *
	 * @param int|null $id Source id attr, or null when absent.
	 */
	public function test_cover_keeps_id_that_renders_no_class(
		?int $id
	): void {
		// ARRANGE: A cover block whose background image names no attachment.
		$url     = self::SOURCE . '/bg-by-url.jpg';
		$content = $this->cover_block( $url, $id );

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content(
			$content,
			self::SOURCE
		);

		// ASSERT: The url is local, and the id is unchanged.
		$attrs = $this->block_attrs( $result, 'core/cover' );
		$this->assertStringStartsWith(
			$this->uploads_url(),
			(string) $attrs['url']
		);
		$this->assertSame( $id, $attrs['id'] ?? null );
	}

	/**
	 * Verifies that a core/file block has its href sideloaded and its id attr
	 * repointed, while its DOM-only fileId anchor id is left untouched.
	 */
	public function test_remaps_file_id_and_preserves_fileid(): void {
		// ARRANGE: A file block with a source href, id, and an anchor DOM id.
		$source_id = 900002;
		$href      = self::SOURCE . '/doc.jpg';
		$file_id   = 'wp-block-file--media-abc123';
		$content   = $this->file_block( $href, $source_id, $file_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment; href + id point at it; fileId anchor id kept.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/file' );
		$this->assertStringStartsWith(
			$this->uploads_url(),
			(string) $attrs['href']
		);
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( (string) $attrs['href'] ),
			$attrs['id']
		);
		$this->assertNotSame( $source_id, $attrs['id'] );
		$this->assertStringContainsString( $file_id, $result );
		$this->assertStringNotContainsString( $href, $result );
	}

	/**
	 * Verifies that a core/media-text image, whose mediaUrl is sourced from
	 * innerHTML rather than stored in the block, has its mediaId and wp-image
	 * class repointed.
	 */
	public function test_remaps_media_text_image_media_id(): void {
		// ARRANGE: A media-text block with an image in its media figure.
		$source_id = 900003;
		$src       = self::SOURCE . '/photo.jpg';
		$content   = $this->media_text_block( $src, $source_id, 'image' );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment, and mediaId and class both name it.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs   = $this->block_attrs( $result, 'core/media-text' );
		$new_src = $this->first_media_src( $result );
		$this->assertStringStartsWith( $this->uploads_url(), $new_src );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( $new_src ),
			$attrs['mediaId']
		);
		$this->assertNotSame( $source_id, $attrs['mediaId'] );
		$this->assertStringContainsString(
			'class="wp-image-' . (int) $attrs['mediaId'] . ' size-full"',
			$result
		);
		$this->assertStringNotContainsString( $src, $result );
		// mediaUrl is HTML-sourced; the handler must not fabricate it as an attr.
		$this->assertArrayNotHasKey( 'mediaUrl', $attrs );
	}

	/**
	 * Verifies that a core/media-text image in the deprecated markup without a
	 * wp-image class has its mediaId repointed but gains no class, which that
	 * deprecation's save() does not render.
	 */
	public function test_media_text_without_image_class_gains_no_class(): void {
		// ARRANGE: A media-text block whose image carries no class.
		$src     = self::SOURCE . '/photo-classless.jpg';
		$content = $this->media_text_block( $src, 900012, 'image', false );

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content(
			$content,
			self::SOURCE
		);

		// ASSERT: mediaId points at the swapped src, and no class is added.
		$attrs   = $this->block_attrs( $result, 'core/media-text' );
		$new_src = $this->first_media_src( $result );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( $new_src ),
			$attrs['mediaId']
		);
		$this->assertStringNotContainsString( 'wp-image-', $result );
	}

	/**
	 * Verifies that a core/media-text video, whose media src lives in a video
	 * element, has its mediaId repointed — covering the video extraction branch.
	 */
	public function test_remaps_media_text_video_media_id(): void {
		// ARRANGE: A media-text block with a video in its media figure.
		$source_id = 900004;
		$src       = self::SOURCE . '/clip.mp4';
		$content   = $this->media_text_block( $src, $source_id, 'video' );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment; mediaId points at the swapped video src.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs   = $this->block_attrs( $result, 'core/media-text' );
		$new_src = $this->first_media_src( $result );
		$this->assertStringStartsWith( $this->uploads_url(), $new_src );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( $new_src ),
			$attrs['mediaId']
		);
		$this->assertNotSame( $source_id, $attrs['mediaId'] );
	}

	/**
	 * Verifies that a core/video block, whose src the editor stores in the
	 * markup rather than the block comment, has its id repointed at the
	 * sideloaded attachment without gaining a src attr.
	 */
	public function test_remaps_video_id_from_markup_src(): void {
		// ARRANGE: A video block with the source id in the comment and the
		// source src in the markup only, as the editor saves it.
		$source_id = 900013;
		$src       = self::SOURCE . '/movie.mp4';
		$content   = $this->av_block( 'video', $src, $source_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment; id and markup src both point at it.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs   = $this->block_attrs( $result, 'core/video' );
		$new_src = $this->first_media_src( $result );
		$this->assertStringStartsWith( $this->uploads_url(), $new_src );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( $new_src ),
			$attrs['id']
		);
		$this->assertNotSame( $source_id, $attrs['id'] );
		$this->assertStringNotContainsString( $src, $result );
		// src is HTML-sourced; the handler must not fabricate it as an attr.
		$this->assertArrayNotHasKey( 'src', $attrs );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Verifies that a core/audio block, whose src the editor stores in the
	 * markup rather than the block comment, has its id repointed at the
	 * sideloaded attachment without gaining a src attr.
	 */
	public function test_remaps_audio_id_from_markup_src(): void {
		// ARRANGE: An audio block as the editor saves it. The mp4 fixture
		// stands in for the audio file; the handler keys off the audio
		// element, not the extension.
		$source_id = 900014;
		$src       = self::SOURCE . '/episode.mp4';
		$content   = $this->av_block( 'audio', $src, $source_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: One attachment; id and markup src both point at it.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs   = $this->block_attrs( $result, 'core/audio' );
		$new_src = $this->first_media_src( $result );
		$this->assertStringStartsWith( $this->uploads_url(), $new_src );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( $new_src ),
			$attrs['id']
		);
		$this->assertNotSame( $source_id, $attrs['id'] );
		$this->assertStringNotContainsString( $src, $result );
		$this->assertArrayNotHasKey( 'src', $attrs );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Provides video id attrs that name no attachment.
	 *
	 * @return array<string, array{int|null}>
	 */
	public static function absent_video_id_provider(): array {
		return array(
			'inserted by URL' => array( null ),
			'zero id'         => array( 0 ),
		);
	}

	/**
	 * Verifies that a core/video block whose id names no attachment has its
	 * src sideloaded but keeps that id, rather than gaining the imported
	 * attachment's id.
	 *
	 * @dataProvider absent_video_id_provider
	 * @param int|null $id Source id attr, or null when absent.
	 */
	public function test_video_keeps_id_that_names_no_attachment( ?int $id ): void {
		// ARRANGE: A video block inserted by URL, with no attachment id.
		$src     = self::SOURCE . '/movie-by-url.mp4';
		$content = $this->av_block( 'video', $src, $id );
		$before  = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: The src is imported and local, and the id is unchanged.
		$this->assertSame( $before + 1, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/video' );
		$this->assertStringStartsWith(
			$this->uploads_url(),
			$this->first_media_src( $result )
		);
		$this->assertSame( $id, $attrs['id'] ?? null );
		$this->assertArrayNotHasKey( 'src', $attrs );
	}

	/**
	 * Verifies that a third-party video is left untouched: No attachment is
	 * created, and the id and markup src are unchanged.
	 */
	public function test_leaves_third_party_video_untouched(): void {
		// ARRANGE: A video block whose src lives on a third-party domain.
		$source_id = 900015;
		$src       = self::THIRD_PARTY . '/movie.mp4';
		$content   = $this->av_block( 'video', $src, $source_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: No import, and the id and src are preserved verbatim.
		$this->assertSame( $before, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/video' );
		$this->assertSame( $source_id, $attrs['id'] );
		$this->assertSame( $src, $this->first_media_src( $result ) );
		$this->assertArrayNotHasKey( 'src', $attrs );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Verifies that a failed video import leaves the id untouched and records
	 * the source src as a media failure rather than writing a bogus
	 * attachment id.
	 */
	public function test_failed_video_import_leaves_id_untouched(): void {
		// ARRANGE: A video block whose src is forced to fail on download.
		$source_id = 900016;
		$src       = self::SOURCE . '/broken.mp4';
		$content   = $this->av_block( 'video', $src, $source_id );

		$fail = static function ( $preempt, array $args, string $url ) use ( $src ) {
			unset( $args );
			return $url === $src
				? new WP_Error( 'http_request_failed', 'forced failure for test' )
				: $preempt;
		};
		add_filter( 'pre_http_request', $fail, 5, 3 );
		$before = $this->get_attachment_count();

		try {
			// ACT: Run the full processing pipeline.
			$result = (string) $this->processor->process_content( $content, self::SOURCE );
		} finally {
			remove_filter( 'pre_http_request', $fail, 5 );
		}

		// ASSERT: No attachment; id preserved; the source src is a recorded failure.
		$this->assertSame( $before, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/video' );
		$this->assertSame( $source_id, $attrs['id'] );
		$failed = $this->processor->get_failed_media();
		$this->assertArrayHasKey( $src, $failed );
		$this->assertSame( 'core/video', $failed[ $src ] );
	}

	/**
	 * Verifies that a third-party cover background is left untouched: No
	 * attachment is created, and the id and url are unchanged.
	 */
	public function test_leaves_third_party_cover_untouched(): void {
		// ARRANGE: A cover block whose background lives on a third-party domain.
		$source_id = 900005;
		$url       = self::THIRD_PARTY . '/bg.jpg';
		$content   = $this->cover_block( $url, $source_id );
		$before    = $this->get_attachment_count();

		// ACT: Run the full processing pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: No import, and both attrs are preserved verbatim.
		$this->assertSame( $before, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/cover' );
		$this->assertSame( $source_id, $attrs['id'] );
		$this->assertSame( $url, $attrs['url'] );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Verifies that a failed file import leaves the id untouched and records the
	 * source url as a media failure rather than writing a bogus attachment id.
	 */
	public function test_failed_file_import_leaves_id_untouched(): void {
		// ARRANGE: A file block whose href is forced to fail on download.
		$source_id = 900006;
		$href      = self::SOURCE . '/broken.jpg';
		$content   = $this->file_block( $href, $source_id, 'wp-block-file--media-xyz' );

		$fail = static function ( $preempt, array $args, string $url ) use ( $href ) {
			unset( $args );
			return $url === $href
				? new WP_Error( 'http_request_failed', 'forced failure for test' )
				: $preempt;
		};
		add_filter( 'pre_http_request', $fail, 5, 3 );

		$before = $this->get_attachment_count();

		try {
			// ACT: Run the full processing pipeline.
			$result = (string) $this->processor->process_content( $content, self::SOURCE );
		} finally {
			remove_filter( 'pre_http_request', $fail, 5 );
		}

		// ASSERT: No attachment; id preserved; the source url is a recorded failure.
		$this->assertSame( $before, $this->get_attachment_count() );
		$attrs = $this->block_attrs( $result, 'core/file' );
		$this->assertSame( $source_id, $attrs['id'] );
		$failed = $this->processor->get_failed_media();
		$this->assertArrayHasKey( $href, $failed );
		$this->assertSame( 'core/file', $failed[ $href ] );
	}

	/**
	 * Verifies that a core/cover block imports its background exactly once and
	 * keeps its url attr and inner img src consistent when the source shares the
	 * destination's hostname.
	 *
	 * Reproduces the block-recovery bug: The attribute pass imports the source
	 * background and rewrites the inner img src to the local upload URL, then the
	 * inner-HTML pass re-imports that already-local URL because the third-party
	 * guard compares hostnames only. That duplicated the attachment and left the
	 * url attr and img src pointing at different files, failing block validation.
	 */
	public function test_cover_same_host_imports_once_and_stays_consistent(): void {
		// ARRANGE: A source sharing the destination hostname (same-domain
		// multisite, or same host on a different port), with a cover background
		// served from a theme path so the attribute pass imports it.
		$origin      = $this->origin( get_site_url() );
		$source_site = $origin;
		$url         = $origin . '/wp-content/themes/example/assets/cover.jpg';
		$content     = $this->cover_block( $url, 900010 );

		$serve = function ( $preempt, array $args, string $requested ) use ( $origin ) {
			unset( $args );
			return false === $preempt && str_starts_with( $requested, $origin )
				? $this->get_fixture_response( 'test-1x1.jpg', 'image/jpeg' )
				: $preempt;
		};
		add_filter( 'pre_http_request', $serve, 5, 3 );
		$before = $this->get_attachment_count();

		try {
			// ACT: Run the full processing pipeline.
			$result = (string) $this->processor->process_content( $content, $source_site );
		} finally {
			remove_filter( 'pre_http_request', $serve, 5 );
		}

		// ASSERT: Exactly one attachment, and the url attr and img src both
		// resolve to it — no split-brain that trips block recovery.
		$this->assertSame( $before + 1, $this->get_attachment_count(), 'Cover background must import exactly once' );
		$attrs   = $this->block_attrs( $result, 'core/cover' );
		$img_src = $this->first_media_src( $result );
		$this->assertStringStartsWith(
			$this->uploads_url(),
			(string) $attrs['url']
		);
		$this->assertStringStartsWith( $this->uploads_url(), $img_src );
		$this->assertSame( (string) $attrs['url'], $img_src, 'Cover url attr and inner img src must match' );
		$this->assertSame(
			$this->media_importer->get_attachment_id_from_url( (string) $attrs['url'] ),
			$this->media_importer->get_attachment_id_from_url( $img_src ),
			'url attr and img src must resolve to the same attachment'
		);
		$this->assertStringNotContainsString( $url, $result );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Verifies that media on the destination host but a different port is still
	 * imported, not mistaken for already-local media and skipped.
	 *
	 * Guards the full-URL match in is_local_media_url: A path-only check would
	 * treat this uploads-shaped source URL as local and leave it unrewritten.
	 */
	public function test_same_host_different_port_media_is_imported_not_skipped(): void {
		// ARRANGE: A cover background on the destination host but a different
		// port, under this site's uploads path, which a path-only check would
		// misread as already-local.
		$dest_origin = $this->origin( get_site_url() );
		$source_site = $this->with_other_port( $dest_origin );
		$uploads     = wp_parse_url( $this->uploads_url(), PHP_URL_PATH );
		$url         = $source_site . $uploads . '2020/01/photo.jpg';
		$content     = $this->cover_block( $url, 900011 );

		$serve = function ( $preempt, array $args, string $requested ) use ( $source_site ) {
			unset( $args );
			return false === $preempt && str_starts_with( $requested, $source_site )
				? $this->get_fixture_response( 'test-1x1.jpg', 'image/jpeg' )
				: $preempt;
		};
		add_filter( 'pre_http_request', $serve, 5, 3 );
		$before = $this->get_attachment_count();

		try {
			// ACT: Run the full processing pipeline.
			$result = (string) $this->processor->process_content( $content, $source_site );
		} finally {
			remove_filter( 'pre_http_request', $serve, 5 );
		}

		// ASSERT: The different-port media was imported and localized to this
		// site's uploads, not left pointing at the source.
		$this->assertSame( $before + 1, $this->get_attachment_count(), 'Different-port media must be imported' );
		$attrs = $this->block_attrs( $result, 'core/cover' );
		$this->assertSame(
			wp_get_attachment_url(
				$this->media_importer->get_newly_created_attachment_ids()[0]
			),
			$attrs['url']
		);
		$this->assertStringNotContainsString( $url, $result );
		$this->assertSame( array(), $this->processor->get_failed_media() );
	}

	/**
	 * Returns the scheme://host[:port] origin of a URL.
	 *
	 * @param string $url URL to reduce to its origin.
	 * @return string Origin, or '' when the URL has no host.
	 */
	private function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = $parts['host'] ?? '';

		if ( '' === $host ) {
			return '';
		}

		$scheme = $parts['scheme'] ?? 'http';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return $scheme . '://' . $host . $port;
	}

	/**
	 * Returns the origin with its port shifted, to model a source that shares
	 * the destination host but answers on a different port.
	 *
	 * @param string $origin scheme://host[:port] origin.
	 * @return string Origin on a different port.
	 */
	private function with_other_port( string $origin ): string {
		$parts  = wp_parse_url( $origin );
		$scheme = $parts['scheme'] ?? 'http';
		$host   = $parts['host'] ?? 'localhost';
		$port   = (int) ( $parts['port'] ?? 80 );

		return $scheme . '://' . $host . ':' . ( $port + 1 );
	}

	/**
	 * Builds a core/cover block with an image background and, when given, a
	 * matching id.
	 *
	 * @param string   $url Background image url.
	 * @param int|null $id  Attachment id attr, or null for an image inserted by
	 *                      URL. Like save(), a zero id renders no class.
	 * @return string Block markup.
	 */
	private function cover_block( string $url, ?int $id ): string {
		$attrs = array( 'url' => $url );
		$class = 'wp-block-cover__image-background';
		if ( null !== $id ) {
			$attrs['id'] = $id;
		}
		if ( 0 !== ( $id ?? 0 ) ) {
			$class .= ' wp-image-' . $id;
		}
		$attrs['dimRatio'] = 50;

		return '<!-- wp:cover ' . (string) wp_json_encode( $attrs ) . ' -->'
			. "\n" . '<div class="wp-block-cover"><img class="' . $class
			. '" alt="" src="' . $url . '" data-object-fit="cover"/>'
			. '<div class="wp-block-cover__inner-container"></div></div>' . "\n"
			. '<!-- /wp:cover -->';
	}

	/**
	 * Builds a core/file block with two file anchors and a DOM anchor id.
	 *
	 * @param string $href    File url.
	 * @param int    $id      Attachment id attr.
	 * @param string $file_id Anchor DOM id (the block's fileId).
	 * @return string Block markup.
	 */
	private function file_block( string $href, int $id, string $file_id ): string {
		return '<!-- wp:file ' . (string) wp_json_encode(
			array(
				'id'   => $id,
				'href' => $href,
			)
		) . ' -->' . "\n"
			. '<div class="wp-block-file"><a id="' . $file_id . '" href="' . $href . '">document</a>'
			. '<a href="' . $href . '" class="wp-block-file__button wp-element-button" download>Download</a></div>'
			. "\n" . '<!-- /wp:file -->';
	}

	/**
	 * Builds a core/media-text block whose media figure holds an image or video.
	 *
	 * @param string $src        Media src.
	 * @param int    $id         mediaId attr.
	 * @param string $type       Media type ('image' or 'video').
	 * @param bool   $with_class Whether an image carries the wp-image class
	 *                           that save() renders, or false for the
	 *                           deprecated markup without it.
	 * @return string Block markup.
	 */
	private function media_text_block(
		string $src,
		int $id,
		string $type,
		bool $with_class = true
	): string {
		$class = $with_class ? ' class="wp-image-' . $id . ' size-full"' : '';
		$media = 'video' === $type
			? '<video controls src="' . $src . '"></video>'
			: '<img src="' . $src . '" alt=""' . $class . '/>';

		return '<!-- wp:media-text ' . (string) wp_json_encode(
			array(
				'mediaId'   => $id,
				'mediaType' => $type,
			)
		) . ' -->' . "\n"
			. '<div class="wp-block-media-text is-stacked-on-mobile">'
			. '<figure class="wp-block-media-text__media">' . $media . '</figure>'
			. '<div class="wp-block-media-text__content">'
			. '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->'
			. '</div></div>' . "\n" . '<!-- /wp:media-text -->';
	}

	/**
	 * Builds a core/video or core/audio block as the editor saves it: The id
	 * in the block comment and the src in the markup only.
	 *
	 * @param string   $type Media block type ('video' or 'audio').
	 * @param string   $src  Media src, stored in the markup only.
	 * @param int|null $id   Attachment id attr, or null when absent.
	 * @return string Block markup.
	 */
	private function av_block( string $type, string $src, ?int $id ): string {
		$attrs = null === $id
			? ''
			: ' ' . (string) wp_json_encode( array( 'id' => $id ) );

		return '<!-- wp:' . $type . $attrs . ' -->' . "\n"
			. '<figure class="wp-block-' . $type . '"><' . $type
			. ' controls src="' . $src . '"></' . $type . '></figure>' . "\n"
			. '<!-- /wp:' . $type . ' -->';
	}

	/**
	 * Returns the attrs of the first block matching the given name.
	 *
	 * @param string $content    Serialized block content.
	 * @param string $block_name Block name to find.
	 * @return array<string, mixed> Block attrs, or empty when not found.
	 */
	private function block_attrs( string $content, string $block_name ): array {
		foreach ( parse_blocks( $content ) as $block ) {
			$found = $this->find_block( $block, $block_name );
			if ( null !== $found ) {
				return $found['attrs'] ?? array();
			}
		}

		return array();
	}

	/**
	 * Recursively finds the first block matching a name in a subtree.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @param string               $name  Block name to find.
	 * @return array<string, mixed>|null The block, or null when not found.
	 */
	private function find_block( array $block, string $name ): ?array {
		if ( ( $block['blockName'] ?? '' ) === $name ) {
			return $block;
		}

		foreach ( $block['innerBlocks'] ?? array() as $inner ) {
			$found = $this->find_block( $inner, $name );
			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Returns the src of the first img, video, or audio in the given content.
	 *
	 * @param string $content Serialized block content.
	 * @return string The media src, or '' when none is present.
	 */
	private function first_media_src( string $content ): string {
		$processor = new WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag() ) {
			if ( ! in_array( $processor->get_tag(), array( 'IMG', 'VIDEO', 'AUDIO' ), true ) ) {
				continue;
			}

			$src = $processor->get_attribute( 'src' );
			if ( is_string( $src ) && '' !== $src ) {
				return $src;
			}
		}

		return '';
	}
}
