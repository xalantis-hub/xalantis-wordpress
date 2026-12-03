<?php
/**
 * Privacy-preserving rate limiter for public endpoints.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Throttles anonymous submissions per hashed IP address without storing raw PII.
 */
final class ClientIpRateLimiter {

	private const TRANSIENT_PREFIX = 'xalantis_rl_';

	/**
	 * Checks and increments the counter for a bucket and current visitor IP.
	 *
	 * @param string $bucket         Logical action identifier (for example "newsletter").
	 * @param int    $max_attempts   Maximum requests allowed within the window.
	 * @param int    $window_seconds Window duration in seconds.
	 * @return bool True when the request is allowed, false when throttled.
	 */
	public function allow( string $bucket, int $max_attempts = 10, int $window_seconds = 60 ): bool {
		$key     = $this->transient_key( $bucket );
		$current = get_transient( $key );
		$count   = is_numeric( $current ) ? (int) $current : 0;

		if ( $count >= $max_attempts ) {
			return false;
		}

		set_transient( $key, $count + 1, max( 1, $window_seconds ) );

		return true;
	}

	/**
	 * Builds a short deterministic transient key from the bucket and hashed remote IP.
	 *
	 * @param string $bucket Logical action identifier.
	 */
	private function transient_key( string $bucket ): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: 'unknown';

		$digest = substr( hash_hmac( 'sha256', $bucket . '|' . $remote_addr, wp_salt( 'auth' ) ), 0, 28 );

		return self::TRANSIENT_PREFIX . $digest;
	}
}
