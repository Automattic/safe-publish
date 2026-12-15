<?php
/**
 * Integration test for Basic Auth on media downloads
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\Tests\Integration;

use Safe_Publish\API\HTTP_Client;
use Safe_Publish\Media\Media_Importer;
use Safe_Publish\Utils\Options;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers media downloads from a connected site behind HTTP Basic Auth. The
 * REST requests already send the configured credentials; the file downloads
 * must send them too, but only to the connected site's host and port.
 */
class Media_Importer_Basic_Auth_Download_Test extends WP_UnitTestCase {

	use Image_Byte_Mock_Trait;

	private const SOURCE = 'https://source.example.com';

	private const FILE = self::SOURCE . '/wp-content/uploads/a.jpg';

	private const CDN = 'https://cdn.example.net';

	/**
	 * The header the saved credentials produce.
	 */
	private const AUTH = 'Basic ZWRpdG9yOnMzY3IzdCE=';

	/**
	 * Request headers seen per URL, recorded before the mocks answer.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $headers = array();

	/**
	 * Location to simulate a redirect to from FILE, if any.
	 *
	 * @var string|null
	 */
	private ?string $redirect_to = null;

	/**
	 * Connects the source site with Basic Auth credentials.
	 */
	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		update_option( Options::OPTION_CONNECTED_SITE_URL, self::SOURCE );
		update_option( Options::OPTION_BASIC_AUTH_USERNAME, 'editor' );
		update_option( Options::OPTION_BASIC_AUTH_PASSWORD, 's3cr3t!' );
		add_filter( 'pre_http_request', array( $this, 'record' ), 0, 3 );
		$this->add_image_byte_response_mock();
	}

	/**
	 * Removes the mocks and the connection settings.
	 */
	#[\Override]
	protected function tearDown(): void {
		$this->remove_image_byte_response_mock();
		remove_filter( 'pre_http_request', array( $this, 'record' ), 0 );
		delete_option( Options::OPTION_CONNECTED_SITE_URL );
		delete_option( Options::OPTION_BASIC_AUTH_USERNAME );
		delete_option( Options::OPTION_BASIC_AUTH_PASSWORD );
		parent::tearDown();
	}

	/**
	 * Records the request headers. When a redirect is set, runs the hook core
	 * runs before following one, since the mocks answer before core would.
	 *
	 * @param false|array|WP_Error $preempt Preemptive return value.
	 * @param array                $args    HTTP arguments.
	 * @param string               $url     Request URL.
	 * @return false|array|WP_Error
	 */
	public function record(
		false|array|WP_Error $preempt,
		array $args,
		string $url
	): false|array|WP_Error {
		$headers = (array) ( $args['headers'] ?? array() );

		if ( null !== $this->redirect_to ) {
			$url    = $this->redirect_to;
			$unused = array();
			$params = array( &$url, &$headers, &$unused, &$unused, null );
			$hook   = 'requests-requests.before_redirect';
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Fires a core hook.
			do_action_ref_array( $hook, $params );
		}

		$this->headers[ $url ] = $headers;
		return $preempt;
	}

	/**
	 * Verifies that a download sends the credentials only to the connected
	 * site's host and port, never downgraded from https, only when they're
	 * configured, and removes its hooks after.
	 *
	 * @dataProvider download_provider
	 *
	 * @param string $url       File URL.
	 * @param bool   $has_creds Whether Basic Auth is configured.
	 * @param bool   $sends     Whether the download should send it.
	 */
	public function test_download_sends_basic_auth_only_to_connected_host(
		string $url,
		bool $has_creds,
		bool $sends
	): void {
		// ARRANGE: Clear the credentials when the case has none.
		if ( ! $has_creds ) {
			delete_option( Options::OPTION_BASIC_AUTH_PASSWORD );
		}
		$client = new HTTP_Client();

		// ACT: Download the file.
		$file = $client->download_file( $url );

		// ASSERT: Sent, with the saved credentials, only when expected, and
		// the hooks are gone.
		$this->assertIsString( $file );
		wp_delete_file( $file );
		$sent = $this->headers[ $url ]['Authorization'] ?? null;
		$this->assertSame( $sends ? self::AUTH : null, $sent );
		$add = array( $client, 'add_download_auth' );
		$this->assertFalse( has_filter( 'http_request_args', $add ) );
	}

	/**
	 * Provides download cases.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function download_provider(): array {
		$http = 'http://source.example.com/wp-content/uploads/a.jpg';
		$case = 'https://Source.Example.COM/wp-content/uploads/a.jpg';
		$port = 'https://source.example.com:8443/wp-content/uploads/a.jpg';
		$dflt = 'https://source.example.com:443/wp-content/uploads/a.jpg';
		return array(
			'connected host'  => array( self::FILE, true, true ),
			'mixed-case host' => array( $case, true, true ),
			'port 443'        => array( $dflt, true, true ),
			'other port'      => array( $port, true, false ),
			'other host'      => array( self::CDN . '/a.jpg', true, false ),
			'https to http'   => array( $http, true, false ),
			'no credentials'  => array( self::FILE, false, false ),
		);
	}

	/**
	 * Verifies that a download compares its scheme with the connected site's,
	 * in any case: http only for an http site, as the REST requests do.
	 *
	 * @dataProvider connected_scheme_provider
	 *
	 * @param string $source Connected site URL.
	 * @param bool   $sends  Whether the http download should send it.
	 */
	public function test_download_checks_scheme_against_connected_site(
		string $source,
		bool $sends
	): void {
		// ARRANGE: Connect the source site as a constant could, unsanitized.
		$url = 'http://source.example.com/wp-content/uploads/a.jpg';
		update_option( Options::OPTION_CONNECTED_SITE_URL, $source );

		// ACT: Download the file over http.
		$file = ( new HTTP_Client() )->download_file( $url );

		// ASSERT: Sent only when expected.
		$this->assertIsString( $file );
		wp_delete_file( $file );
		$sent = $this->headers[ $url ]['Authorization'] ?? null;
		$this->assertSame( $sends ? self::AUTH : null, $sent );
	}

	/**
	 * Provides connected site URLs for an http download.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function connected_scheme_provider(): array {
		$http  = 'http://source.example.com';
		$upper = 'HTTPS://source.example.com';
		return array(
			'http site'            => array( $http, true ),
			'uppercase https site' => array( $upper, false ),
		);
	}

	/**
	 * Verifies that the credentials follow a redirect only while it stays on
	 * the connected site's host and port over https.
	 *
	 * @dataProvider redirect_provider
	 *
	 * @param string $to    Redirect target.
	 * @param bool   $keeps Whether the redirect keeps the credentials.
	 */
	public function test_redirect_keeps_basic_auth_only_on_same_host(
		string $to,
		bool $keeps
	): void {
		// ARRANGE: Redirect the file.
		$this->redirect_to = $to;

		// ACT: Download the file.
		( new HTTP_Client() )->download_file( self::FILE );

		// ASSERT: The redirect kept the credentials only when expected.
		$kept = $this->headers[ $to ]['Authorization'] ?? null;
		$this->assertSame( $keeps ? self::AUTH : null, $kept );
	}

	/**
	 * Provides redirect targets for FILE.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function redirect_provider(): array {
		$case = 'https://SOURCE.example.com/b';
		$dflt = 'https://source.example.com:443/b';
		$port = 'https://source.example.com:8443/b';
		$http = 'http://source.example.com/b';
		return array(
			'same host'       => array( self::SOURCE . '/b.jpg', true ),
			'mixed-case host' => array( $case, true ),
			'port 443'        => array( $dflt, true ),
			'other port'      => array( $port, false ),
			'other host'      => array( self::CDN . '/b.jpg', false ),
			'https to http'   => array( $http, false ),
		);
	}

	/**
	 * Verifies that content media downloads through the HTTP client, so it
	 * sends the credentials too.
	 */
	public function test_content_media_download_sends_basic_auth(): void {
		// ARRANGE: Import as an administrator.
		$role = array( 'role' => 'administrator' );
		wp_set_current_user( self::factory()->user->create( $role ) );
		$importer = new Media_Importer( new HTTP_Client() );

		// ACT: Import a content image by URL.
		$imported = $importer->import_source_media( self::FILE, self::SOURCE );

		// ASSERT: The file request carried the credentials.
		$this->assertIsString( $imported );
		$this->assertSame(
			self::AUTH,
			$this->headers[ self::FILE ]['Authorization'] ?? null
		);
	}
}
