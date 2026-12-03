<?php
/**
 * WooCommerce connector: CRM customer/order sync, Xalantis Finance invoicing, checkout double opt-in, SAV tickets & Live Chat context.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Integrations;

use WP_User;
use Xalantis\WordPress\Frontend\FrontendAssets;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates WooCommerce with Xalantis CRM, Finance, Service Desk, Live Chat and Automation Webhooks.
 *
 * Uses HPOS-compatible order methods ($order->get_meta() / update_meta_data()) without
 * hardcoding compile-time WooCommerce class types so the plugin works with or without WooCommerce.
 */
final class WooCommerceIntegration {

	public const ORDER_TICKET_ACTION = 'xalantis_wc_order_ticket';

	private const ORDER_SYNCED_META = '_xalantis_crm_synced';

	private const CHECKOUT_OPTIN_FIELD = 'xalantis_wc_newsletter_optin';

	private const CHECKOUT_OPTIN_META = '_xalantis_newsletter_optin';

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Shared CRM & Ticket intake service.
	 *
	 * @var LeadTicketIntakeService
	 */
	private LeadTicketIntakeService $intake_service;

	/**
	 * Diagnostic sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $sync_logger;

	/**
	 * Optional Xalantis Finance invoice, payment & credit-note sync service.
	 *
	 * @var WooCommerceFinanceSyncService|null
	 */
	private ?WooCommerceFinanceSyncService $finance_sync;

	/**
	 * Builds the WooCommerce integration.
	 *
	 * @param SiteSettings                       $site_settings  Site settings.
	 * @param LeadTicketIntakeService            $intake_service Shared intake service.
	 * @param SyncLogger                         $sync_logger    Sync logger.
	 * @param WooCommerceFinanceSyncService|null $finance_sync   Optional Finance sync service.
	 */
	public function __construct(
		SiteSettings $site_settings,
		LeadTicketIntakeService $intake_service,
		SyncLogger $sync_logger,
		?WooCommerceFinanceSyncService $finance_sync = null
	) {
		$this->site_settings  = $site_settings;
		$this->intake_service = $intake_service;
		$this->sync_logger    = $sync_logger;
		$this->finance_sync   = $finance_sync;
	}

	/**
	 * Registers WooCommerce hooks when WooCommerce is active or configured.
	 */
	public function register(): void {
		add_filter( 'xalantis_livechat_custom_attributes', array( $this, 'enrich_livechat_attributes' ), 10, 2 );

		if ( null !== $this->finance_sync ) {
			$this->finance_sync->register();
		}

		$settings            = $this->site_settings->all();
		$sync_crm_or_webhook = ! empty( $settings['woocommerce_sync_customers'] )
			|| ! empty( $settings['woocommerce_sync_orders'] )
			|| '' !== (string) $settings['woocommerce_automation_webhook_url'];
		$sync_finance        = ! empty( $settings['woocommerce_sync_finance'] ) && null !== $this->finance_sync;

		if ( ! empty( $settings['woocommerce_checkout_optin'] ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_checkout_optin_checkbox' ) );
			add_action( 'woocommerce_checkout_create_order', array( $this, 'capture_checkout_optin_meta' ), 10, 1 );
		}

		if ( $sync_crm_or_webhook || $sync_finance ) {
			add_action( 'woocommerce_payment_complete', array( $this, 'on_order_paid_or_completed' ), 10, 1 );
			add_action( 'woocommerce_order_status_processing', array( $this, 'on_order_paid_or_completed' ), 10, 1 );
			add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_paid_or_completed' ), 10, 1 );
		}

		if ( $sync_finance ) {
			add_action( 'woocommerce_order_status_on-hold', array( $this, 'on_order_on_hold' ), 10, 1 );
			add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 10, 2 );
			add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_order_finance_summary' ), 15, 1 );
		}

		if ( ! empty( $settings['woocommerce_order_tickets'] ) ) {
			add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_order_support_form' ), 20, 1 );
			add_action( 'admin_post_' . self::ORDER_TICKET_ACTION, array( $this, 'handle_order_support_submission' ) );
		}
	}

	/**
	 * Action hook callback delegating to handle_order_paid_or_completed().
	 *
	 * @param mixed $order_or_id Order ID or WC_Order instance.
	 */
	public function on_order_paid_or_completed( $order_or_id ): void {
		$this->handle_order_paid_or_completed( $order_or_id );
	}

