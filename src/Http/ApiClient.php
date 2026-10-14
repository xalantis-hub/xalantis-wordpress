<?php
/**
 * HTTP client for the Xalantis public API.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Thin client over the WordPress HTTP API.
 *
 * It deliberately avoids Guzzle and the official PHP SDK: both would force a
 * PHP 8.1 minimum and expose the site to dependency conflicts with other
 * plugins bundling a different Guzzle version.
 */
final class ApiClient {

	private const API_PATH_PREFIX = '/api/v1/';

	private const TIMEOUT_SECONDS = 15;

	private const PATH_PATTERN = '#^[a-z0-9][a-z0-9/_-]*\z#';

	/**
	 * Xalantis base URL, without trailing slash.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Tenant API key.
	 *
	 * @var string
	 */
	private string $api_key;

	/**
	 * User agent sent with every request.
	 *
	 * @var string
	 */
	private string $user_agent;

	/**
	 * Builds the client.
	 *
	 * @param string $base_url   Xalantis base URL, without trailing slash.
	 * @param string $api_key    Tenant API key.
	 * @param string $user_agent Identifies the plugin and site in Xalantis logs.
	 */
	public function __construct( string $base_url, string $api_key, string $user_agent ) {
		$this->base_url   = $base_url;
		$this->api_key    = $api_key;
		$this->user_agent = $user_agent;
	}

	/**
	 * Sends a GET request.
	 *
	 * @param string                                    $path  Path relative to /api/v1/, for example "knowledge".
	 * @param array<string, string|int|float|bool|null> $query Query string parameters; null values are dropped.
	 */
	public function get( string $path, array $query = array() ): ApiResult {
		$url = $this->endpoint_url( $path );

		$query_parameters = array_filter(
			$query,
			static function ( $value ): bool {
				return null !== $value;
			}
		);

		if ( array() !== $query_parameters ) {
			$url .= '?' . http_build_query( $query_parameters, '', '&', PHP_QUERY_RFC3986 );
		}

		return $this->send( 'GET', $url, array() );
	}

	/**
	 * Sends a POST request. Xalantis requires an idempotency key on every write.
	 *
	 * @param string               $path            Path relative to /api/v1/.
	 * @param array<string, mixed> $body            JSON body.
	 * @param string               $idempotency_key Stable key reused on every retry of the same submission.
	 *
	 * @throws \InvalidArgumentException When the idempotency key is empty or the body cannot be encoded as JSON.
	 */
	public function post( string $path, array $body, string $idempotency_key ): ApiResult {
		if ( '' === trim( $idempotency_key ) ) {
			throw new \InvalidArgumentException( 'An idempotency key is required for POST requests.' );
		}

		$encoded_body = wp_json_encode( $body );

		if ( false === $encoded_body ) {
			throw new \InvalidArgumentException( 'The request body could not be encoded as JSON.' );
		}

		return $this->send(
			'POST',
			$this->endpoint_url( $path ),
			array(
				'headers' => array(
					'Content-Type'    => 'application/json',
					'Idempotency-Key' => $idempotency_key,
				),
				'body'    => $encoded_body,
			)
		);
	}

	/**
	 * Performs the request and maps the response.
	 *
	 * @param string               $method       HTTP method.
	 * @param string               $url          Absolute URL.
	 * @param array<string, mixed> $request_args Extra arguments for wp_remote_request().
	 */
	private function send( string $method, string $url, array $request_args ): ApiResult {
		$extra_headers = isset( $request_args['headers'] ) && is_array( $request_args['headers'] ) ? $request_args['headers'] : array();

		$response = wp_remote_request(
			$url,
			array_merge(
				$request_args,
				array(
					'method'      => $method,
					'timeout'     => self::TIMEOUT_SECONDS,
					'redirection' => 0,
					'user-agent'  => $this->user_agent,
					'headers'     => array_merge(
						array(
							'Accept'        => 'application/json',
							'Authorization' => 'Bearer ' . $this->api_key,
						),
						$extra_headers
					),
				)
			)
		);

		if ( is_wp_error( $response ) ) {
			return ApiResult::network_failure( $response->get_error_message() );
		}

		$retry_after_header = wp_remote_retrieve_header( $response, 'retry-after' );

		return ApiResult::from_http_response(
			(int) wp_remote_retrieve_response_code( $response ),
			json_decode( wp_remote_retrieve_body( $response ), true ),
			is_numeric( $retry_after_header ) ? (int) $retry_after_header : null
		);
	}

	/**
	 * Builds an endpoint URL from a relative path.
	 *
	 * @param string $path Path relative to /api/v1/.
	 *
	 * @throws \InvalidArgumentException When the path contains unexpected characters.
	 */
	private function endpoint_url( string $path ): string {
		$relative_path = ltrim( $path, '/' );

		if ( 1 !== preg_match( self::PATH_PATTERN, $relative_path ) || false !== strpos( $relative_path, '..' ) ) {
			throw new \InvalidArgumentException( 'The API path contains unexpected characters.' );
		}

		return $this->base_url . self::API_PATH_PREFIX . $relative_path;
	}
}
