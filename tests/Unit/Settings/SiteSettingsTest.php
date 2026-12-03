<?php

namespace Xalantis\WordPress\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class SiteSettingsTest extends TestCase {

	/**
	 * In-memory options map.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $val ): string {
				return trim( strip_tags( $val ) );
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
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	public function test_it_sanitizes_public_slug_livechat_and_bridges(): void {
		$settings = new SiteSettings();
		$settings->update(
			array(
				'public_slug'             => 'Atelier-Naya',
				'livechat_enabled'        => true,
				'livechat_website_token'  => 'tok_ValidLiveChatToken123',
				'livechat_position'       => 'left',
				'livechat_style'          => 'pill',
				'livechat_excluded_paths' => "checkout\n/mon-compte",
				'form_bridges_enabled'    => array( 'cf7', 'elementor', 'unknown_plugin' ),
			)
		);

		self::assertSame( 'atelier-naya', $settings->public_slug() );
		self::assertTrue( $settings->is_livechat_active() );
		self::assertTrue( $settings->is_form_bridge_enabled( 'cf7' ) );
		self::assertTrue( $settings->is_form_bridge_enabled( 'elementor' ) );
		self::assertFalse( $settings->is_form_bridge_enabled( 'unknown_plugin' ) );
		self::assertSame( "/checkout\n/mon-compte", $settings->all()['livechat_excluded_paths'] );
	}

	public function test_it_enforces_ssrf_protection_on_woocommerce_automation_webhook_url(): void {
		$valid_url = 'https://xalantis.com/webhooks/automations/a1b2c3d4-e5f6-4890-abcd-ef1234567890/' . str_repeat( 'A', 48 );

		$sanitized_ok = SiteSettings::sanitize(
			array( 'woocommerce_automation_webhook_url' => $valid_url ),
			'https://xalantis.com'
		);
		self::assertSame( $valid_url, $sanitized_ok['woocommerce_automation_webhook_url'] );

		$sanitized_ssrf = SiteSettings::sanitize(
			array( 'woocommerce_automation_webhook_url' => 'http://169.254.169.254/webhooks/automations/a1b2c3d4-e5f6-4890-abcd-ef1234567890/' . str_repeat( 'A', 48 ) ),
			'https://xalantis.com'
		);
		self::assertSame( '', $sanitized_ssrf['woocommerce_automation_webhook_url'] );
	}

	public function test_it_sanitizes_woocommerce_finance_settings(): void {
		$sanitized = SiteSettings::sanitize(
			array(
				'woocommerce_sync_finance'           => '1',
				'woocommerce_finance_payment_method' => 'mobile_money',
				'woocommerce_finance_tax_code'       => 'tvab',
				'woocommerce_finance_wallet_uuid'    => 'A1B2C3D4-E5F6-4890-ABCD-EF1234567890',
			)
		);

		self::assertTrue( $sanitized['woocommerce_sync_finance'] );
		self::assertSame( 'mobile_money', $sanitized['woocommerce_finance_payment_method'] );
		self::assertSame( 'TVAB', $sanitized['woocommerce_finance_tax_code'] );
		self::assertSame( 'a1b2c3d4-e5f6-4890-abcd-ef1234567890', $sanitized['woocommerce_finance_wallet_uuid'] );

		$invalid = SiteSettings::sanitize(
			array(
				'woocommerce_finance_payment_method' => 'crypto',
				'woocommerce_finance_tax_code'       => 'INVALID_CODE',
				'woocommerce_finance_wallet_uuid'    => 'not-a-uuid',
			)
		);

		self::assertSame( 'card', $invalid['woocommerce_finance_payment_method'] );
		self::assertSame( '', $invalid['woocommerce_finance_tax_code'] );
		self::assertSame( '', $invalid['woocommerce_finance_wallet_uuid'] );
	}
}
