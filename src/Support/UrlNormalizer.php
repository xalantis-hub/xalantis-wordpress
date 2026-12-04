<?php
/**
 * Normalization of local WordPress URLs for API payloads and redirects.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Ensures URLs sent to Xalantis or used for redirects are safe, absolute HTTP(S) URLs.
 */
final class UrlNormalizer {

	private const STRIPPED_QUERY_ARGS = array(
		'xalantis_newsletter',
		'xalantis_contact',
		'xalantis_ticket_created',
	);

	/**
	 * Resolves a candidate URL or relative path (such as _wp_http_referer) into an absolute site URL.
	 *
	 * WordPress wp_nonce_field() populates _wp_http_referer with a relative path
	 * (for example "/newsletter/"), which wp_get_referer() returns as-is. Xalantis
	 * validates source URLs with url:http,https, so relative paths must be anchored
	 * to home_url() before transmission.
	 *
	 * @param mixed  $candidate Raw URL or relative path.
	 * @param string $fallback  Fallback absolute URL (typically home_url( '/' )).
	 */
	public static function absolute_local_url( $candidate, string $fallback ): string {
		$resolved_fallback = self::ensure_http_scheme( $fallback );

		if ( ! is_string( $candidate ) ) {
			return $resolved_fallback;
		}

		$trimmed = trim( $candidate );

		if ( '' === $trimmed ) {
			return $resolved_fallback;
		}

		if ( 0 === strpos( $trimmed, '/' ) && 0 !== strpos( $trimmed, '//' ) ) {
			$trimmed = home_url( $trimmed );
		}

		$parts     = wp_parse_url( $trimmed );
		$home_info = wp_parse_url( $resolved_fallback );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $resolved_fallback;
		}

		$scheme = strtolower( (string) $parts['scheme'] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return $resolved_fallback;
		}

		if ( is_array( $home_info ) && ! empty( $home_info['host'] ) ) {
			if ( strtolower( (string) $parts['host'] ) !== strtolower( (string) $home_info['host'] ) ) {
				return $resolved_fallback;
			}
		}

		return self::strip_query_args( $trimmed, $parts );
	}

	/**
	 * Removes internal status query arguments from a validated URL using pure PHP.
	 *
	 * @param string               $url   Validated URL.
	 * @param array<string, mixed> $parts Parsed URL components.
	 */
	private static function strip_query_args( string $url, array $parts ): string {
		if ( empty( $parts['query'] ) || ! is_string( $parts['query'] ) ) {
			return $url;
		}

		$query_vars = array();
		parse_str( $parts['query'], $query_vars );

		foreach ( self::STRIPPED_QUERY_ARGS as $arg ) {
			unset( $query_vars[ $arg ] );
		}

		$base = strtolower( (string) $parts['scheme'] ) . '://' . (string) $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$base .= ':' . (int) $parts['port'];
		}
		$base .= isset( $parts['path'] ) && is_string( $parts['path'] ) ? $parts['path'] : '/';

		if ( array() !== $query_vars ) {
			$base .= '?' . http_build_query( $query_vars, '', '&', PHP_QUERY_RFC3986 );
		}

		if ( ! empty( $parts['fragment'] ) && is_string( $parts['fragment'] ) ) {
			$base .= '#' . $parts['fragment'];
		}

		return $base;
	}

	/**
	 * Guarantees the fallback itself is a valid http(s) URL.
	 *
	 * @param string $url Candidate fallback URL.
	 */
	private static function ensure_http_scheme( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( is_array( $parts ) && ! empty( $parts['scheme'] ) && ! empty( $parts['host'] ) ) {
			$scheme = strtolower( (string) $parts['scheme'] );
			if ( 'http' === $scheme || 'https' === $scheme ) {
				return $url;
			}
		}

		if ( function_exists( 'home_url' ) ) {
			$home       = home_url( '/' );
			$home_parts = wp_parse_url( $home );

			if ( is_array( $home_parts ) && ! empty( $home_parts['scheme'] ) && ! empty( $home_parts['host'] ) ) {
				$home_scheme = strtolower( (string) $home_parts['scheme'] );
				if ( 'http' === $home_scheme || 'https' === $home_scheme ) {
					return $home;
				}
			}
		}

		return 'https://example.invalid/';
	}
}