	/**
	 * Action hook callback issuing an unpaid invoice when an offline order (BACS, cheque) enters on-hold.
	 *
	 * @param mixed $order_or_id Order ID or WC_Order instance.
	 */
	public function on_order_on_hold( $order_or_id ): void {
		$this->handle_order_on_hold( $order_or_id );
	}

	/**
	 * Issues an unpaid Xalantis Finance invoice for a confirmed order awaiting offline payment.
	 *
	 * @param mixed $order_or_id Order ID or WC_Order instance.
	 */
	public function handle_order_on_hold( $order_or_id ): bool {
		if ( null === $this->finance_sync || empty( $this->site_settings->all()['woocommerce_sync_finance'] ) ) {
			return false;
		}

		$order = $this->resolve_order( $order_or_id );

		return null !== $order && $this->finance_sync->sync_order( $order );
	}

	/**
	 * Action hook callback delegating to handle_order_refunded().
	 *
	 * @param mixed $order_id  WooCommerce order ID or instance.
	 * @param mixed $refund_id WooCommerce refund ID or instance.
	 */
	public function on_order_refunded( $order_id, $refund_id ): void {
		$this->handle_order_refunded( $order_id, $refund_id );
	}

	/**
	 * Appends WooCommerce customer metrics and cart count to Live Chat custom attributes.
	 *
	 * @param array<string, scalar> $attributes Existing attributes.
	 * @param WP_User               $user       Logged-in WordPress user.
	 * @return array<string, scalar>
	 */
	public function enrich_livechat_attributes( array $attributes, WP_User $user ): array {
		if ( function_exists( 'wc_get_customer_order_count' ) ) {
			$attributes['wc_orders_count'] = wc_get_customer_order_count( (int) $user->ID );
		}

		if ( function_exists( 'wc_get_customer_total_spent' ) ) {
			$attributes['wc_total_spent'] = wc_get_customer_total_spent( (int) $user->ID );
		}

		if ( function_exists( 'WC' ) ) {
			$wc = WC();
			if ( is_object( $wc ) && isset( $wc->cart ) && is_object( $wc->cart ) && method_exists( $wc->cart, 'get_cart_contents_count' ) ) {
				$attributes['wc_cart_items'] = (int) $wc->cart->get_cart_contents_count();
			}
		}

		return $attributes;
	}

	/**
	 * Renders the double opt-in newsletter consent checkbox on WooCommerce checkout.
	 */
	public function render_checkout_optin_checkbox(): void {
		?>
		<p class="form-row form-row-wide xalantis-wc-optin">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
				<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="<?php echo esc_attr( self::CHECKOUT_OPTIN_FIELD ); ?>" value="1" />
				<span><?php esc_html_e( 'Subscribe to our newsletter (a confirmation email will be sent).', 'xalantis' ); ?></span>
			</label>
		</p>
		<?php
	}

	/**
	 * Stores the customer's checkout opt-in choice on the HPOS order metadata.
	 *
	 * @param mixed $order WC_Order instance.
	 */
	public function capture_checkout_optin_meta( $order ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Invoked inside WooCommerce's verified checkout pipeline.
		if ( empty( $_POST[ self::CHECKOUT_OPTIN_FIELD ] ) || ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}

		$order->update_meta_data( self::CHECKOUT_OPTIN_META, '1' );
	}

