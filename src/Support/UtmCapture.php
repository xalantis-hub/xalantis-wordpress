<?php
/**
 * First-party marketing attribution reader (UTM parameters and click identifiers).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts sanitized UTM and click attribution stored by the client-side tracker or request parameters.
 *
 * Cookies are never set in PHP responses on public pages so full-page caches
 * (Varnish, Cloudflare, WP Rocket, LiteSpeed) remain completely unaffected.
 */
final class UtmCapture {

	public const COOKIE_NAME = 'xalantis_attribution';

	private const ALLOWED_KEYS = array(
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'gclid',
		'fbclid',
		'landing_page',
		'initial_referrer',
	);

	/**
	 * Extracts sanitized attribution parameters from explicit input or the first-party cookie.
	 *
	 * @param array<string, mixed> $explicit_values Values submitted directly with the form/REST request.
	 * @return array<string, string>
	 */
	public static function extract( array $explicit_values = array() ): array {
		$cookie_values = self::decode_cookie();
		$attribution   = array();

		foreach ( self::ALLOWED_KEYS as $key ) {
			$candidate = null;

			if ( isset( $explicit_values[ $key ] ) && is_string( $explicit_values[ $key ] ) ) {
				$candidate = $explicit_values[ $key ];
			} elseif ( isset( $cookie_values[ $key ] ) && is_string( $cookie_values[ $key ] ) ) {
				$candidate = $cookie_values[ $key ];
			}

			if ( null === $candidate ) {
				continue;
			}

			$sanitized = self::sanitize_field_value( $key, $candidate );

			if ( '' !== $sanitized ) {
				$attribution[ $key ] = $sanitized;
			}
		}

		return $attribution;
	}

	/**
	 * Formats attribution data as a concise summary block for CRM contact/deal notes or ticket context.
	 *
	 * @param array<string, string> $attribution Sanitized attribution map.
	 */
	public static function format_summary( array $attribution ): string {
		if ( array() === $attribution ) {
			return '';
		}

		$parts = array();

		foreach ( $attribution as $key => $value ) {
			$parts[] = $key . ': ' . $value;
		}

		return '[Attribution] ' . implode( ' | ', $parts );
	}

	/**
	 * Reads and decodes the JSON first-party cookie when present.
	 *
	 * @return array<string, mixed>
	 */
	private static function decode_cookie(): array {
		if ( ! isset( $_COOKIE[ self::COOKIE_NAME ] ) || ! is_string( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded first, each individual field is sanitized in sanitize_field_value().
		$raw_cookie = wp_unslash( $_COOKIE[ self::COOKIE_NAME ] );

		if ( strlen( $raw_cookie ) > 2048 ) {
			return array();
		}

		$decoded = json_decode( $raw_cookie, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Sanitizes an individual attribution value according to its type.
	 *
	 * @param string $key   Allowed attribution key.
	 * @param string $value Raw value.
	 */
	private static function sanitize_field_value( string $key, string $value ): string {
		if ( 'landing_page' === $key || 'initial_referrer' === $key ) {
			$clean_url = esc_url_raw( trim( $value ), array( 'http', 'https' ) );
			return substr( $clean_url, 0, 500 );
		}

		return substr( trim( sanitize_text_field( $value ) ), 0, 150 );
	}
}
