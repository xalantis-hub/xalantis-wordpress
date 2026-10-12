<?php

namespace Xalantis\WordPress\Tests\Unit\Settings;

use Xalantis\WordPress\Settings\ApiKeyFormat;
use Xalantis\WordPress\Tests\TestCase;

final class ApiKeyFormatTest extends TestCase {

	private const VALID_API_KEY = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz0123Ab12';

	public function test_it_accepts_a_key_issued_by_xalantis(): void {
		$this->assertTrue( ApiKeyFormat::is_well_formed( self::VALID_API_KEY ) );
	}

	/**
	 * @dataProvider malformed_api_keys
	 */
	public function test_it_rejects_malformed_keys( string $malformed_api_key ): void {
		$this->assertFalse( ApiKeyFormat::is_well_formed( $malformed_api_key ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function malformed_api_keys(): array {
		return array(
			'empty'                => array( '' ),
			'prefix only'          => array( 'sk_live_' ),
			'too short'            => array( 'sk_live_abc123' ),
			'missing prefix'       => array( 'AbCdEfGhIjKlMnOpQrStUvWxYz012345' ),
			'surrounding spaces'   => array( ' ' . self::VALID_API_KEY . ' ' ),
			'special characters'   => array( 'sk_live_AbCdEfGhIjKlMnOp<script>' ),
			'trailing line break'  => array( self::VALID_API_KEY . "\n" ),
			'too long'             => array( 'sk_live_' . str_repeat( 'a', 129 ) ),
		);
	}

	public function test_it_masks_a_key_keeping_its_prefix_and_last_characters(): void {
		$this->assertSame( 'sk_live_••••Ab12', ApiKeyFormat::mask( self::VALID_API_KEY ) );
	}
}
