<?php
/**
 * Handles POST actions for secondary Xalantis admin tabs (settings, HMAC secrets, retry queue, cache).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\TransientCacheCleaner;

defined( 'ABSPATH' ) || exit;

/**
 * Processes capability- and nonce-protected admin-post submissions for module settings and diagnostics.
 */
final class AdminActionsController {

	public const SAVE_SETTINGS_ACTION = 'xalantis_save_settings';

	public const SAVE_SECRETS_ACTION = 'xalantis_save_secrets';

	public const FLUSH_QUEUE_ACTION = 'xalantis_flush_queue';

	public const FLUSH_CACHE_ACTION = 'xalantis_flush_cache';

	public const CLEAR_LOGS_ACTION = 'xalantis_clear_logs';

	private const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Secret store.
	 *
	 * @var CredentialStore
	 */
	private CredentialStore $credential_store;

	/**
	 * Retry queue.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $sync_logger;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Main plugin file path.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Builds the admin actions controller.
	 *
	 * @param SiteSettings    $site_settings    Site settings store.
	 * @param CredentialStore $credential_store Secret store.
	 * @param RetryQueue      $retry_queue      Retry queue.
	 * @param SyncLogger      $sync_logger      Sync logger.
	 * @param string          $api_base_url     Active Xalantis base URL.
	 * @param string          $plugin_file      Main plugin file path.
	 */
	public function __construct(
		SiteSettings $site_settings,
		CredentialStore $credential_store,
		RetryQueue $retry_queue,
		SyncLogger $sync_logger,
		string $api_base_url,
		string $plugin_file
	) {
		$this->site_settings    = $site_settings;
		$this->credential_store = $credential_store;
		$this->retry_queue      = $retry_queue;
		$this->sync_logger      = $sync_logger;
		$this->api_base_url     = $api_base_url;
		$this->plugin_file      = $plugin_file;
	}

	/**
	 * Hooks admin stylesheet enqueueing and admin-post handlers.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'admin_post_' . self::SAVE_SETTINGS_ACTION, array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_' . self::SAVE_SECRETS_ACTION, array( $this, 'handle_save_secrets' ) );
		add_action( 'admin_post_' . self::FLUSH_QUEUE_ACTION, array( $this, 'handle_flush_queue' ) );
		add_action( 'admin_post_' . self::FLUSH_CACHE_ACTION, array( $this, 'handle_flush_cache' ) );
		add_action( 'admin_post_' . self::CLEAR_LOGS_ACTION, array( $this, 'handle_clear_logs' ) );
	}

	/**
	 * Enqueues admin.css only on the Xalantis settings page.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_admin_styles( string $hook_suffix ): void {
		if ( 'toplevel_page_' . SettingsPage::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'xalantis-admin',
			plugins_url( 'assets/css/admin.css', $this->plugin_file ),
			array(),
			XALANTIS_PLUGIN_VERSION
		);
	}

	/**
	 * Saves non-secret settings for the submitted tab.
	 */
	public function handle_save_settings(): void {
		$this->ensure_can_manage();
		check_admin_referer( self::SAVE_SETTINGS_ACTION );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately with sanitize_key().
		$tab     = isset( $_POST['xalantis_tab'] ) && is_string( $_POST['xalantis_tab'] ) ? sanitize_key( wp_unslash( $_POST['xalantis_tab'] ) ) : 'connection';
		$updates = array();

		if ( 'connection' === $tab ) {
			$updates['public_slug'] = $this->post_str( 'public_slug' );
		} elseif ( 'livechat' === $tab ) {
			$updates['livechat_enabled']         = ! empty( $_POST['livechat_enabled'] );
			$updates['livechat_website_token']   = $this->post_str( 'livechat_website_token' );
			$updates['livechat_position']        = $this->post_str( 'livechat_position' );
			$updates['livechat_style']           = $this->post_str( 'livechat_style' );
			$updates['livechat_label']           = $this->post_str( 'livechat_label' );
			$updates['livechat_identify_users']  = ! empty( $_POST['livechat_identify_users'] );
			$updates['livechat_respect_consent'] = ! empty( $_POST['livechat_respect_consent'] );
			$updates['livechat_excluded_paths']  = isset( $_POST['livechat_excluded_paths'] ) && is_string( $_POST['livechat_excluded_paths'] )
				? sanitize_textarea_field( wp_unslash( $_POST['livechat_excluded_paths'] ) )
				: '';

			$hmac_input = $this->post_str( 'livechat_hmac_secret' );
			if ( '' !== $hmac_input && CredentialStore::is_valid_hmac_secret( $hmac_input ) ) {
				$this->credential_store->save_livechat_hmac_secret( $hmac_input );
			} elseif ( ! empty( $_POST['clear_livechat_hmac_secret'] ) ) {
				$this->credential_store->delete_livechat_hmac_secret();
			}
		} elseif ( 'forms' === $tab ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each item is validated against SiteSettings::SUPPORTED_FORM_BUILDERS in SiteSettings::sanitize().
			$raw_bridges = isset( $_POST['form_bridges_enabled'] ) && is_array( $_POST['form_bridges_enabled'] ) ? wp_unslash( $_POST['form_bridges_enabled'] ) : array();

			$updates['utm_tracking_enabled']               = ! empty( $_POST['utm_tracking_enabled'] );
			$updates['form_bridges_enabled']               = $raw_bridges;
			$updates['form_bridges_destination']           = $this->post_str( 'form_bridges_destination' );
			$updates['form_bridges_pipeline_uuid']         = $this->post_str( 'form_bridges_pipeline_uuid' );
			$updates['form_bridges_stage_uuid']            = $this->post_str( 'form_bridges_stage_uuid' );
			$updates['form_bridges_ticket_category_uuid']  = $this->post_str( 'form_bridges_ticket_category_uuid' );
			$updates['form_bridges_newsletter_topic_uuid'] = $this->post_str( 'form_bridges_newsletter_topic_uuid' );
		} elseif ( 'woocommerce' === $tab ) {
			$updates['woocommerce_sync_customers']         = ! empty( $_POST['woocommerce_sync_customers'] );
			$updates['woocommerce_sync_orders']            = ! empty( $_POST['woocommerce_sync_orders'] );
			$updates['woocommerce_sync_finance']           = ! empty( $_POST['woocommerce_sync_finance'] );
			$updates['woocommerce_finance_payment_method'] = $this->post_str( 'woocommerce_finance_payment_method' );
			$updates['woocommerce_finance_tax_code']       = $this->post_str( 'woocommerce_finance_tax_code' );
			$updates['woocommerce_finance_wallet_uuid']    = $this->post_str( 'woocommerce_finance_wallet_uuid' );
			$updates['woocommerce_checkout_optin']         = ! empty( $_POST['woocommerce_checkout_optin'] );
			$updates['woocommerce_checkout_topic_uuid']    = $this->post_str( 'woocommerce_checkout_topic_uuid' );
			$updates['woocommerce_order_tickets']          = ! empty( $_POST['woocommerce_order_tickets'] );
			$updates['woocommerce_pipeline_uuid']          = $this->post_str( 'woocommerce_pipeline_uuid' );
			$updates['woocommerce_stage_uuid']             = $this->post_str( 'woocommerce_stage_uuid' );
			$updates['woocommerce_automation_webhook_url'] = $this->post_str( 'woocommerce_automation_webhook_url' );
		}

		$this->site_settings->update( $updates, $this->api_base_url );
		TransientCacheCleaner::flush_all();

		$this->redirect_to_tab( $tab, 'settings_saved' );
	}

