<?php
/**
 * Synchronises WooCommerce orders, payments and refunds with Xalantis Finance.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Integrations;

use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Issues Xalantis Finance invoices, records payments and creates credit notes for WooCommerce orders.
 *
 * All writes carry deterministic Idempotency-Keys and reconcile WooCommerce line/shipping/fee/tax
 * amounts to the target currency precision so Xalantis totals match the order to the exact centime.
 */
final class WooCommerceFinanceSyncService {

	public const RETRY_ORDER_CRON_HOOK = 'xalantis_wc_finance_retry_order';

	public const INVOICE_UUID_META = '_xalantis_finance_invoice_uuid';

	public const INVOICE_NUMBER_META = '_xalantis_finance_invoice_number';

	public const INVOICE_STATUS_META = '_xalantis_finance_invoice_status';

	public const INVOICE_BALANCE_META = '_xalantis_finance_invoice_balance';

	public const PAYMENT_UUID_META = '_xalantis_finance_payment_uuid';

	public const CREDIT_NOTES_META = '_xalantis_finance_credit_notes';

	private const REFUND_SYNCED_META_PREFIX = '_xalantis_finance_refund_synced_';

	private const RETRY_ATTEMPTS_META = '_xalantis_finance_retry_attempts';

	private const MAX_RETRY_ATTEMPTS = 5;

	/**
	 * ISO-4217 zero-decimal currencies matching Xalantis CurrencyRounding::ZERO_DECIMAL_CURRENCIES.
	 */
	private const ZERO_DECIMAL_CURRENCIES = array(
		'BIF',
		'CLP',
		'DJF',
		'GNF',
		'ISK',
		'JPY',
		'KMF',
		'KRW',
		'PYG',
		'RWF',
		'UGX',
		'VND',
		'VUV',
		'XAF',
		'XOF',
		'XPF',
	);

	/**
	 * Common WooCommerce B2B VAT / tax-ID order meta keys.
	 */
	private const VAT_META_KEYS = array(
		'_billing_vat_number',
		'_vat_number',
		'billing_vat_number',
		'vat_number',
		'_billing_eu_vat_number',
		'_billing_tax_id',
		'_billing_ncc',
	);

	/**
	 * Gateways that enter "processing" at checkout before funds are actually collected.
	 *
	 * Note: BACS and cheque start in "on-hold" at checkout and only transition to
	 * "processing" or "completed" once the merchant confirms payment receipt.
	 */
	private const UNPAID_IN_PROCESSING_GATEWAYS = array(
		'cod',
	);

	/**
	 * Backoff schedule in seconds when step-1 invoice creation fails transiently.
	 */
	private const RETRY_BACKOFF_SECONDS = array( 60, 180, 600, 1800 );

	/**
	 * Callback returning an authenticated ApiClient or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Retry queue for idempotent step-2 payments and credit notes.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Diagnostic sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $sync_logger;

	/**
	 * Builds the WooCommerce Finance synchronisation service.
	 *
	 * @param Closure      $api_client_provider Returns an ApiClient when connected.
	 * @param SiteSettings $site_settings       Site settings store.
	 * @param RetryQueue   $retry_queue         Retry queue.
	 * @param SyncLogger   $sync_logger         Diagnostic logger.
	 */
	public function __construct(
		Closure $api_client_provider,
		SiteSettings $site_settings,
		RetryQueue $retry_queue,
		SyncLogger $sync_logger
	) {
		$this->api_client_provider = $api_client_provider;
		$this->site_settings       = $site_settings;
		$this->retry_queue         = $retry_queue;
		$this->sync_logger         = $sync_logger;
	}

	/**
	 * Registers background WP-Cron retry hooks for multi-step order synchronisation.
	 */
	public function register(): void {
		add_action( self::RETRY_ORDER_CRON_HOOK, array( $this, 'handle_retry_order_cron' ), 10, 1 );
	}

