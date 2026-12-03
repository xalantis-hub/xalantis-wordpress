<?php
/**
 * Composition root of the plugin.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress;

use Closure;
use Xalantis\WordPress\Admin\AdminActionsController;
use Xalantis\WordPress\Admin\AdminTabsRenderer;
use Xalantis\WordPress\Admin\SettingsPage;
use Xalantis\WordPress\Admin\SiteHealth;
use Xalantis\WordPress\Cli\XalantisCommand;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Frontend\BookingEmbed;
use Xalantis\WordPress\Frontend\ContactForm;
use Xalantis\WordPress\Frontend\EventsShortcode;
use Xalantis\WordPress\Frontend\FrontendAssets;
use Xalantis\WordPress\Frontend\JobsShortcode;
use Xalantis\WordPress\Frontend\KnowledgeShortcode;
use Xalantis\WordPress\Frontend\LiveChatInjector;
use Xalantis\WordPress\Frontend\NewsletterForm;
use Xalantis\WordPress\Frontend\StatusBadgeShortcode;
use Xalantis\WordPress\Frontend\SupportWidgetShortcode;
use Xalantis\WordPress\Frontend\XalantisFormEmbed;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Integrations\FormBuildersBridge;
use Xalantis\WordPress\Integrations\LeadTicketIntakeService;
use Xalantis\WordPress\Integrations\WooCommerceFinanceSyncService;
use Xalantis\WordPress\Integrations\WooCommerceIntegration;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Privacy\PrivacyIntegration;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Webhooks\InboundWebhookController;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin services and registers their WordPress hooks.
 */
final class Plugin {

	/**
	 * Running instance, once booted.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Absolute path of the main plugin file.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Lazily built credential store.
	 *
	 * @var CredentialStore|null
	 */
	private ?CredentialStore $credential_store = null;

	/**
	 * Lazily built non-secret settings store.
	 *
	 * @var SiteSettings|null
	 */
	private ?SiteSettings $site_settings = null;

	/**
	 * Lazily built connection probe.
	 *
	 * @var ConnectionProbe|null
	 */
	private ?ConnectionProbe $connection_probe = null;

	/**
	 * Lazily built diagnostic logger.
	 *
	 * @var SyncLogger|null
	 */
	private ?SyncLogger $sync_logger = null;

	/**
	 * Lazily built retry queue.
	 *
	 * @var RetryQueue|null
	 */
	private ?RetryQueue $retry_queue = null;

	/**
	 * Builds the plugin.
	 *
	 * @param string $plugin_file Absolute path of the main plugin file.
	 */
	private function __construct( string $plugin_file ) {
		$this->plugin_file = $plugin_file;
	}

	/**
	 * Starts the plugin once per request.
	 *
	 * WordPress includes plugin files before pluggable.php, so services that
	 * depend on pluggable functions such as wp_salt() are only wired once
	 * every plugin is loaded.
	 *
	 * @param string $plugin_file Absolute path of the main plugin file.
	 */
	public static function boot( string $plugin_file ): void {
		if ( null !== self::$instance ) {
			return;
		}

		self::$instance = new self( $plugin_file );
		add_action( 'plugins_loaded', array( self::$instance, 'register_hooks' ) );
	}

	/**
	 * Returns the running plugin instance, once booted.
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Source of truth for secrets (API key, Live Chat HMAC, inbound webhook secret).
	 */
	public function credential_store(): CredentialStore {
		if ( null === $this->credential_store ) {
			$this->credential_store = new CredentialStore(
				SecretBox::from_wordpress_salts(),
				defined( 'XALANTIS_API_KEY' ) ? constant( 'XALANTIS_API_KEY' ) : null,
				defined( 'XALANTIS_LIVECHAT_HMAC_SECRET' ) ? constant( 'XALANTIS_LIVECHAT_HMAC_SECRET' ) : null,
				defined( 'XALANTIS_WEBHOOK_SECRET' ) ? constant( 'XALANTIS_WEBHOOK_SECRET' ) : null
			);
		}

		return $this->credential_store;
	}

	/**
	 * Non-secret plugin settings store.
	 */
	public function site_settings(): SiteSettings {
		if ( null === $this->site_settings ) {
			$this->site_settings = new SiteSettings();
		}

		return $this->site_settings;
	}

	/**
	 * Probe for GET /api/v1/connection.
	 */
	public function connection_probe(): ConnectionProbe {
		if ( null === $this->connection_probe ) {
			$this->connection_probe = new ConnectionProbe( home_url( '/' ) );
		}

		return $this->connection_probe;
	}