	/**
	 * Saves or removes the inbound webhook HMAC signing secret.
	 */
	public function handle_save_secrets(): void {
		$this->ensure_can_manage();
		check_admin_referer( self::SAVE_SECRETS_ACTION );

		if ( ! empty( $_POST['delete_webhook_secret'] ) ) {
			$this->credential_store->delete_webhook_secret();
			$this->redirect_to_tab( 'diagnostics', 'settings_saved' );
			return;
		}

		$secret = $this->post_str( 'webhook_secret' );

		if ( ! CredentialStore::is_valid_hmac_secret( $secret ) ) {
			$this->redirect_to_tab( 'diagnostics', 'invalid_secret' );
			return;
		}

		$this->credential_store->save_webhook_secret( $secret );
		$this->redirect_to_tab( 'diagnostics', 'settings_saved' );
	}

	/**
	 * Manually replays all items in the retry queue.
	 */
	public function handle_flush_queue(): void {
		$this->ensure_can_manage();
		check_admin_referer( self::FLUSH_QUEUE_ACTION );

		$this->retry_queue->process_due_items( true );
		$this->redirect_to_tab( 'diagnostics', 'queue_processed' );
	}

	/**
	 * Purges all cached Xalantis transients.
	 */
	public function handle_flush_cache(): void {
		$this->ensure_can_manage();
		check_admin_referer( self::FLUSH_CACHE_ACTION );

		TransientCacheCleaner::flush_all();
		$this->redirect_to_tab( 'diagnostics', 'cache_cleared' );
	}

	/**
	 * Clears the diagnostic sync log.
	 */
	public function handle_clear_logs(): void {
		$this->ensure_can_manage();
		check_admin_referer( self::CLEAR_LOGS_ACTION );

		$this->sync_logger->clear();
		$this->redirect_to_tab( 'diagnostics', 'logs_cleared' );
	}

	/**
	 * Reads a sanitized single-line POST parameter.
	 *
	 * @param string $key POST key.
	 */
	private function post_str( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified in caller; sanitized below.
		$raw = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		return trim( sanitize_text_field( $raw ) );
	}

	/**
	 * Ensures current user has manage_options capability.
	 */
	private function ensure_can_manage(): void {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Xalantis settings.', 'xalantis' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirects back to the requested tab with a feedback notice.
	 *
	 * @param string $tab    Active tab slug.
	 * @param string $notice Notice code.
	 */
	private function redirect_to_tab( string $tab, string $notice ): void {
		$url = admin_url( 'admin.php?page=' . SettingsPage::PAGE_SLUG . '&tab=' . rawurlencode( $tab ) . '&xalantis_notice=' . rawurlencode( $notice ) );
		wp_safe_redirect( $url );
		exit;
	}
}
