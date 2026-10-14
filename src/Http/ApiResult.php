<?php
/**
 * Outcome of a call to the Xalantis API.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable result of an API call, mapped from the Xalantis response envelope.
 *
 * Success: { "success": true, "data": ..., "message": ... }
 * Failure: { "success": false, "error": { "code": ..., "message": ..., "details": ... } }
 */
final class ApiResult {

	public const NETWORK_ERROR_CODE = 'NETWORK_ERROR';

	public const INVALID_RESPONSE_CODE = 'INVALID_RESPONSE';

	public const UNEXPECTED_REDIRECT_CODE = 'UNEXPECTED_REDIRECT';

	private const HTTP_NO_CONTENT = 204;

	private const HTTP_REDIRECT_FLOOR = 300;

	private const HTTP_CLIENT_ERROR_FLOOR = 400;

	private const HTTP_TOO_MANY_REQUESTS = 429;

	private const HTTP_SERVER_ERROR_FLOOR = 500;

	/**
	 * HTTP status, 0 when no response was received.
	 *
	 * @var int
	 */
	private int $status_code;

	/**
	 * Whether Xalantis accepted the request.
	 *
	 * @var bool
	 */
	private bool $is_successful;

	/**
	 * Decoded "data" member of a successful response.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Stable machine-readable error code.
	 *
	 * @var string|null
	 */
	private ?string $error_code;

	/**
	 * Human-readable error message from Xalantis.
	 *
	 * @var string|null
	 */
	private ?string $error_message;

	/**
	 * Structured validation or domain error details from Xalantis.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $error_details;

	/**
	 * Delay requested by a rate limit, in seconds.
	 *
	 * @var int|null
	 */
	private ?int $retry_after_seconds;

	/**
	 * Builds a result. Use the named constructors instead.
	 *
	 * @param int                       $status_code         HTTP status, 0 when no response was received.
	 * @param bool                      $is_successful       Whether Xalantis accepted the request.
	 * @param mixed                     $data                Decoded payload.
	 * @param string|null               $error_code          Stable machine-readable error code.
	 * @param string|null               $error_message       Human-readable error message from Xalantis.
	 * @param array<string, mixed>|null $error_details       Structured validation or domain error details.
	 * @param int|null                  $retry_after_seconds Delay requested by a rate limit.
	 */
	private function __construct(
		int $status_code,
		bool $is_successful,
		$data,
		?string $error_code,
		?string $error_message,
		?array $error_details,
		?int $retry_after_seconds
	) {
		$this->status_code         = $status_code;
		$this->is_successful       = $is_successful;
		$this->data                = $data;
		$this->error_code          = $error_code;
		$this->error_message       = $error_message;
		$this->error_details       = $error_details;
		$this->retry_after_seconds = $retry_after_seconds;
	}

	/**
	 * Maps an HTTP response to a result.
	 *
	 * @param int      $status_code         HTTP status code.
	 * @param mixed    $decoded_body        JSON-decoded body (associative arrays).
	 * @param int|null $retry_after_seconds Parsed Retry-After header.
	 */
	public static function from_http_response( int $status_code, $decoded_body, ?int $retry_after_seconds ): self {
		if ( self::HTTP_NO_CONTENT === $status_code ) {
			return new self( $status_code, true, null, null, null, null, null );
		}

		if ( $status_code >= self::HTTP_REDIRECT_FLOOR && $status_code < self::HTTP_CLIENT_ERROR_FLOOR ) {
			return new self(
				$status_code,
				false,
				null,
				self::UNEXPECTED_REDIRECT_CODE,
				'Unexpected API redirect; verify the configured base URL.',
				null,
				$retry_after_seconds
			);
		}

		if ( ! is_array( $decoded_body ) || ! isset( $decoded_body['success'] ) || ! is_bool( $decoded_body['success'] ) ) {
			return new self( $status_code, false, null, self::INVALID_RESPONSE_CODE, null, null, $retry_after_seconds );
		}

		$is_http_success = $status_code >= 200 && $status_code < self::HTTP_REDIRECT_FLOOR;

		if ( $is_http_success && true === $decoded_body['success'] ) {
			return new self( $status_code, true, $decoded_body['data'] ?? null, null, null, null, null );
		}

		$error = isset( $decoded_body['error'] ) && is_array( $decoded_body['error'] ) ? $decoded_body['error'] : array();

		return new self(
			$status_code,
			false,
			null,
			isset( $error['code'] ) && is_string( $error['code'] ) ? $error['code'] : self::INVALID_RESPONSE_CODE,
			isset( $error['message'] ) && is_string( $error['message'] ) ? $error['message'] : null,
			isset( $error['details'] ) && is_array( $error['details'] ) ? $error['details'] : null,
			$retry_after_seconds
		);
	}

	/**
	 * Result for a request that never got an HTTP response (DNS, TLS, timeout).
	 *
	 * @param string $error_message Transport error message.
	 */
	public static function network_failure( string $error_message ): self {
		return new self( 0, false, null, self::NETWORK_ERROR_CODE, $error_message, null, null );
	}

	/**
	 * Whether Xalantis accepted the request.
	 */
	public function is_successful(): bool {
		return $this->is_successful;
	}

	/**
	 * Whether the same request may succeed later, so it is worth queueing.
	 */
	public function is_retryable(): bool {
		if ( $this->is_successful ) {
			return false;
		}

		return 0 === $this->status_code
			|| self::HTTP_TOO_MANY_REQUESTS === $this->status_code
			|| $this->status_code >= self::HTTP_SERVER_ERROR_FLOOR;
	}

	/**
	 * HTTP status code, 0 when no response was received.
	 */
	public function status_code(): int {
		return $this->status_code;
	}

	/**
	 * Decoded "data" member of a successful response.
	 *
	 * @return mixed
	 */
	public function data() {
		return $this->data;
	}

	/**
	 * Stable error code, for example API_KEY_INVALID or API_KEY_SCOPE_DENIED.
	 */
	public function error_code(): ?string {
		return $this->error_code;
	}

	/**
	 * Error message returned by Xalantis, never shown to site visitors.
	 */
	public function error_message(): ?string {
		return $this->error_message;
	}

	/**
	 * Structured error details returned by Xalantis (for example field validation errors).
	 *
	 * @return array<string, mixed>|null
	 */
	public function error_details(): ?array {
		return $this->error_details;
	}

	/**
	 * Delay requested by Xalantis before retrying, in seconds.
	 */
	public function retry_after_seconds(): ?int {
		return $this->retry_after_seconds;
	}
}
