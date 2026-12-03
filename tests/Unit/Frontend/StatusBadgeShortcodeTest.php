<?php

namespace Xalantis\WordPress\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Frontend\StatusBadgeShortcode;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class StatusBadgeShortcodeTest extends TestCase {

	/**
	 * In-memory transients map.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * In-memory options map.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->transients = array();
		$this->options    = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $val ): string {
				return trim( strip_tags( $val ) );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $name, $default_value = false ) {
				return $this->options[ $name ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( string $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	public function test_it_renders_operational_badge_using_startup_public_slug(): void {
		$settings = new SiteSettings();
		$settings->update( array( 'public_slug' => 'atelier-naya' ) );

		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '{"global":{"status":"operational","label":"Tous les services fonctionnent"}}',
			)
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"global":{"status":"operational","label":"Tous les services fonctionnent"}}' );

		$badge = new StatusBadgeShortcode( new ConnectionProbe( 'https://www.acme.example/' ), $settings, 'https://xalantis.com' );
		$html  = $badge->render();

		self::assertStringContainsString( 'xalantis-status-operational', $html );
		self::assertStringContainsString( 'https://xalantis.com/o/atelier-naya/status', $html );
		self::assertStringContainsString( 'Tous les services fonctionnent', $html );
	}
}
