<?php
/**
 * HTTP Client service for making external requests
 *
 * @package Safe_Publish
 */

declare(strict_types=1);

namespace Safe_Publish\API;

use Safe_Publish\Auth\VIP_Safe_Auth;
use Safe_Publish\Utils\Auth_Credential_Provider;
use Safe_Publish\Utils\Options;
use Safe_Publish\Validators\URL_Validator;
use WP_Error;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP Client Class.
 *
 * Provides a centralized service for making HTTP requests with authentication
 * handling and error management.
 */
final class HTTP_Client {

	/**
	 * Caps the buffered response body so a compromised or malfunctioning source
	 * cannot exhaust the worker's memory; make_request() calls can adjust it
	 * through the safe_publish_request_args filter.
	 */
	public const MAX_RESPONSE_BYTES = 10 * MB_IN_BYTES;

	/**
	 * WP_Error code returned when a source response exceeds the size cap.
	 */
	public const ERROR_RESPONSE_TOO_LARGE = 'response_too_large';

	/**
	 * WP_Error code returned when the request never reached the source site.
	 */
	public const ERROR_REQUEST_FAILED = 'request_failed';

	/**
	 * Error-data key carrying structured source failure detail.
	 */
	public const ERROR_DATA_SOURCE_ERROR = 'source_error';

	/**
	 * Caps the source-supplied detail appended to a surfaced error message,
	 * keeping it a sane length for display.
	 */
	private const MAX_ERROR_DETAIL_LENGTH = 300;

	/**
	 * Basic Auth for the download in progress, set only while it runs.
	 *
	 * @var array{
	 *     url: string,
	 *     host: string,
	 *     port: int|null,
	 *     https: bool,
	 *     headers: array<string, string>
	 * }|null
	 */
	private ?array $download_auth = null;