	/**
	 * WP-Cron callback retrying a WooCommerce order whose invoice creation failed transiently.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function handle_retry_order_cron( int $order_id ): void {
		if ( $order_id > 0 ) {
			$this->sync_order( $order_id );
		}
	}

	/**
	 * Issues an external invoice in Xalantis Finance and records its payment when the order is paid.
	 *
	 * @param mixed $order_or_id WooCommerce order ID or WC_Order-compatible instance.
	 */
	public function sync_order( $order_or_id ): bool {
		$order = $this->resolve_order( $order_or_id );

		if ( null === $order ) {
			return false;
		}

		$order_id = $this->int_method( $order, 'get_id' );
		$currency = strtoupper( trim( $this->str_method( $order, 'get_currency' ) ) );

		if ( $order_id <= 0 || 3 !== strlen( $currency ) ) {
			return false;
		}

		$decimals    = $this->currency_decimals( $currency );
		$order_total = $this->round_money( (float) $this->str_method( $order, 'get_total', '0' ), $decimals );

		if ( $order_total <= 0.0 ) {
			return true;
		}

		$raw_email = sanitize_email( $this->str_method( $order, 'get_billing_email' ) );
		if ( '' === $raw_email || false === is_email( $raw_email ) ) {
			return false;
		}
		$email = strtolower( $raw_email );

		$api_client = ( $this->api_client_provider )();
		if ( ! $api_client instanceof ApiClient ) {
			return false;
		}

		$invoice_uuid   = $this->get_order_meta( $order, self::INVOICE_UUID_META );
		$invoice_status = $this->get_order_meta( $order, self::INVOICE_STATUS_META );
		$balance_due    = $this->get_order_meta( $order, self::INVOICE_BALANCE_META );

		if ( '' === $invoice_uuid ) {
			$invoice_payload = $this->build_invoice_payload( $order, $order_id, $currency, $decimals, $order_total, $email );
			$inv_result      = $api_client->post( 'finance/invoices', $invoice_payload, 'wc-fin-inv-' . $order_id );

			if ( ! $inv_result->is_successful() ) {
				if ( $inv_result->is_retryable() ) {
					$this->schedule_order_retry( $order, $order_id, $inv_result->retry_after_seconds() );
					$this->sync_logger->record( 'woocommerce_finance', 'finance/invoices', SyncLogger::OUTCOME_QUEUED, $inv_result->status_code(), $inv_result->error_code(), 1 );
				} else {
					$this->sync_logger->record( 'woocommerce_finance', 'finance/invoices', SyncLogger::OUTCOME_FAILED, $inv_result->status_code(), $inv_result->error_code(), 1 );
				}

				return false;
			}

			$this->sync_logger->record( 'woocommerce_finance', 'finance/invoices', SyncLogger::OUTCOME_SUCCESS, $inv_result->status_code(), null, 1 );

			$inv_data       = is_array( $inv_result->data() ) ? $inv_result->data() : array();
			$invoice_uuid   = isset( $inv_data['uuid'] ) && is_string( $inv_data['uuid'] ) ? strtolower( trim( $inv_data['uuid'] ) ) : '';
			$invoice_number = isset( $inv_data['invoice_number'] ) && is_string( $inv_data['invoice_number'] ) ? trim( $inv_data['invoice_number'] ) : '';
			$invoice_status = isset( $inv_data['status'] ) && is_string( $inv_data['status'] ) ? trim( $inv_data['status'] ) : 'issued';
			$balance_due    = isset( $inv_data['balance_due'] ) && is_numeric( $inv_data['balance_due'] )
				? $this->format_money( (float) $inv_data['balance_due'], $decimals )
				: $this->format_money( $order_total, $decimals );

			if ( '' === $invoice_uuid ) {
				return false;
			}

			$this->set_order_meta( $order, self::INVOICE_UUID_META, $invoice_uuid );
			if ( '' !== $invoice_number ) {
				$this->set_order_meta( $order, self::INVOICE_NUMBER_META, $invoice_number );
			}
			$this->set_order_meta( $order, self::INVOICE_STATUS_META, $invoice_status );
			$this->set_order_meta( $order, self::INVOICE_BALANCE_META, $balance_due );
			$this->save_order( $order );

			$display_ref = '' !== $invoice_number ? $invoice_number : $invoice_uuid;
			if ( 'pending_approval' === $invoice_status ) {
				$this->add_order_note(
					$order,
					sprintf(
						/* translators: %s: Xalantis invoice number or UUID. */
						__( 'Xalantis invoice %s created and awaiting approval before payment recording.', 'xalantis' ),
						$display_ref
					)
				);
			} else {
				$this->add_order_note(
					$order,
					sprintf(
						/* translators: %s: Xalantis invoice number or UUID. */
						__( 'Xalantis invoice %s issued.', 'xalantis' ),
						$display_ref
					)
				);
			}
		}

		if ( '' !== $this->get_order_meta( $order, self::PAYMENT_UUID_META ) ) {
			return true;
		}

		if ( ! $this->is_order_paid( $order ) ) {
			return true;
		}

		if ( '' !== $invoice_status && ! in_array( $invoice_status, array( 'issued', 'partially_paid', 'overdue' ), true ) ) {
			return true;
		}

		$payable_amount = '' !== $balance_due && is_numeric( $balance_due )
			? min( $order_total, $this->round_money( (float) $balance_due, $decimals ) )
			: $order_total;

		if ( $payable_amount <= 0.0 ) {
			return true;
		}

		$payment_payload = $this->build_payment_payload( $order, $order_id, $currency, $decimals, $payable_amount );
		$payment_path    = 'finance/invoices/' . strtolower( $invoice_uuid ) . '/payments';
		$pay_result      = $this->retry_queue->post_with_retry(
			$api_client,
			'woocommerce_finance',
			$payment_path,
			$payment_payload,
			'wc-fin-pay-' . $order_id
		);

		if ( ! $pay_result->is_successful() ) {
			return false;
		}

		$pay_data       = is_array( $pay_result->data() ) ? $pay_result->data() : array();
		$payment_uuid   = isset( $pay_data['uuid'] ) && is_string( $pay_data['uuid'] ) ? strtolower( trim( $pay_data['uuid'] ) ) : 'recorded';
		$inv_summary    = isset( $pay_data['invoice'] ) && is_array( $pay_data['invoice'] ) ? $pay_data['invoice'] : array();
		$updated_status = isset( $inv_summary['status'] ) && is_string( $inv_summary['status'] ) ? $inv_summary['status'] : 'paid';
		$updated_bal    = isset( $inv_summary['balance_due'] ) && is_numeric( $inv_summary['balance_due'] )
			? $this->format_money( (float) $inv_summary['balance_due'], $decimals )
			: $this->format_money( 0.0, $decimals );

		$this->set_order_meta( $order, self::PAYMENT_UUID_META, $payment_uuid );
		$this->set_order_meta( $order, self::INVOICE_STATUS_META, $updated_status );
		$this->set_order_meta( $order, self::INVOICE_BALANCE_META, $updated_bal );
		$this->save_order( $order );

		$this->add_order_note(
			$order,
			sprintf(
				/* translators: 1: formatted amount, 2: currency code. */
				__( 'Payment of %1$s %2$s recorded in Xalantis Finance.', 'xalantis' ),
				$this->format_money( $payable_amount, $decimals ),
				$currency
			)
		);

		return true;
	}

