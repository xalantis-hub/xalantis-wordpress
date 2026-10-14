<?php

namespace Xalantis\WordPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Tests\TestCase;

final class SecretBoxTest extends TestCase {

	private const KEY_MATERIAL = 'auth-salt-of-the-site-with-enough-entropy-0123456789';

	public function test_it_round_trips_a_secret(): void {
		$secret_box = new SecretBox( self::KEY_MATERIAL );

		$this->assertSame( 'sk_live_secret', $secret_box->decrypt( $secret_box->encrypt( 'sk_live_secret' ) ) );
		$this->assertSame( '', $secret_box->decrypt( $secret_box->encrypt( '' ) ) );
	}

	public function test_it_builds_from_wordpress_salts_even_when_salts_are_empty(): void {
		Functions\when( 'wp_salt' )->justReturn( '' );

		$secret_box = SecretBox::from_wordpress_salts();

		$this->assertSame( 'sk_live_secret', $secret_box->decrypt( $secret_box->encrypt( 'sk_live_secret' ) ) );
	}

	public function test_the_stored_payload_never_contains_the_secret(): void {
		$payload = ( new SecretBox( self::KEY_MATERIAL ) )->encrypt( 'sk_live_secret' );

		$this->assertStringStartsWith( 'v1:', $payload );
		$this->assertStringNotContainsString( 'sk_live_secret', $payload );
	}

	public function test_two_encryptions_of_the_same_secret_differ(): void {
		$secret_box = new SecretBox( self::KEY_MATERIAL );

		$this->assertNotSame( $secret_box->encrypt( 'sk_live_secret' ), $secret_box->encrypt( 'sk_live_secret' ) );
	}

	public function test_it_cannot_decrypt_after_the_salts_changed(): void {
		$payload = ( new SecretBox( self::KEY_MATERIAL ) )->encrypt( 'sk_live_secret' );

		$this->assertNull( ( new SecretBox( self::KEY_MATERIAL . '-rotated' ) )->decrypt( $payload ) );
	}

	public function test_it_rejects_a_tampered_payload(): void {
		$secret_box = new SecretBox( self::KEY_MATERIAL );
		$payload    = $secret_box->encrypt( 'sk_live_secret' );
		$raw        = base64_decode( substr( $payload, 3 ), true );
		$tampered   = 'v1:' . base64_encode( substr( $raw, 0, -1 ) . chr( ord( substr( $raw, -1 ) ) ^ 1 ) );

		$this->assertNull( $secret_box->decrypt( $tampered ) );
	}

	/**
	 * @dataProvider malformed_payloads
	 */
	public function test_it_rejects_malformed_payloads( string $malformed_payload ): void {
		$this->assertNull( ( new SecretBox( self::KEY_MATERIAL ) )->decrypt( $malformed_payload ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function malformed_payloads(): array {
		return array(
			'empty'                => array( '' ),
			'plain text key'       => array( 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz012345' ),
			'unknown version'      => array( 'v2:AAAA' ),
			'invalid base64'       => array( 'v1:@@@' ),
			'shorter than a nonce' => array( 'v1:' . base64_encode( 'short' ) ),
		);
	}

	public function test_it_refuses_weak_key_material(): void {
		$this->expectException( \InvalidArgumentException::class );

		new SecretBox( 'too-short' );
	}
}