	/**
	 * Makes an HTTP request. $action is sent as X-Safe-Publish-Action and
	 * signed into the HMAC payload by VIP_Safe_Auth::get_auth_params().
	 *
	 * @param string $url              Request URL.
	 * @param string $action           Declared request action (see Request_Actions).
	 * @param array  $auth_credentials Optional. Authentication credentials. Default empty array.
	 * @param array  $additional_args  Optional. Additional request arguments. Default empty array.
	 * @return array|WP_Error Response or error.
	 */
	public function make_request(
		string $url,
		string $action,
		array $auth_credentials = array(),
		array $additional_args = array()
	): array|WP_Error {
		// Default request timeout in seconds (filterable).
		$timeout = apply_filters( 'safe_publish_request_timeout', 10 );

		// Determine SSL verification based on environment.
		$sslverify = $this->should_verify_ssl( $url );

		$request_args = array_merge(
			array(
				'timeout'             => $timeout,
				'user-agent'          => $this->get_user_agent(),
				'sslverify'           => $sslverify,
				'redirection'         => 0, // Prevent redirects for security.
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
			),
			$additional_args
		);

		// Apply HMAC auth headers; Basic Auth layers on top when configured.
		$body        = $request_args['body'] ?? '';
		$auth_params = VIP_Safe_Auth::get_auth_params(
			$url,
			$action,
			$auth_credentials,
			'GET',
			$body
		);

		// Add authentication headers if available.
		if ( ! empty( $auth_params['headers'] ) ) {
			$request_args['headers'] = array_merge(
				$request_args['headers'] ?? array(),
				$auth_params['headers']
			);
		}

		// Add query parameters for authentication if needed.
		if ( ! empty( $auth_params['query_args'] ) ) {
			$url = add_query_arg( $auth_params['query_args'], $url );
		}

		/**
		 * Filters request arguments.
		 *
		 * @param array  $request_args Request arguments.
		 * @param string $url          Request URL.
		 */
		$request_args = apply_filters( 'safe_publish_request_args', $request_args, $url );

		$response = $this->safe_remote_get( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			$source_message = $response->get_error_message();
			/* translators: %s: transport error reported by WordPress. */
			$message_template = __(
				'Failed to fetch data from source site. %s',
				'safe-publish'
			);

			return new WP_Error(
				self::ERROR_REQUEST_FAILED,
				sprintf( $message_template, $source_message ),
				array(
					self::ERROR_DATA_SOURCE_ERROR => array(
						'message'  => $source_message,
						'template' => sprintf(
							$message_template,
							'<reason />'
						),
					),
				)
			);
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $response_code ) {
			$source_error = $this->parse_source_error(
				wp_remote_retrieve_body( $response )
			);

			$error_data = array();
			if ( isset( $source_error['message'] ) ) {
				/* translators: 1: HTTP response code, 2: source site reason. */
				$message_template                            = __(
					'Source site returned HTTP error %1$d. %2$s',
					'safe-publish'
				);
				$message                                     = sprintf(
					$message_template,
					$response_code,
					$source_error['message']
				);
				$error_data[ self::ERROR_DATA_SOURCE_ERROR ] = array(
					'message'  => $source_error['message'],
					'template' => sprintf(
						$message_template,
						$response_code,
						'<reason />'
					),
				);
			} else {
				$message = sprintf(
					/* translators: %d: HTTP response code */
					__( 'Source site returned HTTP error %d.', 'safe-publish' ),
					$response_code
				);
			}

			if ( isset( $source_error['code'] ) ) {
				$error_data['source_code'] = $source_error['code'];
			}
			if ( isset( $source_error['status'] ) ) {
				$error_data['source_status'] = $source_error['status'];
			}

			return new WP_Error(
				'http_error',
				$message,
				array() === $error_data ? null : $error_data
			);
		}

		// The transport truncates the body at limit_response_size; a body that
		// reaches the cap means the source sent an oversized response.
		$size_limit = $request_args['limit_response_size'] ?? 0;
		if (
			is_int( $size_limit ) && $size_limit > 0
			&& strlen( wp_remote_retrieve_body( $response ) ) >= $size_limit
		) {
			return new WP_Error(
				self::ERROR_RESPONSE_TOO_LARGE,
				sprintf(
					/* translators: %s: maximum response size, e.g. "10 MB". */
					__( 'The source site returned a response larger than the maximum allowed size (%s).', 'safe-publish' ),
					size_format( $size_limit )
				)
			);
		}

		return $response;
	}

	/**
	 * Extracts the message, code, and status from a WordPress REST error body.
	 *
	 * Returns an empty array unless the body decodes to a JSON object, so a
	 * non-JSON or empty body degrades to the generic HTTP-error message.
	 *
	 * @param string $body Raw response body.
	 * @return array Any of 'message', 'code', and 'status' the body carried.
	 */
	private function parse_source_error( string $body ): array {
		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$parsed = array();

		$message = $decoded['message'] ?? null;
		if ( is_string( $message ) ) {
			$detail = trim( $message );
			if ( '' !== $detail ) {
				$parsed['message'] = $this->truncate_error_detail( $detail );
			}
		}

		$code = $decoded['code'] ?? null;
		if ( is_string( $code ) && '' !== $code ) {
			$parsed['code'] = $code;
		}

		$data   = $decoded['data'] ?? null;
		$status = is_array( $data ) ? ( $data['status'] ?? null ) : null;
		if ( is_int( $status ) ) {
			$parsed['status'] = $status;
		}

		return $parsed;
	}

	/**
	 * Bounds a source error detail to a display-friendly length.
	 *
	 * Truncates on a UTF-8 character boundary so the cut can never leave a
	 * partial multibyte sequence, which would make the surfaced message
	 * invalid UTF-8 (dropped by esc_html, rejected by json_encode).
	 *
	 * @param string $detail Error detail to bound.
	 * @return string Detail unchanged, or truncated with an ellipsis.
	 */
	public function truncate_error_detail( string $detail ): string {
		$pattern = sprintf( '/^.{0,%d}/su', self::MAX_ERROR_DETAIL_LENGTH );
		preg_match( $pattern, $detail, $matches );
		$truncated = $matches[0] ?? substr( $detail, 0, self::MAX_ERROR_DETAIL_LENGTH );

		return $truncated === $detail ? $detail : $truncated . '…';
	}