	/**
	 * Issues an external credit note (and optional treasury refund) in Xalantis Finance for a WooCommerce refund.
	 *
	 * @param mixed $order_or_id  WooCommerce order ID or WC_Order instance.
	 * @param mixed $refund_or_id WooCommerce refund ID or WC_Order_Refund instance.
	 */
	public function sync_refund( $order_or_id, $refund_or_id ): bool {
		$order  = $this->resolve_order( $order_or_id );
		$refund = $this->resolve_order( $refund_or_id );

		if ( null === $order || null === $refund ) {
			return false;
		}

		$order_id  = $this->int_method( $order, 'get_id' );
		$refund_id = $this->int_method( $refund, 'get_id' );
		if ( $refund_id <= 0 && is_numeric( $refund_or_id ) ) {
			$refund_id = (int) $refund_or_id;
		}

		if ( $order_id <= 0 || $refund_id <= 0 ) {
			return false;
		}

		$refund_meta_key = self::REFUND_SYNCED_META_PREFIX . $refund_id;
		if ( '1' === $this->get_order_meta( $order, $refund_meta_key ) ) {
			return true;
		}

		$invoice_uuid = $this->get_order_meta( $order, self::INVOICE_UUID_META );
		if ( '' === $invoice_uuid ) {
			$this->sync_order( $order );
			$invoice_uuid = $this->get_order_meta( $order, self::INVOICE_UUID_META );
			if ( '' === $invoice_uuid ) {
				return false;
			}
		}

		$api_client = ( $this->api_client_provider )();
		if ( ! $api_client instanceof ApiClient ) {
			return false;
		}

		$currency = strtoupper( trim( $this->str_method( $refund, 'get_currency', $this->str_method( $order, 'get_currency' ) ) ) );
		if ( 3 !== strlen( $currency ) ) {
			return false;
		}

		$decimals   = $this->currency_decimals( $currency );
		$raw_amount = method_exists( $refund, 'get_amount' )
			? abs( (float) $refund->get_amount() )
			: abs( (float) $this->str_method( $refund, 'get_total', '0' ) );
		$amount     = $this->round_money( $raw_amount, $decimals );

		if ( $amount <= 0.0 ) {
			return false;
		}

		$order_number = $this->order_number( $order, $order_id );
		$raw_reason   = sanitize_text_field( $this->str_method( $refund, 'get_reason' ) );
		$reason       = '' !== $raw_reason
			? substr( $raw_reason, 0, 500 )
			: sprintf(
				/* translators: 1: refund ID, 2: order number. */
				__( 'WooCommerce refund #%1$d on order #%2$s', 'xalantis' ),
				$refund_id,
				$order_number
			);

		$was_paid = '' !== $this->get_order_meta( $order, self::PAYMENT_UUID_META )
			|| 'paid' === $this->get_order_meta( $order, self::INVOICE_STATUS_META );

		$settings    = $this->site_settings->all();
		$wallet_uuid = isset( $settings['woocommerce_finance_wallet_uuid'] ) && is_string( $settings['woocommerce_finance_wallet_uuid'] )
			? $settings['woocommerce_finance_wallet_uuid']
			: '';

		$payload = array(
			'amount'             => $this->format_money( $amount, $decimals ),
			'currency'           => $currency,
			'external_refund_id' => 'wc-refund-' . $refund_id,
			'external_order_id'  => 'wc-order-' . $order_id,
			'reason'             => $reason,
			'record_refund'      => $was_paid,
		);

		if ( $was_paid ) {
			$payload['method']      = $this->resolve_payment_method( $order, $settings );
			$payload['refunded_at'] = $this->resolve_iso_timestamp( $refund, 'get_date_created' );
			$payload['reference']   = sprintf( 'WC #%s — Refund #%d', $order_number, $refund_id );

			if ( '' !== $wallet_uuid ) {
				$payload['wallet_sub_account_uuid'] = $wallet_uuid;
			}
		}

		$cn_path   = 'finance/invoices/' . strtolower( $invoice_uuid ) . '/credit-notes';
		$cn_result = $this->retry_queue->post_with_retry(
			$api_client,
			'woocommerce_finance',
			$cn_path,
			$payload,
			'wc-fin-cn-' . $refund_id
		);

		if ( ! $cn_result->is_successful() ) {
			return false;
		}

		$cn_data       = is_array( $cn_result->data() ) ? $cn_result->data() : array();
		$credit_number = isset( $cn_data['credit_number'] ) && is_string( $cn_data['credit_number'] ) ? trim( $cn_data['credit_number'] ) : '';
		$inv_summary   = isset( $cn_data['invoice'] ) && is_array( $cn_data['invoice'] ) ? $cn_data['invoice'] : array();

		$this->set_order_meta( $order, $refund_meta_key, '1' );

		if ( '' !== $credit_number ) {
			$existing_credits = $this->get_order_meta( $order, self::CREDIT_NOTES_META );
			$credit_list      = '' !== $existing_credits ? array_map( 'trim', explode( ',', $existing_credits ) ) : array();
			if ( ! in_array( $credit_number, $credit_list, true ) ) {
				$credit_list[] = $credit_number;
			}
			$this->set_order_meta( $order, self::CREDIT_NOTES_META, implode( ', ', $credit_list ) );
		}

		if ( isset( $inv_summary['status'] ) && is_string( $inv_summary['status'] ) ) {
			$this->set_order_meta( $order, self::INVOICE_STATUS_META, $inv_summary['status'] );
		}
		if ( isset( $inv_summary['balance_due'] ) && is_numeric( $inv_summary['balance_due'] ) ) {
			$this->set_order_meta( $order, self::INVOICE_BALANCE_META, $this->format_money( (float) $inv_summary['balance_due'], $decimals ) );
		}

		$this->save_order( $order );

		$this->add_order_note(
			$order,
			sprintf(
				/* translators: 1: Xalantis credit note number, 2: refund ID. */
				__( 'Xalantis credit note %1$s issued for refund #%2$d.', 'xalantis' ),
				'' !== $credit_number ? $credit_number : 'wc-refund-' . $refund_id,
				$refund_id
			)
		);

		return true;
	}

