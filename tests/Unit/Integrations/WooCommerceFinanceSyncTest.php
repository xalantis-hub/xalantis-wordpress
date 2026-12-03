<?php

namespace Xalantis\WordPress\Tests\Unit\Integrations;

use Brain\Monkey\Functions;
use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Integrations\LeadTicketIntakeService;
use Xalantis\WordPress\Integrations\WooCommerceFinanceSyncService;
use Xalantis\WordPress\Integrations\WooCommerceIntegration;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class WooCommerceFinanceSyncTest extends TestCase {

	/**
	 * In-memory WordPress options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Captured HTTP calls.
	 *
	 * @var array<int, array{url: string, headers: array<string, string>, body: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * Queued HTTP mock responses.
	 *
	 * @var array<int, array{code: int, body: string}>
	 */
	private array $queued_responses = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options          = array();
		$this->requests         = array();
		$this->queued_responses = array();
		$_COOKIE                = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://boutique.example/' );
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
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );

		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->requests[] = array(
					'url'     => $url,
					'headers' => isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array(),
					'body'    => json_decode( (string) ( $args['body'] ?? '{}' ), true ) ?: array(),
				);

				$next = array_shift( $this->queued_responses );
				if ( null === $next ) {
					$next = array(
						'code' => 201,
						'body' => '{"success":true,"data":{"uuid":"33333333-3333-4333-8333-333333333333"}}',
					);
				}

				return array(
					'response' => array( 'code' => $next['code'] ),
					'body'     => $next['body'],
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( array $response ): int {
				return (int) ( $response['response']['code'] ?? 200 );
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( array $response ): string {
				return (string) ( $response['body'] ?? '' );
			}
		);
	}

	public function test_paid_card_order_creates_invoice_and_records_payment_with_zero_centime_drift(): void {
		$wallet_uuid = '99999999-9999-4999-8999-999999999999';
		$inv_uuid    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$pay_uuid    = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

		$settings = new SiteSettings();
		$settings->update(
			array(
				'woocommerce_sync_finance'        => true,
				'woocommerce_finance_tax_code'    => 'TVA',
				'woocommerce_finance_wallet_uuid' => $wallet_uuid,
			)
		);

		$this->queued_responses = array(
			array(
				'code' => 201,
				'body' => (string) json_encode(
					array(
						'success' => true,
						'data'    => array(
							'uuid'           => $inv_uuid,
							'invoice_number' => 'FAC-2026-0101',
							'status'         => 'issued',
							'total'          => '132.00',
							'balance_due'    => '132.00',
						),
					)
				),
			),
			array(
				'code' => 201,
				'body' => (string) json_encode(
					array(
						'success' => true,
						'data'    => array(
							'uuid'    => $pay_uuid,
							'invoice' => array(
								'uuid'        => $inv_uuid,
								'status'      => 'paid',
								'balance_due' => '0.00',
							),
						),
					)
				),
			),
		);

		$wc    = $this->make_integration( $settings );
		$order = $this->make_euro_card_order();

		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 2, $this->requests );

		// Step 1: Invoice creation.
		$inv_req = $this->requests[0];
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices', $inv_req['url'] );
		self::assertSame( 'wc-fin-inv-101', $inv_req['headers']['Idempotency-Key'] );
		self::assertSame( 'wc-order-101', $inv_req['body']['external_order_id'] );
		self::assertSame( 'WC-101', $inv_req['body']['external_order_number'] );
		self::assertSame( 'EUR', $inv_req['body']['currency'] );
		self::assertSame( 'FR', $inv_req['body']['customer']['country_code'] );
		self::assertSame( 'FR12345678901', $inv_req['body']['customer']['vat_number'] );
		self::assertSame( '0.00', $inv_req['body']['tax_amount'] );
		self::assertCount( 2, $inv_req['body']['lines'] );
		self::assertSame( 2, $inv_req['body']['lines'][0]['quantity'] );
		self::assertSame( '50.00', $inv_req['body']['lines'][0]['unit_price'] );
		self::assertSame( 20.0, (float) $inv_req['body']['lines'][0]['tax_percent'] );
		self::assertSame( 'TVA', $inv_req['body']['lines'][0]['tax_code'] );
		self::assertStringContainsString( 'SKU: PACK-PRO', $inv_req['body']['lines'][0]['description'] );
		self::assertStringContainsString( '-10.00 EUR', $inv_req['body']['lines'][0]['description'] );
		self::assertSame( '10.00', $inv_req['body']['lines'][1]['unit_price'] );
		self::assertSame( 'TVA', $inv_req['body']['lines'][1]['tax_code'] );

		// Step 2: Payment recording.
		$pay_req = $this->requests[1];
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices/' . $inv_uuid . '/payments', $pay_req['url'] );
		self::assertSame( 'wc-fin-pay-101', $pay_req['headers']['Idempotency-Key'] );
		self::assertSame( '132.00', $pay_req['body']['amount'] );
		self::assertSame( 'card', $pay_req['body']['method'] );
		self::assertSame( 'wc-tx-101-pi_3Qk9xZ', $pay_req['body']['external_transaction_id'] );
		self::assertSame( $wallet_uuid, $pay_req['body']['wallet_sub_account_uuid'] );

		self::assertSame( 'FAC-2026-0101', $order->get_meta( WooCommerceFinanceSyncService::INVOICE_NUMBER_META ) );
		self::assertSame( 'paid', $order->get_meta( WooCommerceFinanceSyncService::INVOICE_STATUS_META ) );
		self::assertSame( $pay_uuid, $order->get_meta( WooCommerceFinanceSyncService::PAYMENT_UUID_META ) );
		self::assertCount( 2, $order->notes );

		// Re-running on duplicate WooCommerce hook is a pure no-op.
		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 2, $this->requests );
	}

	public function test_zero_decimal_xof_and_indivisible_inclusive_vat_preserve_exact_totals(): void {
		$settings = new SiteSettings();
		$settings->update(
			array(
				'woocommerce_sync_finance'     => true,
				'woocommerce_finance_tax_code' => 'TVAD',
			)
		);

		$inv_xof = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
		$inv_eur = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

		$this->queued_responses = array(
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"' . $inv_xof . '","invoice_number":"FAC-XOF-1","status":"issued","balance_due":"75000"}}',
			),
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"pay-xof-1","invoice":{"uuid":"' . $inv_xof . '","status":"paid","balance_due":"0"}}}',
			),
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"' . $inv_eur . '","invoice_number":"FAC-EUR-2","status":"issued","balance_due":"30.01"}}',
			),
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"pay-eur-2","invoice":{"uuid":"' . $inv_eur . '","status":"paid","balance_due":"0.00"}}}',
			),
		);

		$wc = $this->make_integration( $settings );

		// Case A: XOF zero-decimal Wave Mobile Money order with TVAD 0% statutory exemption.
		$xof_order = $this->make_simple_order(
			201,
			'XOF',
			'75000',
			'0',
			'wave_ci',
			'completed',
			array(
				$this->make_line_item( 'Licence Annuelle', 1, '75000', '0' ),
			)
		);

		self::assertTrue( $wc->handle_order_paid_or_completed( $xof_order ) );
		self::assertSame( '75000', $this->requests[0]['body']['lines'][0]['unit_price'] );
		self::assertSame( 'TVAD', $this->requests[0]['body']['lines'][0]['tax_code'] );
		self::assertSame( '0', $this->requests[0]['body']['tax_amount'] );
		self::assertSame( '75000', $this->requests[1]['body']['amount'] );
		self::assertSame( 'mobile_money', $this->requests[1]['body']['method'] );

		// Case B: Indivisible 3 x item = 25.00 HT + 5.01 cart-level inclusive VAT = 30.01 EUR.
		$eur_order = $this->make_simple_order(
			202,
			'EUR',
			'30.01',
			'5.01',
			'paypal',
			'completed',
			array(
				$this->make_line_item( 'Coffret Découverte', 3, '25.00', '5.01' ),
			)
		);

		self::assertTrue( $wc->handle_order_paid_or_completed( $eur_order ) );
		self::assertSame( 1, $this->requests[2]['body']['lines'][0]['quantity'] );
		self::assertSame( '3 × Coffret Découverte', $this->requests[2]['body']['lines'][0]['name'] );
		self::assertSame( '25.00', $this->requests[2]['body']['lines'][0]['unit_price'] );
		self::assertSame( 0.0, (float) $this->requests[2]['body']['lines'][0]['tax_percent'] );
		self::assertSame( '5.01', $this->requests[2]['body']['tax_amount'] );
		self::assertSame( '30.01', $this->requests[3]['body']['amount'] );
	}

	public function test_cod_order_issues_invoice_on_processing_and_records_payment_when_completed(): void {
		$inv_uuid = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
		$settings = new SiteSettings();
		$settings->update(
			array(
				'woocommerce_sync_customers' => true,
				'woocommerce_sync_finance'   => true,
			)
		);

		$this->queued_responses = array(
			// 1. CRM contact sync on "processing".
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"crm-contact-1"}}',
			),
			// 2. Finance invoice issued on "processing" (no payment yet because COD is unpaid).
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"' . $inv_uuid . '","invoice_number":"FAC-COD-301","status":"issued","balance_due":"45.00"}}',
			),
			// 3. Finance payment recorded when courier completes delivery ("completed").
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"pay-cod-301","invoice":{"uuid":"' . $inv_uuid . '","status":"paid","balance_due":"0.00"}}}',
			),
		);

		$wc    = $this->make_integration( $settings );
		$order = $this->make_simple_order(
			301,
			'EUR',
			'45.00',
			'0.00',
			'cod',
			'processing',
			array(
				$this->make_line_item( 'Panier Bio', 1, '45.00', '0.00' ),
			)
		);

		// Phase 1: Order enters "processing" (unpaid COD).
		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 2, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/contacts', $this->requests[0]['url'] );
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices', $this->requests[1]['url'] );
		self::assertSame( $inv_uuid, $order->get_meta( WooCommerceFinanceSyncService::INVOICE_UUID_META ) );
		self::assertSame( '', $order->get_meta( WooCommerceFinanceSyncService::PAYMENT_UUID_META ) );

		// Phase 2: Order transitions to "completed" (cash collected).
		$order->status = 'completed';
		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 3, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices/' . $inv_uuid . '/payments', $this->requests[2]['url'] );
		self::assertSame( 'cash', $this->requests[2]['body']['method'] );
		self::assertSame( '45.00', $this->requests[2]['body']['amount'] );
		self::assertSame( 'pay-cod-301', $order->get_meta( WooCommerceFinanceSyncService::PAYMENT_UUID_META ) );
	}

	public function test_bacs_sepa_order_issues_invoice_on_hold_and_records_wire_payment_on_processing(): void {
		$inv_uuid = '12121212-3434-4567-8901-234567890123';
		$settings = new SiteSettings();
		$settings->update( array( 'woocommerce_sync_finance' => true ) );

		$this->queued_responses = array(
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"' . $inv_uuid . '","invoice_number":"FAC-SEPA-401","status":"issued","balance_due":"66.00"}}',
			),
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"pay-sepa-401","invoice":{"uuid":"' . $inv_uuid . '","status":"paid","balance_due":"0.00"}}}',
			),
		);

		$wc    = $this->make_integration( $settings );
		$order = $this->make_simple_order(
			401,
			'EUR',
			'66.00',
			'11.00',
			'bacs',
			'on-hold',
			array(
				$this->make_line_item( 'Connecteur E-commerce', 1, '55.00', '11.00' ),
			)
		);

		// Phase 1: BACS order placed -> enters "on-hold" -> invoice issued, no payment recorded yet.
		self::assertTrue( $wc->handle_order_on_hold( $order ) );
		self::assertCount( 1, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices', $this->requests[0]['url'] );
		self::assertSame( 'FAC-SEPA-401', $order->get_meta( WooCommerceFinanceSyncService::INVOICE_NUMBER_META ) );
		self::assertSame( '', $order->get_meta( WooCommerceFinanceSyncService::PAYMENT_UUID_META ) );

		// Phase 2: Merchant receives SEPA wire -> moves order to "processing" -> payment recorded as bank_transfer.
		$order->status = 'processing';
		self::assertTrue( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 2, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices/' . $inv_uuid . '/payments', $this->requests[1]['url'] );
		self::assertSame( 'bank_transfer', $this->requests[1]['body']['method'] );
		self::assertSame( '66.00', $this->requests[1]['body']['amount'] );
	}

	public function test_refund_issues_credit_note_and_renders_accounting_summary_for_owning_customer(): void {
		$inv_uuid = 'ffffffff-ffff-4fff-8fff-ffffffffffff';
		$settings = new SiteSettings();
		$settings->update( array( 'woocommerce_sync_finance' => true ) );

		$this->queued_responses = array(
			array(
				'code' => 201,
				'body' => '{"success":true,"data":{"uuid":"cn-uuid-501","credit_number":"AV-2026-0042","invoice":{"uuid":"' . $inv_uuid . '","status":"credited","balance_due":"0.00"}}}',
			),
		);

		$wc    = $this->make_integration( $settings );
		$order = $this->make_euro_card_order();
		$order->update_meta_data( WooCommerceFinanceSyncService::INVOICE_UUID_META, $inv_uuid );
		$order->update_meta_data( WooCommerceFinanceSyncService::INVOICE_NUMBER_META, 'FAC-2026-0101' );
		$order->update_meta_data( WooCommerceFinanceSyncService::INVOICE_STATUS_META, 'paid' );
		$order->update_meta_data( WooCommerceFinanceSyncService::PAYMENT_UUID_META, 'pay-uuid-101' );

		$refund = new class() {
			public function get_id(): int {
				return 501;
			}
			public function get_currency(): string {
				return 'EUR';
			}
			public function get_amount(): string {
				return '30.00';
			}
			public function get_reason(): string {
				return 'Article endommagé';
			}
			public function get_date_created(): string {
				return '2026-03-01T10:00:00Z';
			}
		};

		self::assertTrue( $wc->handle_order_refunded( $order, $refund ) );
		self::assertCount( 1, $this->requests );
		self::assertSame( 'https://xalantis.com/api/v1/finance/invoices/' . $inv_uuid . '/credit-notes', $this->requests[0]['url'] );
		self::assertSame( 'wc-fin-cn-501', $this->requests[0]['headers']['Idempotency-Key'] );
		self::assertSame( '30.00', $this->requests[0]['body']['amount'] );
		self::assertSame( 'wc-refund-501', $this->requests[0]['body']['external_refund_id'] );
		self::assertTrue( $this->requests[0]['body']['record_refund'] );
		self::assertSame( 'card', $this->requests[0]['body']['method'] );
		self::assertSame( 'AV-2026-0042', $order->get_meta( WooCommerceFinanceSyncService::CREDIT_NOTES_META ) );

		// Duplicate refund hook is ignored.
		self::assertTrue( $wc->handle_order_refunded( $order, $refund ) );
		self::assertCount( 1, $this->requests );

		// Customer order details summary renders for owning customer (#77) and hides for other users (#88).
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 77 );

		ob_start();
		$wc->render_order_finance_summary( $order );
		$html_owner = (string) ob_get_clean();

		self::assertStringContainsString( 'FAC-2026-0101', $html_owner );
		self::assertStringContainsString( 'AV-2026-0042', $html_owner );

		Functions\when( 'get_current_user_id' )->justReturn( 88 );
		ob_start();
		$wc->render_order_finance_summary( $order );
		$html_other = (string) ob_get_clean();

		self::assertSame( '', $html_other );
	}

	public function test_transient_503_on_invoice_creation_schedules_wp_cron_retry(): void {
		$scheduled = array();
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $ts, string $hook, array $args = array() ) use ( &$scheduled ): bool {
				$scheduled[] = array(
					'ts'   => $ts,
					'hook' => $hook,
					'args' => $args,
				);
				return true;
			}
		);

		$this->queued_responses = array(
			array(
				'code' => 503,
				'body' => '{"success":false,"error":{"code":"UNAVAILABLE","message":"Maintenance"}}',
			),
		);

		$settings = new SiteSettings();
		$settings->update( array( 'woocommerce_sync_finance' => true ) );
		$wc    = $this->make_integration( $settings );
		$order = $this->make_euro_card_order();

		self::assertFalse( $wc->handle_order_paid_or_completed( $order ) );
		self::assertCount( 1, $scheduled );
		self::assertSame( WooCommerceFinanceSyncService::RETRY_ORDER_CRON_HOOK, $scheduled[0]['hook'] );
		self::assertSame( array( 101 ), $scheduled[0]['args'] );
	}

	private function make_integration( SiteSettings $settings ): WooCommerceIntegration {
		$client   = new ApiClient( 'https://xalantis.com', 'sk_' . 'live_' . str_repeat( 'f', 32 ), 'xalantis-wordpress/test' );
		$provider = Closure::fromCallable(
			static function () use ( $client ): ApiClient {
				return $client;
			}
		);
		$logger   = new SyncLogger();
		$queue    = new RetryQueue( $provider, $logger );
		$intake   = new LeadTicketIntakeService( $provider, $queue );
		$finance  = new WooCommerceFinanceSyncService( $provider, $settings, $queue, $logger );

		return new WooCommerceIntegration( $settings, $intake, $logger, $finance );
	}

	private function make_euro_card_order(): object {
		$item = $this->make_line_item( 'Pack Pro Xalantis', 2, '100.00', '20.00', '110.00', 'PACK-PRO' );

		return new class( array( $item ) ) {
			/**
			 * Order metadata.
			 *
			 * @var array<string, string>
			 */
			public array $meta = array( '_billing_vat_number' => 'FR12345678901' );

			/**
			 * Recorded order notes.
			 *
			 * @var array<int, string>
			 */
			public array $notes = array();

			/**
			 * Line items.
			 *
			 * @var array<int, object>
			 */
			private array $items;

			/**
			 * Constructor.
			 *
			 * @param array<int, object> $items Items.
			 */
			public function __construct( array $items ) {
				$this->items = $items;
			}

			public function get_id(): int {
				return 101;
			}
			public function get_customer_id(): int {
				return 77;
			}
			public function get_order_number(): string {
				return 'WC-101';
			}
			public function get_status(): string {
				return 'processing';
			}
			public function get_currency(): string {
				return 'EUR';
			}
			public function get_total(): string {
				return '132.00';
			}
			public function get_total_tax(): string {
				return '22.00';
			}
			public function get_shipping_total(): string {
				return '10.00';
			}
			public function get_shipping_tax(): string {
				return '2.00';
			}
			public function get_shipping_method(): string {
				return 'Colissimo';
			}
			public function get_payment_method(): string {
				return 'stripe';
			}
			public function get_payment_method_title(): string {
				return 'Carte Bancaire (Stripe)';
			}
			public function get_transaction_id(): string {
				return 'pi_3Qk9xZ';
			}
			public function get_date_created(): string {
				return '2026-03-01T08:30:00Z';
			}
			public function get_date_paid(): string {
				return '2026-03-01T08:31:00Z';
			}
			public function get_billing_email(): string {
				return 'Direction@Client.fr';
			}
			public function get_billing_first_name(): string {
				return 'Claire';
			}
			public function get_billing_last_name(): string {
				return 'Martin';
			}
			public function get_billing_company(): string {
				return 'Martin SAS';
			}
			public function get_billing_phone(): string {
				return '+33102030405';
			}
			public function get_billing_address_1(): string {
				return '12 Rue de la Paix';
			}
			public function get_billing_city(): string {
				return 'Paris';
			}
			public function get_billing_postcode(): string {
				return '75002';
			}
			public function get_billing_country(): string {
				return 'fr';
			}
			public function get_items(): array {
				return $this->items;
			}
			public function get_meta( string $key ): string {
				return $this->meta[ $key ] ?? '';
			}
			public function update_meta_data( string $key, string $val ): void {
				$this->meta[ $key ] = $val;
			}
			public function save(): void {}
			public function add_order_note( string $note ): void {
				$this->notes[] = $note;
			}
		};
	}

	/**
	 * Builds a configurable order double.
	 *
	 * @param int                $id             Order ID.
	 * @param string             $currency       Currency.
	 * @param string             $total          Order TTC total.
	 * @param string             $total_tax      Order tax total.
	 * @param string             $payment_method Gateway slug.
	 * @param string             $status         Initial status.
	 * @param array<int, object> $items          Line items.
	 */
	private function make_simple_order(
		int $id,
		string $currency,
		string $total,
		string $total_tax,
		string $payment_method,
		string $status,
		array $items
	): object {
		return new class( $id, $currency, $total, $total_tax, $payment_method, $status, $items ) {
			public string $status;

			/**
			 * Metadata map.
			 *
			 * @var array<string, string>
			 */
			public array $meta = array();

			private int $id;
			private string $currency;
			private string $total;
			private string $total_tax;
			private string $payment_method;

			/**
			 * Items.
			 *
			 * @var array<int, object>
			 */
			private array $items;

			/**
			 * Constructor.
			 *
			 * @param int                $id             Order ID.
			 * @param string             $currency       Currency.
			 * @param string             $total          Total.
			 * @param string             $total_tax      Tax.
			 * @param string             $payment_method Gateway.
			 * @param string             $status         Status.
			 * @param array<int, object> $items          Items.
			 */
			public function __construct( int $id, string $currency, string $total, string $total_tax, string $payment_method, string $status, array $items ) {
				$this->id             = $id;
				$this->currency       = $currency;
				$this->total          = $total;
				$this->total_tax      = $total_tax;
				$this->payment_method = $payment_method;
				$this->status         = $status;
				$this->items          = $items;
			}

			public function get_id(): int {
				return $this->id;
			}
			public function get_order_number(): string {
				return (string) $this->id;
			}
			public function get_status(): string {
				return $this->status;
			}
			public function get_currency(): string {
				return $this->currency;
			}
			public function get_total(): string {
				return $this->total;
			}
			public function get_total_tax(): string {
				return $this->total_tax;
			}
			public function get_payment_method(): string {
				return $this->payment_method;
			}
			public function get_billing_email(): string {
				return 'acheteur@example.com';
			}
			public function get_billing_first_name(): string {
				return 'Jean';
			}
			public function get_billing_last_name(): string {
				return 'Kouadio';
			}
			public function get_items(): array {
				return $this->items;
			}
			public function get_meta( string $key ): string {
				return $this->meta[ $key ] ?? '';
			}
			public function update_meta_data( string $key, string $val ): void {
				$this->meta[ $key ] = $val;
			}
			public function save(): void {}
		};
	}

	private function make_line_item(
		string $name,
		int $qty,
		string $total,
		string $total_tax,
		?string $subtotal = null,
		string $sku = ''
	): object {
		return new class( $name, $qty, $total, $total_tax, $subtotal ?? $total, $sku ) {
			private string $name;
			private int $qty;
			private string $total;
			private string $total_tax;
			private string $subtotal;
			private string $sku;

			public function __construct( string $name, int $qty, string $total, string $total_tax, string $subtotal, string $sku ) {
				$this->name      = $name;
				$this->qty       = $qty;
				$this->total     = $total;
				$this->total_tax = $total_tax;
				$this->subtotal  = $subtotal;
				$this->sku       = $sku;
			}

			public function get_name(): string {
				return $this->name;
			}
			public function get_quantity(): int {
				return $this->qty;
			}
			public function get_total(): string {
				return $this->total;
			}
			public function get_total_tax(): string {
				return $this->total_tax;
			}
			public function get_subtotal(): string {
				return $this->subtotal;
			}
			public function get_product(): ?object {
				if ( '' === $this->sku ) {
					return null;
				}
				$sku = $this->sku;
				return new class( $sku ) {
					private string $sku;
					public function __construct( string $sku ) {
						$this->sku = $sku;
					}
					public function get_sku(): string {
						return $this->sku;
					}
				};
			}
		};
	}
}