	/**
	 * Syncs a paid/completed WooCommerce order to Xalantis CRM, Finance and optional Automation Webhook.
	 *
	 * @param mixed $order_or_id Order ID or WC_Order instance.
	 */
	public function handle_order_paid_or_completed( $order_or_id ): bool {
		$order = $this->resolve_order( $order_or_id );

		if ( null === $order ) {
			return false;
		}

		$snapshot = $this->extract_order_snapshot( $order );

		if ( '' === $snapshot['email'] ) {
			return false;
		}

		$settings           = $this->site_settings->all();
		$crm_already_synced = method_exists( $order, 'get_meta' ) && '1' === (string) $order->get_meta( self::ORDER_SYNCED_META, true );
		$crm_synced         = false;

		if ( ! $crm_already_synced ) {
			if ( ! empty( $settings['woocommerce_sync_customers'] ) || ! empty( $settings['woocommerce_sync_orders'] ) ) {
				$pipeline_uuid = ! empty( $settings['woocommerce_sync_orders'] ) ? (string) $settings['woocommerce_pipeline_uuid'] : '';
				$stage_uuid    = ! empty( $settings['woocommerce_sync_orders'] ) ? (string) $settings['woocommerce_stage_uuid'] : '';

				$crm_synced = $this->intake_service->submit(
					array(
						'destination'        => 'crm',
						'source'             => 'woocommerce',
						'email'              => $snapshot['email'],
						'first_name'         => $snapshot['first_name'],
						'last_name'          => $snapshot['last_name'],
						'phone'              => $snapshot['phone'],
						'company'            => $snapshot['company'],
						'subject'            => sprintf( 'WooCommerce #%s (%s %s)', $snapshot['order_number'], $snapshot['total'], $snapshot['currency'] ),
						'message'            => $snapshot['items_summary'],
						'deal_amount'        => $snapshot['total'],
						'pipeline_uuid'      => $pipeline_uuid,
						'stage_uuid'         => $stage_uuid,
						'newsletter_consent' => $snapshot['optin'],
						'topic_uuid'         => (string) $settings['woocommerce_checkout_topic_uuid'],
						'source_url'         => home_url( '/' ),
					)
				);
			}

			$automation_url = (string) $settings['woocommerce_automation_webhook_url'];
			if ( '' !== $automation_url ) {
				$this->dispatch_automation_webhook( $automation_url, $snapshot );
				$crm_synced = true;
			}

			if ( $crm_synced && method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save' ) ) {
				$order->update_meta_data( self::ORDER_SYNCED_META, '1' );
				$order->save();
			}
		}

		$finance_synced = false;
		if ( ! empty( $settings['woocommerce_sync_finance'] ) && null !== $this->finance_sync ) {
			$finance_synced = $this->finance_sync->sync_order( $order );
		}

		return $crm_already_synced || $crm_synced || $finance_synced;
	}

	/**
	 * Syncs a partial or full WooCommerce refund to Xalantis Finance as a credit note.
	 *
	 * @param mixed $order_or_id  WooCommerce order ID or instance.
	 * @param mixed $refund_or_id WooCommerce refund ID or instance.
	 */
	public function handle_order_refunded( $order_or_id, $refund_or_id ): bool {
		if ( null === $this->finance_sync || empty( $this->site_settings->all()['woocommerce_sync_finance'] ) ) {
			return false;
		}

		return $this->finance_sync->sync_refund( $order_or_id, $refund_or_id );
	}