	/**
	 * Builds the POST /api/v1/finance/invoices payload with zero-centime-drift line & tax math.
	 *
	 * @param object $order       WooCommerce order instance.
	 * @param int    $order_id    Order ID.
	 * @param string $currency    3-letter uppercase ISO currency code.
	 * @param int    $decimals    Currency fraction digits (0 or 2).
	 * @param float  $order_total Rounded order TTC total.
	 * @param string $email       Validated lowercase customer billing email.
	 * @return array<string, mixed>
	 */
	private function build_invoice_payload(
		object $order,
		int $order_id,
		string $currency,
		int $decimals,
		float $order_total,
		string $email
	): array {
		$settings     = $this->site_settings->all();
		$tax_code_cfg = isset( $settings['woocommerce_finance_tax_code'] ) && is_string( $settings['woocommerce_finance_tax_code'] )
			? $settings['woocommerce_finance_tax_code']
			: '';
		$order_number = $this->order_number( $order, $order_id );
		$order_tax    = max( 0.0, $this->round_money( (float) $this->str_method( $order, 'get_total_tax', '0' ), $decimals ) );
		$expected_ht  = max( 0.0, $this->round_money( $order_total - $order_tax, $decimals ) );

		$lines           = array();
		$header_discount = 0.0;

		if ( method_exists( $order, 'get_items' ) ) {
			$raw_items = $order->get_items();
			if ( is_iterable( $raw_items ) ) {
				foreach ( $raw_items as $item ) {
					if ( ! is_object( $item ) || ! method_exists( $item, 'get_name' ) ) {
						continue;
					}

					$line_ht = $this->round_money( (float) $this->str_method( $item, 'get_total', '0' ), $decimals );
					if ( $line_ht < 0.0 ) {
						$header_discount = $this->round_money( $header_discount + abs( $line_ht ), $decimals );
						continue;
					}

					$raw_qty  = method_exists( $item, 'get_quantity' ) ? (float) $item->get_quantity() : 1.0;
					$qty      = $raw_qty > 0.0 ? $raw_qty : 1.0;
					$name     = substr( trim( sanitize_text_field( (string) $item->get_name() ) ), 0, 240 );
					$name     = '' !== $name ? $name : sprintf( 'Item #%d', count( $lines ) + 1 );
					$line_tax = max( 0.0, (float) $this->str_method( $item, 'get_total_tax', '0' ) );

					$lines[] = $this->make_normalized_line( $name, $qty, $line_ht, $line_tax, $decimals, $item, $currency );
				}
			}
		}

		$shipping_ht = $this->round_money( (float) $this->str_method( $order, 'get_shipping_total', '0' ), $decimals );
		if ( $shipping_ht > 0.0 ) {
			$shipping_method = trim( sanitize_text_field( $this->str_method( $order, 'get_shipping_method' ) ) );
			$shipping_label  = '' !== $shipping_method
				? sprintf(
					/* translators: %s: shipping method title. */
					__( 'Shipping (%s)', 'xalantis' ),
					$shipping_method
				)
				: __( 'Shipping', 'xalantis' );
			$shipping_tax = max( 0.0, (float) $this->str_method( $order, 'get_shipping_tax', '0' ) );
			$lines[]      = $this->make_normalized_line( substr( $shipping_label, 0, 240 ), 1.0, $shipping_ht, $shipping_tax, $decimals, null, $currency );
		}

		$raw_fees = method_exists( $order, 'get_fees' ) ? $order->get_fees() : array();
		if ( is_iterable( $raw_fees ) ) {
			foreach ( $raw_fees as $fee ) {
				if ( ! is_object( $fee ) ) {
					continue;
				}
				$fee_ht = $this->round_money( (float) $this->str_method( $fee, 'get_total', '0' ), $decimals );
				if ( $fee_ht < 0.0 ) {
					$header_discount = $this->round_money( $header_discount + abs( $fee_ht ), $decimals );
					continue;
				}
				if ( 0.0 === $fee_ht ) {
					continue;
				}
				$fee_name = (string) substr( trim( sanitize_text_field( $this->str_method( $fee, 'get_name', __( 'Fee', 'xalantis' ) ) ) ), 0, 240 );
				$fee_tax  = max( 0.0, (float) $this->str_method( $fee, 'get_total_tax', '0' ) );
				$lines[]  = $this->make_normalized_line( '' !== $fee_name ? $fee_name : __( 'Fee', 'xalantis' ), 1.0, $fee_ht, $fee_tax, $decimals, null, $currency );
			}
		}

		if ( array() === $lines ) {
			$lines[] = $this->make_normalized_line(
				sprintf(
					/* translators: %s: WooCommerce order number. */
					__( 'Order #%s', 'xalantis' ),
					$order_number
				),
				1.0,
				$expected_ht,
				$order_tax,
				$decimals,
				null,
				$currency
			);
		}

		$lines_ht_sum = 0.0;
		foreach ( $lines as $line ) {
			$lines_ht_sum = $this->round_money( $lines_ht_sum + $line['_line_ht'], $decimals );
		}

		$net_after_discount = $this->round_money( $lines_ht_sum - $header_discount, $decimals );
		if ( $net_after_discount > $expected_ht ) {
			$header_discount = $this->round_money( $header_discount + ( $net_after_discount - $expected_ht ), $decimals );
		} elseif ( $net_after_discount < $expected_ht ) {
			$diff         = $this->round_money( $expected_ht - $net_after_discount, $decimals );
			$lines[]      = $this->make_normalized_line( __( 'Order adjustment', 'xalantis' ), 1.0, $diff, 0.0, $decimals, null, $currency );
			$lines_ht_sum = $this->round_money( $lines_ht_sum + $diff, $decimals );
		}

		$header_tax_amount = 0.0;
		$use_line_taxes    = false;

		if ( $order_tax > 0.0 ) {
			$discount_ratio = $lines_ht_sum > 0.0 ? min( 1.0, max( 0.0, $header_discount / $lines_ht_sum ) ) : 0.0;
			$simulated_tax  = 0.0;

			foreach ( $lines as $line ) {
				$rate = (float) $line['tax_percent'];
				if ( $rate <= 0.0 ) {
					continue;
				}
				$base          = $this->round_money( $line['_line_ht'] * ( 1.0 - $discount_ratio ), $decimals );
				$simulated_tax = $this->round_money( $simulated_tax + $this->round_money( $base * ( $rate / 100.0 ), $decimals ), $decimals );
			}

			if ( abs( $simulated_tax - $order_tax ) < 0.00001 ) {
				$use_line_taxes = true;
			} else {
				$header_tax_amount = $order_tax;
			}
		}

		$api_lines = array();
		foreach ( $lines as $line ) {
			$line_rate = $use_line_taxes ? (float) $line['tax_percent'] : 0.0;
			$line_code = $this->resolve_line_tax_code( $line_rate, $use_line_taxes, $order_tax, $tax_code_cfg );

			$clean_line = array(
				'name'        => $line['name'],
				'quantity'    => $line['quantity'],
				'unit_price'  => $line['unit_price'],
				'tax_percent' => $line_rate,
			);

			if ( null !== $line['description'] && '' !== $line['description'] ) {
				$clean_line['description'] = $line['description'];
			}
			if ( null !== $line_code ) {
				$clean_line['tax_code'] = $line_code;
			}

			$api_lines[] = $clean_line;
		}

		$issue_date = $this->resolve_order_date_ymd( $order );
		$payload    = array(
			'external_order_id'     => 'wc-order-' . $order_id,
			'external_order_number' => substr( $order_number, 0, 180 ),
			'customer'              => $this->extract_customer_payload( $order, $email ),
			'title'                 => substr(
				sprintf(
					/* translators: %s: WooCommerce order number. */
					__( 'WooCommerce Order #%s', 'xalantis' ),
					$order_number
				),
				0,
				255
			),
			'currency'              => $currency,
			'issue_date'            => $issue_date,
			'due_date'              => $issue_date,
			'discount_amount'       => $this->format_money( $header_discount, $decimals ),
			'tax_percent'           => 0,
			'tax_amount'            => $this->format_money( $header_tax_amount, $decimals ),
			'issue'                 => true,
			'lines'                 => $api_lines,
		);

		$customer_note = trim( sanitize_textarea_field( $this->str_method( $order, 'get_customer_note' ) ) );
		if ( '' !== $customer_note ) {
			$payload['notes'] = substr( $customer_note, 0, 4000 );
		}

		return $payload;
	}