	/**
	 * Gets user agent string.
	 *
	 * @return string User agent string.
	 */
	public function get_user_agent(): string {
		$plugin_version = defined( 'SAFE_PUBLISH_VERSION' ) ? SAFE_PUBLISH_VERSION : '0.0.1';
		$site_url       = get_bloginfo( 'url' );

		return sprintf(
			'Safe Publish/%s; %s',
			$plugin_version,
			$site_url
		);
	}

	/**
	 * Extracts the destination site URL from a Safe Publish User-Agent string.
	 *
	 * The destination sends "Safe Publish/VERSION; URL"; this returns the URL
	 * portion, falling back to the full string when the format is unexpected.
	 *
	 * @param string $user_agent Raw User-Agent value.
	 * @return string Destination URL, or '' when the header is absent.
	 */
	public static function parse_destination_site_url( string $user_agent ): string {
		if ( '' === $user_agent ) {
			return '';
		}

		$parts = explode( '; ', $user_agent, 2 );

		return isset( $parts[1] ) ? trim( $parts[1] ) : $user_agent;
	}

	/**
	 * Makes a safe remote GET request.
	 *
	 * Non-VIP environments are routed through `wp_safe_remote_get` so the
	 * core `http_request_host_is_external` chain rejects loopback,
	 * link-local, and unique-local addresses unless an integration
	 * explicitly opts in.
	 *
	 * @param string $url  Request URL.
	 * @param array  $args Optional. Request arguments. Default empty array.
	 * @return array|WP_Error Response or error.
	 */
	public function safe_remote_get( string $url, array $args = array() ): array|WP_Error {
		// Use VIP-optimized function when available, fallback to core function.
		if ( function_exists( 'vip_safe_wp_remote_get' ) ) {
			return vip_safe_wp_remote_get( $url, '', 3, 5, 20, $args );
		}

		return wp_safe_remote_get( $url, $args );
	}

	/**
	 * Determines whether to verify SSL certificates based on environment and URL.
	 *
	 * Relaxes verification only in local and development environments, and only
	 * for local hosts.
	 *
	 * @param string $url URL being requested.
	 * @return bool Whether to verify SSL certificates.
	 */
	public function should_verify_ssl( string $url ): bool {
		// Always verify SSL in VIP production environments.
		if ( defined( 'WPCOM_IS_VIP_ENV' ) && constant( 'WPCOM_IS_VIP_ENV' ) ) {
			return true;
		}

		$environment = wp_get_environment_type();
		if ( 'local' !== $environment && 'development' !== $environment ) {
			return true;
		}

		if ( ! self::is_local_only_host( self::get_host( $url ) ) ) {
			return true;
		}

		// Allow filtering for specific development needs.
		return (bool) apply_filters(
			'safe_publish_dev_ssl_verify',
			false,
			$url
		);
	}

