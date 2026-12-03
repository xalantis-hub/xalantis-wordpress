<?php

namespace Xalantis\WordPress\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Frontend\LiveChatInjector;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class LiveChatInjectorTest extends TestCase {

	/**
	 * In-memory options store.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();
		$_SERVER       = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $val ): string {
				return trim( strip_tags( $val ) );
			}
		);
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_embed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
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
	}

	public function test_it_outputs_nothing_when_livechat_is_disabled(): void {
		$settings = new SiteSettings();
		$store    = new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), null );
		$injector = new LiveChatInjector( $settings, $store, 'https://xalantis.com' );

		self::assertSame( '', $injector->build_inline_bootstrap() );
	}

	public function test_it_enqueues_sdk_with_options_and_respects_excluded_paths_and_consent(): void {
		$settings = new SiteSettings();
		$settings->update(
			array(
				'livechat_enabled'         => true,
				'livechat_website_token'   => 'tok_AtelierNayaLiveChat99',
				'livechat_position'        => 'left',
				'livechat_style'           => 'pill',
				'livechat_label'           => 'Parler à un conseiller',
				'livechat_respect_consent' => true,
				'livechat_excluded_paths'  => '/checkout',
			)
		);
		$store    = new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), null );
		$injector = new LiveChatInjector( $settings, $store, 'https://xalantis.com' );

		$_SERVER['REQUEST_URI'] = '/boutique/';
		$inline                 = $injector->build_inline_bootstrap();

		self::assertSame( 'https://xalantis.com/sdk/livechat.js', $injector->sdk_url() );
		self::assertStringContainsString( 'tok_AtelierNayaLiveChat99', $inline );
		self::assertStringContainsString( '"presence":false', $inline );

		$_SERVER['REQUEST_URI'] = '/checkout/pay/';
		self::assertSame( '', $injector->build_inline_bootstrap() );
	}
}
