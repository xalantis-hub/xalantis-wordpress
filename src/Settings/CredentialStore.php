<?php
/**
 * Storage of the Xalantis API key.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Settings;

use Xalantis\WordPress\Security\SecretBox;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the API key used by the plugin.
 *
 * Precedence: the XALANTIS_API_KEY constant in wp-config.php (recommended,
 * keeps the secret out of the database), then the encrypted option saved from
 * the settings screen.
 */
final class CredentialStore {

	public const OPTION_NAME = 'xalantis_api_key';

	public const STATUS_MISSING = 'missing';

	public const STATUS_STORED = 'stored';

	public const STATUS_CONSTANT = 'constant';

	public const STATUS_UNREADABLE = 'unreadable';

	/**
	 * Encryption used for the database copy.
	 *
	 * @var SecretBox
	 */
	private SecretBox $secret_box;

	/**
	 * Value of the XALANTIS_API_KEY constant, if defined.
	 *
	 * @var mixed
	 */
	private $constant_api_key;

	/**
	 * Builds the store.
	 *
	 * @param SecretBox $secret_box       Encryption used for the database copy.
	 * @param mixed     $constant_api_key Value of the XALANTIS_API_KEY constant, or null.
	 */
	public function __construct( SecretBox $secret_box, $constant_api_key ) {
		$this->secret_box       = $secret_box;
		$this->constant_api_key = $constant_api_key;
	}

	/**
	 * Returns the usable API key, or null when none is configured or readable.
	 */
	public function api_key(): ?string {
		if ( $this->is_defined_by_constant() ) {
			return (string) $this->constant_api_key;
		}

		$encrypted_api_key = get_option( self::OPTION_NAME );

		if ( ! is_string( $encrypted_api_key ) || '' === $encrypted_api_key ) {
			return null;
		}

		$api_key = $this->secret_box->decrypt( $encrypted_api_key );

		return null !== $api_key && ApiKeyFormat::is_well_formed( $api_key ) ? $api_key : null;
	}

	/**
	 * Describes where the API key comes from, for the settings screen.
	 *
	 * @return string One of the STATUS_* constants.
	 */
	public function status(): string {
		if ( $this->is_defined_by_constant() ) {
			return self::STATUS_CONSTANT;
		}

		if ( false === get_option( self::OPTION_NAME ) ) {
			return self::STATUS_MISSING;
		}

		return null === $this->api_key() ? self::STATUS_UNREADABLE : self::STATUS_STORED;
	}

	/**
	 * Masked version of the active key, safe to display.
	 */
	public function masked_api_key(): ?string {
		$api_key = $this->api_key();

		return null === $api_key ? null : ApiKeyFormat::mask( $api_key );
	}

	/**
	 * Encrypts and saves a key entered on the settings screen.
	 *
	 * The option is not autoloaded: it is only read when the plugin calls Xalantis.
	 *
	 * @param string $api_key Well-formed API key.
	 *
	 * @throws \InvalidArgumentException When the key is malformed.
	 */
	public function save_api_key( string $api_key ): void {
		if ( ! ApiKeyFormat::is_well_formed( $api_key ) ) {
			throw new \InvalidArgumentException( 'The API key is malformed.' );
		}

		update_option( self::OPTION_NAME, $this->secret_box->encrypt( $api_key ), false );
	}

	/**
	 * Removes the key saved in the database. A constant, if any, stays active.
	 */
	public function delete_api_key(): void {
		delete_option( self::OPTION_NAME );
	}

	/**
	 * Tells whether wp-config.php provides a usable key.
	 */
	public function is_defined_by_constant(): bool {
		return is_string( $this->constant_api_key ) && ApiKeyFormat::is_well_formed( $this->constant_api_key );
	}
}
