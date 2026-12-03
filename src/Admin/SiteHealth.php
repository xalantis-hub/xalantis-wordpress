<?php
/**
 * WordPress Site Health tests and diagnostic info panel for Xalantis.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates Xalantis connection status and diagnostics into Tools > Site Health.
 */
final class SiteHealth {

	/**
	 * Credential store.
	 *
	 * @var CredentialStore
	 */
	private CredentialStore $credential_store;

	/**
	 * Site settings.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Connection probe.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Retry queue.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the Site Health integration.
	 *
	 * @param CredentialStore $credential_store Credential store.
	 * @param SiteSettings    $site_settings    Site settings.
	 * @param ConnectionProbe $connection_probe Connection probe.
	 * @param RetryQueue      $retry_queue      Retry queue.
	 * @param string          $api_base_url     Active Xalantis base URL.
	 */
	public function __construct(
		CredentialStore $credential_store,
		SiteSettings $site_settings,
		ConnectionProbe $connection_probe,
		RetryQueue $retry_queue,
		string $api_base_url
	) {
		$this->credential_store = $credential_store;
		$this->site_settings    = $site_settings;
		$this->connection_probe = $connection_probe;
		$this->retry_queue      = $retry_queue;
		$this->api_base_url     = $api_base_url;
	}

	/**
	 * Registers Site Health filters.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'register_tests' ) );
		add_filter( 'debug_information', array( $this, 'register_debug_info' ) );
	}

	/**
	 * Adds the Xalantis direct Site Health check.
	 *
	 * @param array<string, mixed> $tests Registered tests.
	 * @return array<string, mixed>
	 */
	public function register_tests( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['xalantis_connection'] = array(
			'label' => __( 'Xalantis connection & queue health', 'xalantis' ),
			'test'  => array( $this, 'run_connection_test' ),
		);

		return $tests;
	}

	/**
	 * Evaluates current connection health, API key expiry and pending retry backlog.
	 *
	 * @return array<string, mixed>
	 */
	public function run_connection_test(): array {
		$key_status    = $this->credential_store->status();
		$report        = $this->connection_probe->stored_report();
		$pending_count = $this->retry_queue->pending_count();
		$settings_url  = admin_url( 'admin.php?page=' . SettingsPage::PAGE_SLUG );

		$result = array(
			'label'       => __( 'Xalantis is connected and healthy', 'xalantis' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Xalantis', 'xalantis' ),
				'color' => 'blue',
			),
			'description' => sprintf( '<p>%s</p>', esc_html__( 'Your WordPress site is properly linked to Xalantis.', 'xalantis' ) ),
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( $settings_url ), esc_html__( 'Open Xalantis settings', 'xalantis' ) ),
			'test'        => 'xalantis_connection',
		);

		if ( CredentialStore::STATUS_UNREADABLE === $key_status ) {
			$result['label']       = __( 'The saved Xalantis API key can no longer be decrypted', 'xalantis' );
			$result['status']      = 'critical';
			$result['description'] = sprintf( '<p>%s</p>', esc_html__( 'Your WordPress security salts changed. Paste a fresh API key in Xalantis settings.', 'xalantis' ) );
			return $result;
		}

		if ( null !== $report && $report->is_expired() ) {
			$result['label']       = __( 'Your Xalantis API key has expired', 'xalantis' );
			$result['status']      = 'critical';
			$result['description'] = sprintf( '<p>%s</p>', esc_html__( 'Generate a new API key in Xalantis Settings > Developers and update it here.', 'xalantis' ) );
			return $result;
		}

		if ( null !== $report && $report->expires_within_days( 14 ) ) {
			$result['label']       = __( 'Your Xalantis API key expires soon', 'xalantis' );
			$result['status']      = 'recommended';
			$result['description'] = sprintf( '<p>%s</p>', esc_html__( 'Rotate your API key before its expiration date to avoid service interruption.', 'xalantis' ) );
			return $result;
		}

		if ( $pending_count > 10 ) {
			$result['label']       = __( 'Xalantis retry queue has pending items', 'xalantis' );
			$result['status']      = 'recommended';
			$result['description'] = sprintf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: number of queued submissions. */
						__( '%d submissions are waiting to be retried in the background.', 'xalantis' ),
						$pending_count
					)
				)
			);
			return $result;
		}

		if ( CredentialStore::STATUS_MISSING === $key_status && ! $this->site_settings->is_livechat_active() && '' === $this->site_settings->public_slug() ) {
			$result['label']       = __( 'Xalantis is not configured yet', 'xalantis' );
			$result['status']      = 'recommended';
			$result['description'] = sprintf( '<p>%s</p>', esc_html__( 'Connect an API key (Pro/Enterprise) or enter your Live Chat token / Public Hub slug (Startup).', 'xalantis' ) );
		}

		return $result;
	}

	/**
	 * Adds non-sensitive Xalantis diagnostic fields to Tools > Site Health > Info.
	 *
	 * @param array<string, array<string, mixed>> $info Debug info sections.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_debug_info( array $info ): array {
		$report      = $this->connection_probe->stored_report();
		$public_slug = $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );
		$settings    = $this->site_settings->all();
		$fin_enabled = ! empty( $settings['woocommerce_sync_finance'] );
		$fin_value   = ! $fin_enabled
			? __( 'No', 'xalantis' )
			: ( null !== $report && $report->is_finance_sync_ready() ? __( 'Yes (ready)', 'xalantis' ) : __( 'Yes (scopes unverified)', 'xalantis' ) );

		$info['xalantis'] = array(
			'label'  => __( 'Xalantis', 'xalantis' ),
			'fields' => array(
				'version'     => array(
					'label' => __( 'Plugin version', 'xalantis' ),
					'value' => XALANTIS_PLUGIN_VERSION,
				),
				'base_url'    => array(
					'label' => __( 'API instance', 'xalantis' ),
					'value' => $this->api_base_url,
				),
				'key_status'  => array(
					'label' => __( 'API key status', 'xalantis' ),
					'value' => $this->credential_store->status(),
				),
				'public_slug' => array(
					'label' => __( 'Effective Public Hub slug', 'xalantis' ),
					'value' => '' !== $public_slug ? $public_slug : __( 'None', 'xalantis' ),
				),
				'livechat'    => array(
					'label' => __( 'Live Chat active', 'xalantis' ),
					'value' => $this->site_settings->is_livechat_active() ? __( 'Yes', 'xalantis' ) : __( 'No', 'xalantis' ),
				),
				'wc_finance'  => array(
					'label' => __( 'WooCommerce Finance sync', 'xalantis' ),
					'value' => $fin_value,
				),
				'modules'     => array(
					'label' => __( 'Active Xalantis modules', 'xalantis' ),
					'value' => null !== $report ? implode( ', ', $report->active_modules() ) : __( 'Unknown', 'xalantis' ),
				),
				'retry_queue' => array(
					'label' => __( 'Pending retry items', 'xalantis' ),
					'value' => (string) $this->retry_queue->pending_count(),
				),
			),
		);

		return $info;
	}
}
