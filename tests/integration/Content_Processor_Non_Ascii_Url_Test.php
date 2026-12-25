<?php
/**
 * Integration tests for image blocks whose file name is not ASCII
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
 * Exercises the import path with core/image blocks saved by the editor, which
 * keep the image URL only in the img src, so the processor has to read it from
 * the markup without altering its characters.
 *
 * Registers its own pre_http_request filter ahead of the shared fixture mock,
 * which answers any URL whose path ends in an image extension, including a
 * garbled one.
 */
class Content_Processor_Non_Ascii_Url_Test extends Integration_Test_Case {

	use Image_Byte_Mock_Trait;

	private const SOURCE = 'https://source.example.com';

	/**
	 * Full pipeline under test.
	 *
	 * @var Content_Processor
	 */
	private Content_Processor $processor;

	/**
	 * Media importer, reused to resolve destination attachments from URLs.
	 *
	 * @var Media_Importer
	 */
	private Media_Importer $media_importer;

	/**
	 * The only URL the strict mock serves fixture bytes for.
	 *
	 * @var string
	 */
	private string $served = '';

	/**
	 * URLs the pipeline asked for.
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Wires the pipeline and layers the strict mock over the fixture mock.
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

		add_filter( 'pre_http_request', array( $this, 'serve_known_url_only' ), 0, 3 );
		$this->add_image_byte_response_mock();
	}

	/**
	 * Removes the HTTP mocks.
	 */
	#[\Override]
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'serve_known_url_only' ), 0 );
		$this->remove_image_byte_response_mock();
		parent::tearDown();
	}

	/**
	 * Records the requested URL and 404s anything but the served one, so a
	 * garbled URL cannot be answered by the fixture mock behind this.
	 *
	 * @param false|array|WP_Error $preempt Preemptive return value.
	 * @param array                $args    HTTP arguments.
	 * @param string               $url     Request URL.
	 * @return false|array|WP_Error
	 */
	public function serve_known_url_only(
		false|array|WP_Error $preempt,
		array $args,
		string $url
	): false|array|WP_Error {
		unset( $args );

		$this->requested[] = $url;

		if ( $url === $this->served ) {
			return $preempt;
		}

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 404,
				'message' => 'Not Found',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Provides image file names, with an ASCII one as the control.
	 *
	 * @return array<string, array{string}>
	 */
	public static function file_name_provider(): array {
		return array(
			'ASCII'    => array( 'plain.jpg' ),
			'accented' => array( 'café.jpg' ),
			'Cyrillic' => array( 'фото.jpg' ),
			'CJK'      => array( '写真.jpg' ),
		);
	}

	/**
	 * Verifies that an image block imports its file with a single request for
	 * the URL in the markup, and that the block names the new attachment.
	 *
	 * @dataProvider file_name_provider
	 *
	 * @param string $file_name Image file name on the source site.
	 */
	public function test_image_block_imports_file_name( string $file_name ): void {
		// ARRANGE: A block with no url attr, as the editor saves it.
		$this->served = self::SOURCE . '/up/' . $file_name;
		$content      = '<!-- wp:image {"id":900805} -->'
			. '<figure class="wp-block-image"><img src="' . $this->served
			. '" alt="" class="wp-image-900805"/></figure>'
			. '<!-- /wp:image -->';

		// ACT: Run the full pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: Only the URL in the markup was requested, and nothing failed.
		$this->assertSame( array( $this->served ), $this->requested );
		$this->assertNull( $this->processor->get_failed_media_error_message() );

		// ASSERT: The markup names the destination attachment.
		$img = new WP_HTML_Tag_Processor( $result );
		$this->assertTrue( $img->next_tag( array( 'tag_name' => 'IMG' ) ) );
		$src     = (string) $img->get_attribute( 'src' );
		$dest_id = $this->media_importer->get_attachment_id_from_url( $src );
		$this->assertGreaterThan( 0, $dest_id );
		$this->assertSame( "wp-image-{$dest_id}", $img->get_attribute( 'class' ) );

		// ASSERT: So do the block attrs.
		$attrs = parse_blocks( $result )[0]['attrs'];
		$this->assertSame( $dest_id, $attrs['id'] );
		$this->assertSame( $src, $attrs['url'] ?? null );
	}

	/**
	 * Verifies that an image block whose img carries only a data-src, as
	 * lazy-loading markup does, still imports that file.
	 */
	public function test_image_block_without_src_imports_data_src(): void {
		// ARRANGE: An img with no src attribute.
		$this->served = self::SOURCE . '/up/фото.jpg';
		$content      = '<!-- wp:image -->'
			. '<figure class="wp-block-image"><img data-src="' . $this->served
			. '" alt=""/></figure>'
			. '<!-- /wp:image -->';

		// ACT: Run the full pipeline.
		$result = (string) $this->processor->process_content( $content, self::SOURCE );

		// ASSERT: The file was requested once and the markup names the import.
		$this->assertSame( array( $this->served ), $this->requested );
		$this->assertNull( $this->processor->get_failed_media_error_message() );
		$img = new WP_HTML_Tag_Processor( $result );
		$this->assertTrue( $img->next_tag( array( 'tag_name' => 'IMG' ) ) );
		$this->assertGreaterThan(
			0,
			$this->media_importer->get_attachment_id_from_url(
				(string) $img->get_attribute( 'data-src' )
			)
		);
	}
}
