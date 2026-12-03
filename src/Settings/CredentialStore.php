<?php
/**
 * Storage of the Xalantis API key and HMAC secrets.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Settings;

use Xalantis\WordPress\Security\SecretBox;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for secrets used by the plugin (API key, Live Chat HMAC, inbound webhook secret).
 *
 * Precedence: constants in wp-config.php (recommended, keeps secrets out of the database),
 * then the libsodium-encrypted options saved from the settings screen.
 */
final class CredentialStore {

	public const OPTION_NAME = 'xalantis_api_key';

	public const LIVECHAT_HMAC_OPTION_NAME = 'xalantis_livechat_hmac_secret';

	public const WEBHOOK_SECRET_OPTION_NAME = 'xalantis_webhook_secret';

	public const STATUS_MISSING = 'missing';

	public const STATUS_STORED = 'stored';

	public const STATUS_CONSTANT = 'constant';

	public const STATUS_UNREADABLE = 'unreadable';

	private const MIN_HMAC_SECRET_LENGTH = 16;

	private const MAX_HMAC_SECRET_LENGTH = 256;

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
	 * Value of the XALANTIS_LIVECHAT_HMAC_SECRET constant, if defined.
	 *
	 * @var mixed
	 */
	private $constant_livechat_hmac_secret;

	/**
	 * Value of the XALANTIS_WEBHOOK_SECRET constant, if defined.
	 *
	 * @var mixed
	 */
	private $constant_webhook_secret;

	/**
	 * Builds the store.
	 *
	 * @param SecretBox $secret_box                    Encryption used for the database copy.
	 * @param mixed     $constant_api_key              Value of XALANTIS_API_KEY, or null.
	 * @param mixed     $constant_livechat_hmac_secret Value of XALANTIS_LIVECHAT_HMAC_SECRET, or null.
	 * @param mixed     $constant_webhook_secret       Value of XALANTIS_WEBHOOK_SECRET, or null.
	 */
	public function __construct(
		SecretBox $secret_box,
		$constant_api_key,
		$constant_livechat_hmac_secret = null,
		$constant_webhook_secret = null
	) {
		$this->secret_box                    = $secret_box;
		$this->constant_api_key              = $constant_api_key;
		$this->constant_livechat_hmac_secret = $constant_livechat_hmac_secret;
		$this->constant_webhook_secret       = $constant_webhook_secret;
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

	/**
	 * Returns the Live Chat visitor verification HMAC secret, or null.
	 */
	public function livechat_hmac_secret(): ?string {
		return $this->read_hmac_secret( $this->constant_livechat_hmac_secret, self::LIVECHAT_HMAC_OPTION_NAME );
	}

	/**
	 * Status of the Live Chat HMAC secret (STATUS_MISSING, STATUS_STORED, STATUS_CONSTANT, STATUS_UNREADABLE).
	 */
	public function livechat_hmac_status(): string {
		return $this->hmac_secret_status( $this->constant_livechat_hmac_secret, self::LIVECHAT_HMAC_OPTION_NAME );
	}

	/**
	 * Encrypts and saves the Live Chat HMAC secret.
	 *
	 * @param string $secret Shared HMAC secret from Xalantis Live Chat settings.
	 * @throws \InvalidArgumentException When the secret length is invalid.
	 */
	public function save_livechat_hmac_secret( string $secret ): void {
		$this->save_hmac_secret( self::LIVECHAT_HMAC_OPTION_NAME, $secret );
	}

	/**
	 * Removes the stored Live Chat HMAC secret.
	 */
	public function delete_livechat_hmac_secret(): void {
		delete_option( self::LIVECHAT_HMAC_OPTION_NAME );
	}

	/**
	 * Returns the inbound Xalantis webhook signing secret, or null.
	 */
	public function webhook_secret(): ?string {
		return $this->read_hmac_secret( $this->constant_webhook_secret, self::WEBHOOK_SECRET_OPTION_NAME );
	}

	/**
	 * Status of the inbound webhook secret.
	 */
	public function webhook_secret_status(): string {
		return $this->hmac_secret_status( $this->constant_webhook_secret, self::WEBHOOK_SECRET_OPTION_NAME );
	}

	/**
	 * Encrypts and saves the inbound webhook signing secret.
	 *
	 * @param string $secret Shared webhook secret from Xalantis Developers > Webhooks.
	 * @throws \InvalidArgumentException When the secret length is invalid.
	 */
	public function save_webhook_secret( string $secret ): void {
		$this->save_hmac_secret( self::WEBHOOK_SECRET_OPTION_NAME, $secret );
	}

	/**
	 * Removes the stored inbound webhook signing secret.
	 */
	public function delete_webhook_secret(): void {
		delete_option( self::WEBHOOK_SECRET_OPTION_NAME );
	}

	/**
	 * Checks whether a shared HMAC secret string has an acceptable length.
	 *
	 * @param mixed $secret Candidate secret.
	 */
	public static function is_valid_hmac_secret( $secret ): bool {
		if ( ! is_string( $secret ) ) {
			return false;
		}

		$trimmed = trim( $secret );
		$length  = strlen( $trimmed );

		return $length >= self::MIN_HMAC_SECRET_LENGTH && $length <= self::MAX_HMAC_SECRET_LENGTH;
	}

	/**
	 * Reads a secret from its optional constant or encrypted option.
	 *
	 * @param mixed  $constant_value Constant value or null.
	 * @param string $option_name    WordPress option name.
	 */
	private function read_hmac_secret( $constant_value, string $option_name ): ?string {
		if ( self::is_valid_hmac_secret( $constant_value ) && is_string( $constant_value ) ) {
			return trim( $constant_value );
		}

		$encrypted = get_option( $option_name );

		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return null;
		}

		$decrypted = $this->secret_box->decrypt( $encrypted );

		return null !== $decrypted && self::is_valid_hmac_secret( $decrypted ) ? $decrypted : null;
	}

	/**
	 * Computes the status of a secondary secret.
	 *
	 * @param mixed  $constant_value Constant value or null.
	 * @param string $option_name    WordPress option name.
	 */
	private function hmac_secret_status( $constant_value, string $option_name ): string {
		if ( self::is_valid_hmac_secret( $constant_value ) ) {
			return self::STATUS_CONSTANT;
		}

		if ( false === get_option( $option_name ) ) {
			return self::STATUS_MISSING;
		}

		return null === $this->read_hmac_secret( null, $option_name ) ? self::STATUS_UNREADABLE : self::STATUS_STORED;
	}

	/**
	 * Encrypts and stores a secondary HMAC secret.
	 *
	 * @param string $option_name WordPress option name.
	 * @param string $secret      Secret to store.
	 * @throws \InvalidArgumentException When the secret length is invalid.
	 */
	private function save_hmac_secret( string $option_name, string $secret ): void {
		$trimmed = trim( $secret );

		if ( ! self::is_valid_hmac_secret( $trimmed ) ) {
			throw new \InvalidArgumentException( 'The secret must be between 16 and 256 bytes long.' );
		}

		update_option( $option_name, $this->secret_box->encrypt( $trimmed ), false );
	}
}
