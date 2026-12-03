<?php

namespace Xalantis\WordPress\Tests\Unit\Integrations;

use Brain\Monkey\Functions;
use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Integrations\FormBuildersBridge;
use Xalantis\WordPress\Integrations\LeadTicketIntakeService;
use Xalantis\WordPress\Integrations\WooCommerceIntegration;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class FormBuildersAndWooCommerceTest extends TestCase {

	/**
	 * In-memory options map.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Captured HTTP requests.
	 *
	 * @var array<int, array{url: string, body: array<string, mixed>}>
	 */
	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options  = array();
		$this->requests = array();
		$_COOKIE        = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://www.acme.example/' );
		Functions\when( 'wp_get_referer' )->justReturn( 'https://www.acme.example/contact/' );
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'wp_salt' )->justReturn( str_repeat( 's', 64 ) );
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
		Functions\when( 'sanitize_email' )->alias( 'trim' );
		Functions\when( 'is_email' )->alias(
			static function ( string $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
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
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->requests[] = array(
					'url'  => $url,
					'body' => json_decode( (string) ( $args['body'] ?? '{}' ), true ) ?: array(),
				);
				return array(
					'response' => array( 'code' => 201 ),
					'body'     => '{"success":true,"data":{"uuid":"22222222-2222-4222-8222-222222222222"}}',
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 201 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"success":true,"data":{"uuid":"22222222-2222-4222-8222-222222222222"}}' );
	}

	public function test_form_builders_bridge_maps_cf7_wpforms_and_fluent_fields_to_crm_and_ticket(): void {
		$_COOKIE['xalantis_attribution'] = '{"utm_source":"google","utm_campaign":"q4_ci"}';

		$settings = new SiteSettings();
		$settings->update(
			array(
				'form_bridges_enabled'     => array( 'cf7', 'wpforms', 'fluentforms' ),
				'form_bridges_destination' => 'both',
			)
		);

		$client   = new ApiClient( 'https://xalantis.com', 'sk_' . 'live_' . str_repeat( 'm', 32 ), 'xalantis-wordpress/test' );
		$provider = Closure::fromCallable(
			static function () use ( $client ): ApiClient {
				return $client;
			}
		);
		$logger   = new SyncLogger();
		$queue    = new RetryQueue( $provider, $logger );
		$intake   = new LeadTicketIntakeService( $provider, $queue );
		$bridge   = new FormBuildersBridge( $settings, $intake );

		$ok = $bridge->dispatch_flat_fields(
			'cf7',
			'Demande de devis',
			array(
				'your-name'    => 'Kouassi Yao',
				'your-email'   => 'Kouassi@Entreprise.ci',
				'your-company' => 'Yao BTP SARL',
				'your-phone'   => '+225 0700000000',
				'your-message' => 'Besoin de 25 licences.',
				'budget'       => '2 000 000 XOF',
			)
		);

		self::assertTrue( $ok );
		self::assertCount( 3, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/clients', $this->requests[0]['url'] );
		self::assertSame( 'https://xalantis.com/api/v1/contacts', $this->requests[1]['url'] );
		self::assertSame( 'kouassi@entreprise.ci', $this->requests[1]['body']['email'] );
		self::assertStringContainsString( 'utm_source: google', $this->requests[1]['body']['notes'] );
		self::assertSame( 'https://xalantis.com/api/v1/tickets', $this->requests[2]['url'] );
	}

	public function test_woocommerce_integration_syncs_order_once_and_respects_idempotent_meta(): void {
		$settings = new SiteSettings();
		$settings->update(
			array(
				'woocommerce_sync_customers' => true,
				'woocommerce_sync_orders'    => true,
				'woocommerce_pipeline_uuid'  => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'woocommerce_stage_uuid'     => 'b1b2c3d4-e5f6-4890-abcd-ef1234567890',
			)
		);

		$client   = new ApiClient( 'https://xalantis.com', 'sk_' . 'live_' . str_repeat( 'w', 32 ), 'xalantis-wordpress/test' );
		$provider = Closure::fromCallable(
			static function () use ( $client ): ApiClient {
				return $client;
			}
		);
		$logger   = new SyncLogger();
		$queue    = new RetryQueue( $provider, $logger );
		$intake   = new LeadTicketIntakeService( $provider, $queue );
		$wc       = new WooCommerceIntegration( $settings, $intake, $logger );

		$order = new class() {
			/**
			 * Stored order metadata.
			 *
			 * @var array<string, string>
			 */
			public array $meta = array( '_xalantis_newsletter_optin' => '1' );

			public function get_id(): int {
				return 42;
			}
			public function get_order_number(): string {
				return 'WC-42';
			}
			public function get_status(): string {
				return 'completed';
			}
			public function get_total(): string {
				return '150000';
			}
			public function get_currency(): string {
				return 'XOF';
			}
			public function get_billing_email(): string {
				return 'client@boutique.ci';
			}
			public function get_billing_first_name(): string {
				return 'Awa';
			}
			public function get_billing_last_name(): string {
				return 'Konan';
			}
			public function get_billing_phone(): string {
				return '+2250102030405';
			}
			public function get_billing_company(): string {
				return 'Atelier Naya';
			}
			public function get_meta( string $key ): string {
				return $this->meta[ $key ] ?? '';
			}
			public function update_meta_data( string $key, string $val ): void {
				$this->meta[ $key ] = $val;
			}
			public function save(): void {}
			/**
			 * Fake order items.
			 *
			 * @return array<int, object>
			 */
			public function get_items(): array {
				return array();
			}
		};

		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		$first_request_count = count( $this->requests );
		self::assertGreaterThanOrEqual( 4, $first_request_count );

		// Calling again on the same order does not re-post duplicates.
		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( $first_request_count, $this->requests );
	}
}
