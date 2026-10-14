<?php
/**
 * Composition root of the plugin.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress;

use Closure;
use Xalantis\WordPress\Admin\SettingsPage;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Frontend\NewsletterForm;
use Xalantis\WordPress\Frontend\SupportWidgetShortcode;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\CredentialStore;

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
	 * Lazily built connection probe.
	 *
	 * @var ConnectionProbe|null
	 */
	private ?ConnectionProbe $connection_probe = null;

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
	 * Source of truth for the API key.
	 */
	public function credential_store(): CredentialStore {
		if ( null === $this->credential_store ) {
			$this->credential_store = new CredentialStore(
				SecretBox::from_wordpress_salts(),
				defined( 'XALANTIS_API_KEY' ) ? constant( 'XALANTIS_API_KEY' ) : null
			);
		}

		return $this->credential_store;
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
		$api_client_provider = Closure::fromCallable( array( $this, 'api_client' ) );

		( new SupportWidgetShortcode( $this->connection_probe() ) )->register();
		( new NewsletterForm( $api_client_provider ) )->register();

		if ( is_admin() ) {
			( new SettingsPage(
				$this->credential_store(),
				plugin_basename( $this->plugin_file ),
				plugins_url( 'assets/images/xalantis-logo.svg', $this->plugin_file ),
				$this->api_base_url(),
				$this->connection_probe(),
				$api_client_provider
			) )->register();
		}
	}
}