	/**
	 * Builds a single invoice line guaranteeing quantity * unit_price == rounded line HT.
	 *
	 * @param string      $name     Item display name.
	 * @param float       $qty      Item quantity.
	 * @param float       $line_ht  Rounded post-discount HT total for the line.
	 * @param float       $line_tax Unrounded or rounded tax amount for the line.
	 * @param int         $decimals Currency decimals (0 or 2).
	 * @param object|null $item     Optional WC_Order_Item_Product for SKU/discount description.
	 * @param string      $currency Currency code.
	 * @return array{name: string, description: string|null, quantity: float|int, unit_price: string, tax_percent: float, _line_ht: float}
	 */
	private function make_normalized_line(
		string $name,
		float $qty,
		float $line_ht,
		float $line_tax,
		int $decimals,
		?object $item,
		string $currency
	): array {
		$unit_candidate = $qty > 0.0 ? $this->round_money( $line_ht / $qty, $decimals ) : $line_ht;
		$reconstructed  = $this->round_money( $unit_candidate * $qty, $decimals );

		if ( abs( $reconstructed - $line_ht ) < 0.00001 ) {
			$final_qty        = ( floor( $qty ) === $qty ) ? (int) $qty : round( $qty, 2 );
			$final_unit_price = $unit_candidate;
			$final_name       = $name;
		} else {
			$qty_label        = ( floor( $qty ) === $qty ) ? (string) (int) $qty : (string) round( $qty, 2 );
			$final_qty        = 1;
			$final_unit_price = $line_ht;
			$final_name       = substr( $qty_label . ' × ' . $name, 0, 255 );
		}

		$tax_percent = 0.0;
		if ( $line_ht > 0.0 && $line_tax > 0.0 ) {
			$raw_rate    = ( $line_tax / $line_ht ) * 100.0;
			$nearest_50  = round( $raw_rate * 2.0 ) / 2.0;
			$tax_percent = abs( $raw_rate - $nearest_50 ) <= 0.08 ? $nearest_50 : round( $raw_rate, 2 );
			$tax_percent = min( 100.0, max( 0.0, $tax_percent ) );
		}

		$desc_parts = array();
		if ( null !== $item ) {
			if ( method_exists( $item, 'get_product' ) ) {
				$product = $item->get_product();
				if ( is_object( $product ) && method_exists( $product, 'get_sku' ) ) {
					$sku = trim( sanitize_text_field( (string) $product->get_sku() ) );
					if ( '' !== $sku ) {
						$desc_parts[] = 'SKU: ' . $sku;
					}
				}
			}

			if ( method_exists( $item, 'get_subtotal' ) ) {
				$subtotal = $this->round_money( (float) $item->get_subtotal(), $decimals );
				if ( $subtotal > $line_ht ) {
					$saved        = $this->format_money( $subtotal - $line_ht, $decimals );
					$desc_parts[] = sprintf(
						/* translators: 1: discount amount, 2: currency code. */
						__( 'Discount applied: -%1$s %2$s', 'xalantis' ),
						$saved,
						$currency
					);
				}
			}
		}

		return array(
			'name'        => $final_name,
			'description' => array() !== $desc_parts ? substr( implode( ' | ', $desc_parts ), 0, 2000 ) : null,
			'quantity'    => $final_qty,
			'unit_price'  => $this->format_money( $final_unit_price, $decimals ),
			'tax_percent' => $tax_percent,
			'_line_ht'    => $line_ht,
		);
	}