	/**
	 * Renders Xalantis invoice and credit-note references on My Account > Order Details.
	 *
	 * @param mixed $order WC_Order instance.
	 */
	public function render_order_finance_summary( $order ): void {
		if ( ! is_user_logged_in() || ! is_object( $order ) || ! method_exists( $order, 'get_customer_id' ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}

		if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}

		$invoice_number = trim( (string) $order->get_meta( WooCommerceFinanceSyncService::INVOICE_NUMBER_META, true ) );
		$invoice_status = trim( (string) $order->get_meta( WooCommerceFinanceSyncService::INVOICE_STATUS_META, true ) );
		$credit_notes   = trim( (string) $order->get_meta( WooCommerceFinanceSyncService::CREDIT_NOTES_META, true ) );

		if ( '' === $invoice_number && '' === $credit_notes ) {
			return;
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$status_labels = array(
			'paid'             => __( 'Paid', 'xalantis' ),
			'issued'           => __( 'Issued', 'xalantis' ),
			'partially_paid'   => __( 'Partially paid', 'xalantis' ),
			'credited'         => __( 'Credited', 'xalantis' ),
			'overdue'          => __( 'Overdue', 'xalantis' ),
			'pending_approval' => __( 'Pending approval', 'xalantis' ),
		);
		$status_label  = isset( $status_labels[ $invoice_status ] ) ? $status_labels[ $invoice_status ] : '';
		?>
		<section class="xalantis-wc-finance-summary" aria-label="<?php esc_attr_e( 'Accounting documents', 'xalantis' ); ?>">
			<h2><?php esc_html_e( 'Accounting documents', 'xalantis' ); ?></h2>
			<dl class="xalantis-wc-finance-list">
				<?php if ( '' !== $invoice_number ) : ?>
					<div class="xalantis-wc-finance-row">
						<dt><?php esc_html_e( 'Invoice reference', 'xalantis' ); ?></dt>
						<dd>
							<code><?php echo esc_html( $invoice_number ); ?></code>
							<?php if ( '' !== $status_label ) : ?>
								<span class="xalantis-job-tag"><?php echo esc_html( $status_label ); ?></span>
							<?php endif; ?>
						</dd>
					</div>
				<?php endif; ?>
				<?php if ( '' !== $credit_notes ) : ?>
					<div class="xalantis-wc-finance-row">
						<dt><?php esc_html_e( 'Credit notes', 'xalantis' ); ?></dt>
						<dd><code><?php echo esc_html( $credit_notes ); ?></code></dd>
					</div>
				<?php endif; ?>
			</dl>
		</section>
		<?php
	}

	/**
	 * Renders an inline SAV support ticket form on the customer's My Account Order Details screen.
	 *
	 * @param mixed $order WC_Order instance.
	 */
	public function render_order_support_form( $order ): void {
		if ( ! is_user_logged_in() || ! is_object( $order ) || ! method_exists( $order, 'get_customer_id' ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$order_id     = (int) $order->get_id();
		$order_number = method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : (string) $order_id;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only feedback flag.
		$created = isset( $_GET['xalantis_ticket_created'] ) && '1' === $_GET['xalantis_ticket_created'];
		?>
		<section class="xalantis-wc-order-support">
			<h2><?php esc_html_e( 'Need help with this order?', 'xalantis' ); ?></h2>
			<?php if ( $created ) : ?>
				<p class="xalantis-contact-feedback" role="status">
					<?php esc_html_e( 'Your support request for this order has been sent to our team.', 'xalantis' ); ?>
				</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="xalantis-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ORDER_TICKET_ACTION ); ?>" />
				<input type="hidden" name="xalantis_order_id" value="<?php echo esc_attr( (string) $order_id ); ?>" />
				<?php wp_nonce_field( self::ORDER_TICKET_ACTION . '_' . $order_id, 'xalantis_wc_ticket_nonce' ); ?>
				<p class="xalantis-field">
					<label for="xalantis-wc-ticket-message">
						<?php
						printf(
							/* translators: %s: WooCommerce order number. */
							esc_html__( 'Describe your issue regarding order #%s', 'xalantis' ),
							esc_html( $order_number )
						);
						?>
					</label>
					<textarea id="xalantis-wc-ticket-message" name="xalantis_message" required maxlength="4000"></textarea>
				</p>
				<p class="xalantis-actions">
					<button type="submit" class="xalantis-button"><?php esc_html_e( 'Open a support ticket', 'xalantis' ); ?></button>
				</p>
			</form>
		</section>
		<?php
	}

	/**
	 * Handles authenticated SAV ticket creation from My Account > Order Details.
	 */
	public function handle_order_support_submission(): void {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Authentication required.', 'xalantis' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below with order-specific action.
		$order_id = isset( $_POST['xalantis_order_id'] ) ? absint( $_POST['xalantis_order_id'] ) : 0;
		check_admin_referer( self::ORDER_TICKET_ACTION . '_' . $order_id, 'xalantis_wc_ticket_nonce' );

		$order = $this->resolve_order( $order_id );
		if ( null === $order || ! method_exists( $order, 'get_customer_id' ) || (int) $order->get_customer_id() !== get_current_user_id() ) {
			wp_die( esc_html__( 'You are not allowed to access this order.', 'xalantis' ), '', array( 'response' => 403 ) );
		}

		$raw_msg = isset( $_POST['xalantis_message'] ) && is_string( $_POST['xalantis_message'] )
			? sanitize_textarea_field( wp_unslash( $_POST['xalantis_message'] ) )
			: '';

		$snapshot = $this->extract_order_snapshot( $order );
		if ( '' !== trim( $raw_msg ) && '' !== $snapshot['email'] ) {
			$this->intake_service->submit(
				array(
					'destination' => 'ticket',
					'source'      => 'woocommerce_sav',
					'email'       => $snapshot['email'],
					'first_name'  => $snapshot['first_name'],
					'last_name'   => $snapshot['last_name'],
					'phone'       => $snapshot['phone'],
					'subject'     => sprintf( 'SAV Order #%s', $snapshot['order_number'] ),
					'message'     => trim( $raw_msg ) . "\n\n---\n" . $snapshot['items_summary'],
				)
			);
		}

		$return_url = UrlNormalizer::absolute_local_url( wp_get_referer(), home_url( '/' ) );
		wp_safe_redirect( add_query_arg( 'xalantis_ticket_created', '1', $return_url ) );
		exit;
	}

	/**
	 * Sends an order payload to Xalantis's inbound Automation Webhook (/webhooks/automations/{uuid}/{token}).
	 *
	 * @param string               $webhook_url Validated Xalantis automation webhook URL.
	 * @param array<string, mixed> $snapshot    Normalized order snapshot.
	 */
	private function dispatch_automation_webhook( string $webhook_url, array $snapshot ): void {
		$encoded = wp_json_encode(
			array(
				'event'        => 'woocommerce.order.paid',
				'order_id'     => $snapshot['order_id'],
				'order_number' => $snapshot['order_number'],
				'status'       => $snapshot['status'],
				'total'        => $snapshot['total'],
				'currency'     => $snapshot['currency'],
				'customer'     => array(
					'email'      => $snapshot['email'],
					'first_name' => $snapshot['first_name'],
					'last_name'  => $snapshot['last_name'],
					'phone'      => $snapshot['phone'],
					'company'    => $snapshot['company'],
				),
				'items'        => $snapshot['items'],
			)
		);

		if ( false === $encoded ) {
			return;
		}

		$response = wp_remote_post(
			$webhook_url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => $encoded,
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$this->sync_logger->record(
			'woocommerce_webhook',
			'webhooks/automations',
			( $code >= 200 && $code < 300 ) ? SyncLogger::OUTCOME_SUCCESS : SyncLogger::OUTCOME_FAILED,
			$code
		);
	}

	/**
	 * Resolves a WooCommerce order object from an ID or instance.
	 *
	 * @param mixed $order_or_id Order ID or WC_Order object.
	 * @return object|null
	 */
	private function resolve_order( $order_or_id ) {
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
	 * Extracts normalized fields from a WC_Order-compatible object.
	 *
	 * @param object $order Order object.
	 * @return array{order_id: int, order_number: string, status: string, total: string, currency: string, email: string, first_name: string, last_name: string, phone: string, company: string, optin: bool, items: array<int, array<string, scalar>>, items_summary: string}
	 */
	private function extract_order_snapshot( object $order ): array {
		$order_id     = method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;
		$order_number = method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : (string) $order_id;
		$status       = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';
		$total        = method_exists( $order, 'get_total' ) ? (string) $order->get_total() : '0';
		$currency     = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '';
		$email        = method_exists( $order, 'get_billing_email' ) ? (string) $order->get_billing_email() : '';
		$first_name   = method_exists( $order, 'get_billing_first_name' ) ? (string) $order->get_billing_first_name() : '';
		$last_name    = method_exists( $order, 'get_billing_last_name' ) ? (string) $order->get_billing_last_name() : '';
		$phone        = method_exists( $order, 'get_billing_phone' ) ? (string) $order->get_billing_phone() : '';
		$company      = method_exists( $order, 'get_billing_company' ) ? (string) $order->get_billing_company() : '';
		$optin        = method_exists( $order, 'get_meta' ) && '1' === (string) $order->get_meta( self::CHECKOUT_OPTIN_META, true );

		$items      = array();
		$item_lines = array( sprintf( 'Order #%s — %s %s (%s)', $order_number, $total, $currency, $status ) );

		if ( method_exists( $order, 'get_items' ) ) {
			$raw_items = $order->get_items();
			if ( is_iterable( $raw_items ) ) {
				foreach ( $raw_items as $line_item ) {
					if ( ! is_object( $line_item ) || ! method_exists( $line_item, 'get_name' ) ) {
						continue;
					}
					$name       = sanitize_text_field( (string) $line_item->get_name() );
					$qty        = method_exists( $line_item, 'get_quantity' ) ? (int) $line_item->get_quantity() : 1;
					$line_total = method_exists( $line_item, 'get_total' ) ? (string) $line_item->get_total() : '0';

					$items[]      = array(
						'name'     => $name,
						'quantity' => $qty,
						'total'    => $line_total,
					);
					$item_lines[] = sprintf( '- %dx %s (%s %s)', $qty, $name, $line_total, $currency );
				}
			}
		}

		return array(
			'order_id'      => $order_id,
			'order_number'  => $order_number,
			'status'        => $status,
			'total'         => $total,
			'currency'      => $currency,
			'email'         => $email,
			'first_name'    => $first_name,
			'last_name'     => $last_name,
			'phone'         => $phone,
			'company'       => $company,
			'optin'         => $optin,
			'items'         => $items,
			'items_summary' => implode( "\n", $item_lines ),
		);
	}
}
