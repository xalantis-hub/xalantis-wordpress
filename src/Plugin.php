<?php
/**
 * Composition root of the plugin.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress;

use Xalantis\WordPress\Admin\SettingsPage;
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
	 * API client for the connected organisation, or null when the site is not connected.
	 */
	public function api_client(): ?ApiClient {
		$api_key = $this->credential_store()->api_key();

		if ( null === $api_key ) {
			return null;
		}

		return new ApiClient(
			ApiBaseUrlResolver::resolve( defined( 'XALANTIS_API_BASE_URL' ) ? constant( 'XALANTIS_API_BASE_URL' ) : null ),
			$api_key,
			sprintf( 'xalantis-wordpress/%s; %s', XALANTIS_PLUGIN_VERSION, home_url( '/' ) )
		);
	}

	/**
	 * Registers the hooks needed for the current request.
	 *
	 * Hooked on plugins_loaded by boot(); not meant to be called directly.
	 */
	public function register_hooks(): void {
		if ( is_admin() ) {
			( new SettingsPage( $this->credential_store(), plugin_basename( $this->plugin_file ) ) )->register();
		}
	}
}