	/**
	 * Builds the POST /api/v1/finance/invoices/{uuid}/payments payload.
	 *
	 * @param object $order          WooCommerce order instance.
	 * @param int    $order_id       Order ID.
	 * @param string $currency       3-letter uppercase ISO currency code.
	 * @param int    $decimals       Currency decimals (0 or 2).
	 * @param float  $payable_amount Rounded amount to record.
	 * @return array<string, mixed>
	 */
	private function build_payment_payload(
		object $order,
		int $order_id,
		string $currency,
		int $decimals,
		float $payable_amount
	): array {
		$settings       = $this->site_settings->all();
		$order_number   = $this->order_number( $order, $order_id );
		$transaction_id = trim( sanitize_text_field( $this->str_method( $order, 'get_transaction_id' ) ) );
		$external_tx_id = '' !== $transaction_id
			? substr( 'wc-tx-' . $order_id . '-' . $transaction_id, 0, 180 )
			: 'wc-order-payment-' . $order_id;

		$gateway_title = trim( sanitize_text_field( $this->str_method( $order, 'get_payment_method_title' ) ) );
		$reference     = '' !== $transaction_id
			? sprintf( 'WC #%s (%s)', $order_number, $transaction_id )
			: ( '' !== $gateway_title ? sprintf( 'WC #%s (%s)', $order_number, $gateway_title ) : sprintf( 'WC #%s', $order_number ) );

		$payload = array(
			'amount'                  => $this->format_money( $payable_amount, $decimals ),
			'currency'                => $currency,
			'method'                  => $this->resolve_payment_method( $order, $settings ),
			'external_transaction_id' => $external_tx_id,
			'external_order_id'       => 'wc-order-' . $order_id,
			'paid_at'                 => $this->resolve_iso_timestamp( $order, 'get_date_paid' ),
			'reference'               => substr( $reference, 0, 255 ),
		);

		$wallet_uuid = isset( $settings['woocommerce_finance_wallet_uuid'] ) && is_string( $settings['woocommerce_finance_wallet_uuid'] )
			? $settings['woocommerce_finance_wallet_uuid']
			: '';
		if ( '' !== $wallet_uuid ) {
			$payload['wallet_sub_account_uuid'] = $wallet_uuid;
		}

		return $payload;
	}

	/**
	 * Extracts normalized billing customer attributes for POST /api/v1/finance/invoices.
	 *
	 * @param object $order WooCommerce order instance.
	 * @param string $email Validated lowercase billing email.
	 * @return array<string, string>
	 */
	private function extract_customer_payload( object $order, string $email ): array {
		$addr_1       = trim( sanitize_text_field( $this->str_method( $order, 'get_billing_address_1' ) ) );
		$addr_2       = trim( sanitize_text_field( $this->str_method( $order, 'get_billing_address_2' ) ) );
		$full_address = trim( $addr_1 . ( '' !== $addr_2 ? ', ' . $addr_2 : '' ) );
		$country      = strtoupper( trim( sanitize_text_field( $this->str_method( $order, 'get_billing_country' ) ) ) );

		$customer = array(
			'email' => $email,
		);

		$fields = array(
			'first_name'  => array( $this->str_method( $order, 'get_billing_first_name' ), 150 ),
			'last_name'   => array( $this->str_method( $order, 'get_billing_last_name' ), 150 ),
			'company'     => array( $this->str_method( $order, 'get_billing_company' ), 150 ),
			'phone'       => array( $this->str_method( $order, 'get_billing_phone' ), 40 ),
			'address'     => array( $full_address, 255 ),
			'city'        => array( $this->str_method( $order, 'get_billing_city' ), 120 ),
			'postal_code' => array( $this->str_method( $order, 'get_billing_postcode' ), 40 ),
			'state'       => array( $this->str_method( $order, 'get_billing_state' ), 120 ),
		);

		foreach ( $fields as $key => $spec ) {
			$clean = substr( trim( sanitize_text_field( $spec[0] ) ), 0, $spec[1] );
			if ( '' !== $clean ) {
				$customer[ $key ] = $clean;
			}
		}

		if ( 1 === preg_match( '/^[A-Z]{2}\z/', $country ) ) {
			$customer['country_code'] = $country;
		}

		foreach ( self::VAT_META_KEYS as $vat_key ) {
			$candidate = trim( sanitize_text_field( $this->get_order_meta( $order, $vat_key ) ) );
			if ( '' !== $candidate ) {
				$customer['vat_number'] = substr( $candidate, 0, 80 );
				break;
			}
		}

		return $customer;
	}

