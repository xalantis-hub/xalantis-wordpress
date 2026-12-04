<?php

namespace Xalantis\WordPress\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use Closure;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Frontend\BookingEmbed;
use Xalantis\WordPress\Frontend\EventsShortcode;
use Xalantis\WordPress\Frontend\JobsShortcode;
use Xalantis\WordPress\Frontend\KnowledgeShortcode;
use Xalantis\WordPress\Frontend\XalantisFormEmbed;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class PublicSurfacesShortcodesTest extends TestCase {

	/**
	 * In-memory options map.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * In-memory transients map.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options    = array();
		$this->transients = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'get_locale' )->justReturn( '' );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'rest_url' )->justReturn( 'https://www.acme.example/wp-json/xalantis/v1/kb/search' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $val ): string {
				return trim( strip_tags( $val ) );
			}
		);
		Functions\when( 'sanitize_textarea_field' )->alias(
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
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	public function test_xalantis_form_embed_and_url_handler_render_canonical_iframe(): void {
		$embed = new XalantisFormEmbed( 'https://xalantis.com' );

		self::assertStringContainsString(
			'src="https://xalantis.com/f/enquete-satisfaction/embed"',
			$embed->render( array( 'slug' => 'enquete-satisfaction' ) )
		);

		self::assertStringContainsString(
			'src="https://xalantis.com/f/audit-client/embed"',
			$embed->handle_url_embed( array( 'https://xalantis.com/f/audit-client', 'audit-client' ) )
		);
	}

	public function test_booking_embed_supports_inline_and_modal_meeting_links(): void {
		$settings = new SiteSettings();
		$settings->update( array( 'public_slug' => 'atelier-naya' ) );
		$booking = new BookingEmbed( new ConnectionProbe( 'https://www.acme.example/' ), $settings, 'https://xalantis.com' );

		$inline = $booking->render( array( 'meeting_slug' => 'demo-30min' ) );
		self::assertStringContainsString( 'src="https://xalantis.com/o/atelier-naya/meetings/demo-30min"', $inline );

		$localized = $booking->render(
			array(
				'meeting_slug' => 'demo-30min',
				'locale'       => 'es',
			)
		);
		self::assertStringContainsString( 'src="https://xalantis.com/o/atelier-naya/meetings/demo-30min?lang=es"', $localized );

		$modal = $booking->render(
			array(
				'display'      => 'modal',
				'button_label' => 'Prendre RDV',
			)
		);
		self::assertStringContainsString( '<dialog id="xalantis-booking-dialog-', $modal );
		self::assertStringContainsString( 'data-src="https://xalantis.com/o/atelier-naya/booking"', $modal );
	}

	public function test_jobs_shortcode_renders_cards_and_job_posting_json_ld(): void {
		$settings = new SiteSettings();
		$settings->update( array( 'public_slug' => 'atelier-naya' ) );

		$feed_json = '{"version":"1.0","organization":{"name":"Atelier Naya"},"jobs":[{"id":"1","title":"Comptable Senior","description":"Suivi SYSCOHADA","apply_url":"https://xalantis.com/o/atelier-naya/careers/comptable-senior","department":"Finance","employment_type":"CDI","location":"Abidjan","date_posted":"2026-11-15T10:00:00Z"}]}';
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => $feed_json,
			)
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $feed_json );

		$jobs = new JobsShortcode( new ConnectionProbe( 'https://www.acme.example/' ), $settings, 'https://xalantis.com' );
		$html = $jobs->render();

		self::assertStringContainsString( 'Comptable Senior', $html );
		self::assertStringContainsString( 'application/ld+json', $html );
		self::assertStringContainsString( '"@type":"JobPosting"', $html );
	}

	public function test_knowledge_and_events_shortcodes_render_expected_markup(): void {
		$settings = new SiteSettings();
		$settings->update( array( 'public_slug' => 'atelier-naya' ) );
		$probe = new ConnectionProbe( 'https://www.acme.example/' );

		$events = new EventsShortcode( $probe, $settings, 'https://xalantis.com' );
		self::assertStringContainsString(
			'src="https://xalantis.com/o/atelier-naya/events/salon-pme-2026"',
			$events->render( array( 'event_slug' => 'salon-pme-2026' ) )
		);

		$kb_json = '{"success":true,"data":[{"uuid":"1","title":"Comment payer par Mobile Money ?","slug":"mobile-money","excerpt":"Utilisez CinetPay ou PaymeTrust depuis votre lien de facture."}]}';
		Functions\when( 'wp_remote_request' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => $kb_json,
				'headers'  => array(),
			)
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $kb_json );

		$client = new ApiClient( 'https://xalantis.com', 'sk_' . 'live_' . str_repeat( 'k', 32 ), 'xalantis-wordpress/test' );
		$kb     = new KnowledgeShortcode(
			Closure::fromCallable(
				static function () use ( $client ): ApiClient {
					return $client;
				}
			),
			$probe,
			$settings,
			'https://xalantis.com'
		);

		$kb_html = $kb->render();
		self::assertStringContainsString( 'Comment payer par Mobile Money ?', $kb_html );
		self::assertStringContainsString( '"@type":"FAQPage"', $kb_html );
	}
}
