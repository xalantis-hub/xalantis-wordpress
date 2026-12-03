<?php

namespace Xalantis\WordPress\Tests\Unit\Frontend;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Frontend\SupportWidgetShortcode;
use Xalantis\WordPress\Tests\TestCase;

final class SupportWidgetShortcodeTest extends TestCase {

	/**
	 * Stored connection report option value.
	 *
	 * @var mixed
	 */
	private $stored_report = false;

	protected function setUp(): void {
		parent::setUp();

		$this->stored_report = false;

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );

		Functions\when( 'get_option' )->alias(
			function ( string $name ) {
				return ConnectionProbe::OPTION_NAME === $name ? $this->stored_report : false;
			}
		);
	}

	public function test_register_hooks_shortcode_and_block(): void {
		$shortcode = new SupportWidgetShortcode( new ConnectionProbe( 'https://www.acme.example' ) );

		Functions\expect( 'add_shortcode' )
			->once()
			->with( SupportWidgetShortcode::SHORTCODE_TAG, array( $shortcode, 'render' ) );
		Actions\expectAdded( 'init' )
			->once()
			->with( array( $shortcode, 'register_block' ) );

		$shortcode->register();
	}

	public function test_it_renders_nothing_when_the_widget_is_not_embeddable(): void {
		$shortcode = new SupportWidgetShortcode( new ConnectionProbe( 'https://www.acme.example' ) );

		self::assertSame( '', $shortcode->render() );

		$this->stored_report = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'Site WordPress',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array(),
				'expires_at' => null,
			),
			'modules'        => array( 'service-desk' ),
			'support_widget' => array(
				'available'      => true,
				'public_slug'    => 'acme',
				'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
				'origin_allowed' => false,
			),
			'site_origin'    => 'https://www.acme.example',
		);

		self::assertSame( '', $shortcode->render() );
	}

	public function test_it_renders_the_canonical_iframe_when_embeddable(): void {
		$this->stored_report = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'Site WordPress',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array(),
				'expires_at' => null,
			),
			'modules'        => array( 'service-desk' ),
			'support_widget' => array(
				'available'      => true,
				'public_slug'    => 'acme',
				'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
				'origin_allowed' => true,
			),
			'site_origin'    => 'https://www.acme.example',
		);

		$shortcode = new SupportWidgetShortcode( new ConnectionProbe( 'https://www.acme.example' ) );

		self::assertSame(
			'<iframe title="Support" src="https://xalantis.com/o/acme/support/widget" width="380" height="680" loading="lazy" style="border:0;border-radius:12px;max-width:100%"></iframe>',
			$shortcode->render()
		);

		self::assertSame(
			'<iframe title="Aide" src="https://xalantis.com/o/acme/support/widget?locale=fr" width="420" height="720" loading="lazy" style="border:0;border-radius:12px;max-width:100%"></iframe>',
			$shortcode->render(
				array(
					'title'  => 'Aide',
					'width'  => '420',
					'height' => '720',
					'locale' => 'fr',
					'src'    => 'https://evil.example.com',
				)
			)
		);
	}
}
