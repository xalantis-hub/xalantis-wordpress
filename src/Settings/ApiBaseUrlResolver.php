<?php
/**
 * Resolves the Xalantis API base URL.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which Xalantis instance the plugin talks to.
 *
 * End users always reach the production platform. Developers may point the
 * plugin to a local or staging instance with the XALANTIS_API_BASE_URL
 * constant in wp-config.php. Plain HTTP is only accepted for local hosts so
 * that an API key is never sent in clear text over the internet.
 */
final class ApiBaseUrlResolver {

	public const DEFAULT_API_BASE_URL = 'https://xalantis.com';

	private const LOCAL_HOST_SUFFIXES = array( '.test', '.localhost' );

	private const LOCAL_HOSTS = array( 'localhost', '127.0.0.1', '[::1]' );

	/**
	 * Returns the configured URL when it is acceptable, the production URL otherwise.
	 *
	 * @param mixed $configured_url Value of the XALANTIS_API_BASE_URL constant, if defined.
	 */
	public static function resolve( $configured_url ): string {
		if ( ! is_string( $configured_url ) || ! self::is_acceptable( $configured_url ) ) {
			return self::DEFAULT_API_BASE_URL;
		}

		return rtrim( $configured_url, '/' );
	}

	/**
	 * Accepts root HTTPS URLs without credentials, path, query or fragment, and HTTP for local hosts only.
	 *
	 * @param string $url Candidate base URL.
	 */
	public static function is_acceptable( string $url ): bool {
		$url_parts = wp_parse_url( $url );

		if ( ! is_array( $url_parts ) || empty( $url_parts['scheme'] ) || empty( $url_parts['host'] ) ) {
			return false;
		}

		if ( isset( $url_parts['user'] ) || isset( $url_parts['pass'] ) || isset( $url_parts['query'] ) || isset( $url_parts['fragment'] ) ) {
			return false;
		}

		if ( isset( $url_parts['path'] ) && '' !== $url_parts['path'] && '/' !== $url_parts['path'] ) {
			return false;
		}

		$scheme = strtolower( $url_parts['scheme'] );

		if ( 'https' === $scheme ) {
			return true;
		}

		return 'http' === $scheme && self::is_local_host( strtolower( $url_parts['host'] ) );
	}

	/**
	 * Tells whether a host name designates the developer machine.
	 *
	 * @param string $host Lower-cased host name.
	 */
	private static function is_local_host( string $host ): bool {
		if ( in_array( $host, self::LOCAL_HOSTS, true ) ) {
			return true;
		}

		foreach ( self::LOCAL_HOST_SUFFIXES as $local_suffix ) {
			if ( substr( $host, -strlen( $local_suffix ) ) === $local_suffix ) {
				return true;
			}
		}

		return false;
	}
}