	/**
	 * Determines whether a WooCommerce order has actually been paid.
	 *
	 * Offline gateways (COD, bank transfer, cheque) often move to "processing" at checkout
	 * before funds are collected; their payment is only recorded once date_paid/transaction_id
	 * is set or the order reaches "completed".
	 *
	 * @param object $order WooCommerce order instance.
	 */
	private function is_order_paid( object $order ): bool {
		$status = strtolower( trim( $this->str_method( $order, 'get_status' ) ) );
		if ( 'completed' === $status ) {
			return true;
		}

		if ( method_exists( $order, 'get_date_paid' ) && null !== $order->get_date_paid() && '' !== (string) $this->format_date_object( $order->get_date_paid(), 'U' ) ) {
			return true;
		}

		if ( '' !== trim( $this->str_method( $order, 'get_transaction_id' ) ) ) {
			return true;
		}

		if ( in_array( $status, array( 'on-hold', 'pending', 'failed', 'cancelled', 'checkout-draft' ), true ) ) {
			return false;
		}

		$gateway = strtolower( trim( $this->str_method( $order, 'get_payment_method' ) ) );
		if ( in_array( $gateway, self::UNPAID_IN_PROCESSING_GATEWAYS, true ) ) {
			return false;
		}

		return 'processing' === $status;
	}

	/**
	 * Maps a WooCommerce payment gateway slug to a Xalantis FinancePaymentMethod value.
	 *
	 * @param object               $order    WooCommerce order instance.
	 * @param array<string, mixed> $settings Sanitized plugin settings.
	 */
	private function resolve_payment_method( object $order, array $settings ): string {
		$gateway = strtolower( trim( $this->str_method( $order, 'get_payment_method' ) ) );

		if ( '' !== $gateway ) {
			if ( 'cod' === $gateway || false !== strpos( $gateway, 'cash' ) ) {
				return 'cash';
			}
			if ( 'cheque' === $gateway || false !== strpos( $gateway, 'check' ) ) {
				return 'cheque';
			}
			if ( 'bacs' === $gateway || false !== strpos( $gateway, 'sepa' ) || false !== strpos( $gateway, 'wire' ) || false !== strpos( $gateway, 'transfer' ) || false !== strpos( $gateway, 'virement' ) ) {
				return 'bank_transfer';
			}
			foreach ( array( 'wave', 'orange', 'mtn', 'moov', 'momo', 'mobile_money', 'cinetpay', 'fedapay', 'paydunya', 'pawapay', 'kkiapay', 'bizao', 'sycapay' ) as $momo_hint ) {
				if ( false !== strpos( $gateway, $momo_hint ) ) {
					return 'mobile_money';
				}
			}
			foreach ( array( 'stripe', 'paypal', 'card', 'woocommerce_payments', 'payplug', 'mollie', 'adyen', 'braintree', 'square', 'monetico', 'systempay', 'payzen', 'flutterwave', 'paystack' ) as $card_hint ) {
				if ( false !== strpos( $gateway, $card_hint ) ) {
					return 'card';
				}
			}
		}

		$fallback = isset( $settings['woocommerce_finance_payment_method'] ) && is_string( $settings['woocommerce_finance_payment_method'] )
			? $settings['woocommerce_finance_payment_method']
			: 'card';

		return in_array( $fallback, SiteSettings::SUPPORTED_FINANCE_PAYMENT_METHODS, true ) ? $fallback : 'card';
	}

	/**
	 * Resolves the optional DGI/FNE FinanceTaxCode for an invoice line.
	 *
	 * @param float  $line_rate      Line tax rate percentage.
	 * @param bool   $use_line_taxes Whether per-line tax rates are active on this invoice.
	 * @param float  $order_tax      Total order tax.
	 * @param string $configured     Configured tax code from SiteSettings.
	 */
	private function resolve_line_tax_code( float $line_rate, bool $use_line_taxes, float $order_tax, string $configured ): ?string {
		if ( '' === $configured || ! in_array( $configured, SiteSettings::SUPPORTED_FINANCE_TAX_CODES, true ) ) {
			return null;
		}

		if ( in_array( $configured, array( 'TVA', 'TVAB' ), true ) ) {
			return ( $use_line_taxes && $line_rate > 0.0 ) ? $configured : null;
		}

		return ( 0.0 === $order_tax && $line_rate <= 0.0 ) ? $configured : null;
	}

	/**
	 * Schedules a bounded WP-Cron retry when step-1 invoice creation fails transiently.
	 *
	 * @param object   $order               WooCommerce order instance.
	 * @param int      $order_id            Order ID.
	 * @param int|null $retry_after_seconds Optional server Retry-After delay.
	 */
	private function schedule_order_retry( object $order, int $order_id, ?int $retry_after_seconds ): void {
		$attempts = (int) $this->get_order_meta( $order, self::RETRY_ATTEMPTS_META );
		if ( $attempts >= self::MAX_RETRY_ATTEMPTS ) {
			return;
		}

		$next_attempt = $attempts + 1;
		$this->set_order_meta( $order, self::RETRY_ATTEMPTS_META, (string) $next_attempt );
		$this->save_order( $order );

		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}

		$idx   = min( count( self::RETRY_BACKOFF_SECONDS ) - 1, max( 0, $next_attempt - 1 ) );
		$delay = self::RETRY_BACKOFF_SECONDS[ $idx ];
		if ( null !== $retry_after_seconds && $retry_after_seconds > 0 ) {
			$delay = min( 3600, max( $delay, $retry_after_seconds ) );
		}