	/**
	 * Checks whether a host is loopback or uses a reserved, non-public TLD.
	 *
	 * @param string $host Lowercased host from the request URL.
	 * @return bool True when the host is loopback or uses a reserved TLD.
	 */
	private static function is_local_only_host( string $host ): bool {
		// wp_parse_url keeps the brackets around an IPv6 literal.
		$loopback = array( 'localhost', '127.0.0.1', '[::1]' );
		if ( in_array( $host, $loopback, true ) ) {
			return true;
		}

		// Special-use TLDs (RFC 6761, RFC 6762).
		foreach ( array( '.test', '.local', '.localhost' ) as $reserved_tld ) {
			if ( str_ends_with( $host, $reserved_tld ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cleans up a temporary file.
	 *
	 * @param string $temp_file Path to temporary file.
	 */
	public function cleanup_temp_file( string $temp_file ): void {
		if ( empty( $temp_file ) || is_wp_error( $temp_file ) ) {
			return;
		}

		// Only attempt cleanup if file exists and is a temp file.
		if ( file_exists( $temp_file ) && strpos( $temp_file, '/tmp/' ) !== false ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Temp file cleanup after media import, file is in /tmp/ directory
			unlink( $temp_file );
		}
	}

	/**
	 * Downloads a file using the WordPress core function.
	 *
	 * Sends the configured Basic Auth credentials when the file is on the
	 * connected site's host and port, as the REST requests do, unless the file
	 * URL downgrades from the connected site's https.
	 *
	 * @param string $url File URL.
	 * @return string|WP_Error Path to downloaded file on success, WP_Error on failure.
	 */
	public function download_file( string $url ): string|WP_Error {
		$creds     = Auth_Credential_Provider::get_credentials();
		$auth      = VIP_Safe_Auth::get_basic_auth( $creds );
		$connected = Options::get_connected_site_url_with_path();
		$host      = self::get_host( $url );
		$port      = URL_Validator::non_default_port( $url );
		$https     = 'https' === self::get_scheme( $url );
		$same_site = self::get_host( $connected ) === $host
			&& URL_Validator::non_default_port( $connected ) === $port;
		$downgrade = 'https' === self::get_scheme( $connected ) && ! $https;
		if ( ! $same_site || $downgrade || ! isset( $auth['headers'] ) ) {
			return download_url( $url );
		}

		// download_url() takes no request arguments, so the header goes on
		// through filters for the length of this download.
		$this->download_auth = array(
			'url'     => $url,
			'host'    => $host,
			'port'    => $port,
			'https'   => $https,
			'headers' => $auth['headers'],
		);

		$add_auth  = array( $this, 'add_download_auth' );
		$drop_auth = array( $this, 'drop_download_auth' );

		// phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- Only adds the Basic Auth header to this download.
		add_filter( 'http_request_args', $add_auth, 10, 2 );
		add_action( 'requests-requests.before_redirect', $drop_auth, 10, 2 );

		try {
			return download_url( $url );
		} finally {
			remove_filter( 'http_request_args', $add_auth );
			remove_action( 'requests-requests.before_redirect', $drop_auth );
			$this->download_auth = null;
		}
	}

	/**
	 * Adds the Basic Auth header to the download in progress.
	 *
	 * @param array  $args HTTP request arguments.
	 * @param string $url  Request URL.
	 * @return array Request arguments.
	 */
	public function add_download_auth( array $args, string $url ): array {
		if ( ( $this->download_auth['url'] ?? null ) !== $url ) {
			return $args;
		}

		$headers         = (array) ( $args['headers'] ?? array() );
		$args['headers'] = $this->download_auth['headers'] + $headers;
		return $args;
	}

	/**
	 * Drops the Basic Auth header when a redirect leaves the connected site's
	 * host or port, or downgrades from https. Redirects reuse the request
	 * headers.
	 *
	 * @param string $to      Redirect target.
	 * @param array  $headers Headers for the redirected request.
	 */
	public function drop_download_auth( string $to, array &$headers ): void {
		if ( null === $this->download_auth ) {
			return;
		}

		$host      = self::get_host( $to );
		$scheme    = self::get_scheme( $to );
		$downgrade = $this->download_auth['https'] && 'https' !== $scheme;
		$port      = URL_Validator::non_default_port( $to );
		$off_site  = $this->download_auth['host'] !== $host
			|| $this->download_auth['port'] !== $port;
		if ( $downgrade || $off_site ) {
			unset( $headers['Authorization'] );
		}
	}

	/**
	 * Returns a URL's host in lowercase, since hosts are case-insensitive.
	 *
	 * @param string $url URL.
	 * @return string Lowercase host, or '' when the URL has none.
	 */
	private static function get_host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Returns a URL's scheme in lowercase, since schemes are case-insensitive.
	 *
	 * @param string $url URL.
	 * @return string Lowercase scheme, or '' when the URL has none.
	 */
	private static function get_scheme( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}
}