	/**
	 * Diagnostic sync logger.
	 */
	public function sync_logger(): SyncLogger {
		if ( null === $this->sync_logger ) {
			$this->sync_logger = new SyncLogger();
		}

		return $this->sync_logger;
	}

	/**
	 * Asynchronous retry queue for transient API write failures.
	 */
	public function retry_queue(): RetryQueue {
		if ( null === $this->retry_queue ) {
			$this->retry_queue = new RetryQueue(
				Closure::fromCallable( array( $this, 'api_client' ) ),
				$this->sync_logger()
			);
		}

		return $this->retry_queue;
	}

	/**
	 * API client for the connected organisation, or null when the site is not connected.
	 */
	public function api_client(): ?ApiClient {
		$api_key = $this->credential_store()->api_key();

		if ( null === $api_key ) {
			return null;
		}

		return new ApiClient(
			$this->api_base_url(),
			$api_key,
			sprintf( 'xalantis-wordpress/%s; %s', XALANTIS_PLUGIN_VERSION, home_url( '/' ) )
		);
	}

	/**
	 * Xalantis instance the plugin talks to: production unless a developer overrides it.
	 */
	public function api_base_url(): string {
		return ApiBaseUrlResolver::resolve( defined( 'XALANTIS_API_BASE_URL' ) ? constant( 'XALANTIS_API_BASE_URL' ) : null );
	}

	/**
	 * Registers the hooks needed for the current request.
	 *
	 * Hooked on plugins_loaded by boot(); not meant to be called directly.
	 */
	public function register_hooks(): void {
		if ( function_exists( 'load_plugin_textdomain' ) ) {
			load_plugin_textdomain( 'xalantis', false, dirname( plugin_basename( $this->plugin_file ) ) . '/languages' );
		}

		$api_client_provider = Closure::fromCallable( array( $this, 'api_client' ) );
		$secret_store_getter = Closure::fromCallable( array( $this, 'credential_store' ) );
		$base_url            = $this->api_base_url();
		$probe               = $this->connection_probe();
		$settings            = $this->site_settings();
		$intake_service      = new LeadTicketIntakeService( $api_client_provider, $this->retry_queue() );

		$probe->register_refresh( $api_client_provider );
		$this->retry_queue()->register();

		( new FrontendAssets( $this->plugin_file, $settings ) )->register();
		( new LiveChatInjector( $settings, $secret_store_getter, $base_url ) )->register();
		( new SupportWidgetShortcode( $probe, $settings, $base_url ) )->register();
		( new StatusBadgeShortcode( $probe, $settings, $base_url ) )->register();
		( new NewsletterForm( $api_client_provider, $probe, $this->retry_queue() ) )->register();
		( new ContactForm( $api_client_provider, $intake_service, $probe, $settings, $base_url ) )->register();
		( new XalantisFormEmbed( $base_url ) )->register();
		( new BookingEmbed( $probe, $settings, $base_url ) )->register();
		( new JobsShortcode( $probe, $settings, $base_url ) )->register();
		( new KnowledgeShortcode( $api_client_provider, $probe, $settings, $base_url ) )->register();
		( new EventsShortcode( $probe, $settings, $base_url ) )->register();
		( new FormBuildersBridge( $settings, $intake_service ) )->register();
		$wc_finance_sync = new WooCommerceFinanceSyncService( $api_client_provider, $settings, $this->retry_queue(), $this->sync_logger() );
		( new WooCommerceIntegration( $settings, $intake_service, $this->sync_logger(), $wc_finance_sync ) )->register();
		( new InboundWebhookController( $secret_store_getter, $probe, $this->sync_logger() ) )->register();
		XalantisCommand::register();

		if ( is_admin() ) {
			$credential_store = $this->credential_store();
			$tabs_renderer    = new AdminTabsRenderer( $settings, $credential_store, $this->retry_queue(), $this->sync_logger(), $probe );

			( new SettingsPage(
				$credential_store,
				plugin_basename( $this->plugin_file ),
				plugins_url( 'assets/images/xalantis-logo.svg', $this->plugin_file ),
				$base_url,
				$probe,
				$api_client_provider,
				$tabs_renderer
			) )->register();

			( new AdminActionsController(
				$settings,
				$credential_store,
				$this->retry_queue(),
				$this->sync_logger(),
				$base_url,
				$this->plugin_file
			) )->register();

			( new SiteHealth(
				$credential_store,
				$settings,
				$probe,
				$this->retry_queue(),
				$base_url
			) )->register();

			( new PrivacyIntegration( $this->retry_queue() ) )->register();
		}
	}
}
