<?php
/**
 * Symmetric encryption of secrets stored in the WordPress database.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts secrets at rest with libsodium (bundled with PHP or polyfilled by WordPress core).
 *
 * The key derives from the site salts defined in wp-config.php, which live
 * outside the database. A leaked database dump or backup therefore does not
 * reveal the Xalantis API key. This is defence in depth: an attacker with
 * file system access can still read wp-config.php, which is why the API key
 * must also be restricted to the narrowest scopes on the Xalantis side.
 */
final class SecretBox {

	private const PAYLOAD_VERSION_PREFIX = 'v1:';

	private const KEY_DERIVATION_CONTEXT = 'xalantis-wordpress-secret-box';

	/**
	 * Raw 32-byte encryption key.
	 *
	 * @var string
	 */
	private string $encryption_key;

	/**
	 * Builds a box from arbitrary key material.
	 *
	 * @param string $key_material Secret material, at least 32 bytes long.
	 *
	 * @throws \InvalidArgumentException When the key material is too short.
	 */
	public function __construct( string $key_material ) {
		self::ensure_sodium_is_available();

		if ( strlen( $key_material ) < SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) {
			throw new \InvalidArgumentException( 'The key material must be at least 32 bytes long.' );
		}

		$this->encryption_key = sodium_crypto_generichash(
			self::KEY_DERIVATION_CONTEXT . '|' . $key_material,
			'',
			SODIUM_CRYPTO_SECRETBOX_KEYBYTES
		);
	}

	/**
	 * Loads the sodium_compat polyfill shipped with WordPress when the sodium extension is missing.
	 *
	 * Some shared hosts compile PHP without ext-sodium. WordPress core only
	 * loads its polyfill on demand, exactly like this (see verify_file_signature()).
	 */
	private static function ensure_sodium_is_available(): void {
		if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' ) ) {
			return;
		}

		require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
	}

	/**
	 * Builds a box keyed by the authentication salts of the current site.
	 */
	public static function from_wordpress_salts(): self {
		self::ensure_sodium_is_available();

		$salt_material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );

		if ( strlen( $salt_material ) < SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) {
			$salt_material = sodium_crypto_generichash(
				ABSPATH . '|' . $salt_material,
				'',
				SODIUM_CRYPTO_SECRETBOX_KEYBYTES
			);
		}

		return new self( $salt_material );
	}

	/**
	 * Encrypts and authenticates a secret.
	 *
	 * @param string $plaintext Secret to protect.
	 */
	public function encrypt( string $plaintext ): string {
		$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, $this->encryption_key );

		return self::PAYLOAD_VERSION_PREFIX . base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage of ciphertext, not obfuscation.
	}

	/**
	 * Decrypts a payload produced by encrypt().
	 *
	 * Returns null when the payload is malformed, was tampered with, or was
	 * encrypted with other salts (for example after the salts were rotated).
	 *
	 * @param string $payload Encrypted payload.
	 */
	public function decrypt( string $payload ): ?string {
		if ( 0 !== strpos( $payload, self::PAYLOAD_VERSION_PREFIX ) ) {
			return null;
		}

		$decoded_payload = base64_decode( substr( $payload, strlen( self::PAYLOAD_VERSION_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe storage of ciphertext, not obfuscation.
		$minimum_length  = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;

		if ( false === $decoded_payload || strlen( $decoded_payload ) < $minimum_length ) {
			return null;
		}

		$nonce      = substr( $decoded_payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $decoded_payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $this->encryption_key );

		return false === $plaintext ? null : $plaintext;
	}
}