		$args = array( $order_id );
		if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( self::RETRY_ORDER_CRON_HOOK, $args ) ) {
			return;
		}

		wp_schedule_single_event( time() + $delay, self::RETRY_ORDER_CRON_HOOK, $args );
	}

	/**
	 * Resolves a WooCommerce order or refund object from an ID or object instance.
	 *
	 * @param mixed $order_or_id Order/refund ID or object.
	 * @return object|null
	 */
	private function resolve_order( $order_or_id ): ?object {
		if ( is_object( $order_or_id ) ) {
			return $order_or_id;
		}

		if ( is_numeric( $order_or_id ) && function_exists( 'wc_get_order' ) ) {
			$resolved = wc_get_order( (int) $order_or_id );
			return is_object( $resolved ) ? $resolved : null;
		}

		return null;
	}

	/**
	 * Resolves a YYYY-MM-DD issue date from the order creation date (or current UTC date).
	 *
	 * @param object $order WooCommerce order instance.
	 */
	private function resolve_order_date_ymd( object $order ): string {
		if ( method_exists( $order, 'get_date_created' ) ) {
			$formatted = $this->format_date_object( $order->get_date_created(), 'Y-m-d' );
			if ( null !== $formatted && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $formatted ) ) {
				return $formatted;
			}
		}

		return gmdate( 'Y-m-d' );
	}

	/**
	 * Resolves a UTC ISO-8601 timestamp capped at current time (satisfying before_or_equal:now).
	 *
	 * @param object $entity      Order or refund object.
	 * @param string $date_method Getter method name (for example "get_date_paid").
	 */
	private function resolve_iso_timestamp( object $entity, string $date_method ): string {
		$now = time();

		if ( method_exists( $entity, $date_method ) ) {
			$raw_ts = $this->format_date_object( $entity->{$date_method}(), 'U' );
			if ( null !== $raw_ts && is_numeric( $raw_ts ) ) {
				$ts = min( $now, max( 1, (int) $raw_ts ) );
				return gmdate( 'Y-m-d\TH:i:s\Z', $ts );
			}
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $now );
	}

	/**
	 * Formats a WC_DateTime, DateTimeInterface or Unix timestamp string using gmdate().
	 *
	 * @param mixed  $date_value Candidate date object or string.
	 * @param string $format     PHP gmdate() format.
	 */
	private function format_date_object( $date_value, string $format ): ?string {
		if ( is_object( $date_value ) && method_exists( $date_value, 'getTimestamp' ) ) {
			return gmdate( $format, (int) $date_value->getTimestamp() );
		}

		if ( is_string( $date_value ) && '' !== trim( $date_value ) ) {
			$parsed = strtotime( $date_value );
			if ( false !== $parsed ) {
				return gmdate( $format, $parsed );
			}
		}

		return null;
	}

	/**
	 * Returns 0 for ISO-4217 zero-decimal currencies and 2 otherwise.
	 *
	 * @param string $currency Uppercase currency code.
	 */
	private function currency_decimals( string $currency ): int {
		return in_array( $currency, self::ZERO_DECIMAL_CURRENCIES, true ) ? 0 : 2;
	}

	/**
	 * Rounds a monetary amount to currency decimals.
	 *
	 * @param float $amount   Raw amount.
	 * @param int   $decimals Fraction digits.
	 */
	private function round_money( float $amount, int $decimals ): float {
		return round( $amount, $decimals );
	}

	/**
	 * Formats a monetary amount matching Xalantis's strict /^\d{1,12}(?:\.\d{1,2})?$/ validation rule.
	 *
	 * @param float $amount   Monetary value.
	 * @param int   $decimals Fraction digits (0 or 2).
	 */
	private function format_money( float $amount, int $decimals ): string {
		return number_format( max( 0.0, $this->round_money( $amount, $decimals ) ), $decimals, '.', '' );
	}

	/**
	 * Returns the human-readable order number, falling back to the numeric order ID.
	 *
	 * @param object $order    WooCommerce order instance.
	 * @param int    $order_id Numeric order ID.
	 */
	private function order_number( object $order, int $order_id ): string {
		$num = trim( $this->str_method( $order, 'get_order_number' ) );
		return '' !== $num ? $num : (string) $order_id;
	}

	/**
	 * Reads a string HPOS metadata entry from an order object.
	 *
	 * @param object $order WooCommerce order instance.
	 * @param string $key   Meta key.
	 */
	private function get_order_meta( object $order, string $key ): string {
		if ( ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}

		$val = $order->get_meta( $key, true );

		return is_scalar( $val ) ? trim( (string) $val ) : '';
	}

	/**
	 * Updates an HPOS metadata entry on an order object.
	 *
	 * @param object $order WooCommerce order instance.
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 */
	private function set_order_meta( object $order, string $key, string $value ): void {
		if ( method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( $key, $value );
		}
	}

	/**
	 * Persists pending metadata changes on a WooCommerce order object.
	 *
	 * @param object $order WooCommerce order instance.
	 */
	private function save_order( object $order ): void {
		if ( method_exists( $order, 'save' ) ) {
			$order->save();
		}
	}

	/**
	 * Appends a private merchant note to the WooCommerce order timeline when supported.
	 *
	 * @param object $order WooCommerce order instance.
	 * @param string $note  Human-readable note text.
	 */
	private function add_order_note( object $order, string $note ): void {
		if ( method_exists( $order, 'add_order_note' ) ) {
			$order->add_order_note( $note );
		}
	}

	/**
	 * Calls a string-returning getter on a duck-typed WooCommerce object if available.
	 *
	 * @param object $target   Target object.
	 * @param string $method   Method name.
	 * @param string $fallback Fallback string.
	 */
	private function str_method( object $target, string $method, string $fallback = '' ): string {
		if ( ! method_exists( $target, $method ) ) {
			return $fallback;
		}

		$value = $target->{$method}();

		return is_scalar( $value ) ? (string) $value : $fallback;
	}

	/**
	 * Calls an int-returning getter on a duck-typed WooCommerce object if available.
	 *
	 * @param object $target Target object.
	 * @param string $method Method name.
	 */
	private function int_method( object $target, string $method ): int {
		if ( ! method_exists( $target, $method ) ) {
			return 0;
		}

		$value = $target->{$method}();

		return is_numeric( $value ) ? (int) $value : 0;
	}
}
