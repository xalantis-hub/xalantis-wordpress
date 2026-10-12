<?php
/**
 * Validation of Xalantis API key strings.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the shape of an API key before it is stored or sent.
 *
 * Xalantis issues keys such as "sk_live_" followed by 32 alphanumeric
 * characters. The check stays slightly lenient on the environment segment and
 * length so that a future key generation does not break existing sites.
 */
final class ApiKeyFormat {

	private const PATTERN = '/^sk_[a-z]+_[A-Za-z0-9]{16,128}\z/';

	private const VISIBLE_SUFFIX_LENGTH = 4;

	/**
	 * Tells whether a string looks like a Xalantis API key.
	 *
	 * @param string $api_key Candidate key.
	 */
	public static function is_well_formed( string $api_key ): bool {
		return 1 === preg_match( self::PATTERN, $api_key );
	}

	/**
	 * Masks a key for display, keeping its environment prefix and last characters.
	 *
	 * Example: "sk_live_" . str_repeat( "x", 28 ) . "Ab12" becomes "sk_live_••••Ab12".
	 *
	 * @param string $api_key Well-formed API key.
	 */
	public static function mask( string $api_key ): string {
		$environment_prefix_end = strpos( $api_key, '_', 3 );
		$environment_prefix     = false === $environment_prefix_end ? '' : substr( $api_key, 0, $environment_prefix_end + 1 );

		return $environment_prefix . '••••' . substr( $api_key, -self::VISIBLE_SUFFIX_LENGTH );
	}
}
