<?php
/**
 * Shortcode and block rendering the Xalantis public service status badge.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches GET /o/{publicSlug}/status/widget (cached in transients) and renders an accessible status pill.
 */
final class StatusBadgeShortcode {

	public const SHORTCODE_TAG = 'xalantis_status_badge';

	public const BLOCK_NAME = 'xalantis/status-badge';

	public const TRANSIENT_PREFIX = 'xalantis_status_';

	private const CACHE_TTL_SECONDS = 300;

	private const NEGATIVE_CACHE_TTL_SECONDS = 60;

	private const HTTP_TIMEOUT_SECONDS = 4;

	/**
	 * Connection probe.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Site settings.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the status badge handler.
	 *
	 * @param ConnectionProbe $connection_probe Connection probe.
	 * @param SiteSettings    $site_settings    Site settings.
	 * @param string          $api_base_url     Active Xalantis base URL.
	 */
	public function __construct(
		ConnectionProbe $connection_probe,
		SiteSettings $site_settings,
		string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL
	) {
		$this->connection_probe = $connection_probe;
		$this->site_settings    = $site_settings;
		$this->api_base_url     = rtrim( $api_base_url, '/' );
	}

	/**
	 * Registers the shortcode and dynamic block.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the Gutenberg dynamic block.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/status-badge';

		if ( file_exists( $block_dir . '/block.json' ) ) {
			register_block_type(
				$block_dir,
				array(
					'render_callback' => array( $this, 'render' ),
				)
			);
			return;
		}

		register_block_type(
			self::BLOCK_NAME,
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Renders the accessible status pill linking to /o/{publicSlug}/status.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$atts        = is_array( $attributes ) ? $attributes : array();
		$public_slug = isset( $atts['public_slug'] ) && is_string( $atts['public_slug'] ) && 1 === preg_match( SiteSettings::SLUG_PATTERN, $atts['public_slug'] )
			? $atts['public_slug']
			: $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );

		if ( '' === $public_slug ) {
			return '';
		}

		$status_data = $this->fetch_status( $public_slug );

		if ( null === $status_data ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$state      = $status_data['state'];
		$label      = '' !== $status_data['label'] ? $status_data['label'] : $this->default_state_label( $state );
		$status_url = $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/status';

		return sprintf(
			'<div class="xalantis-block-wrap"><a class="xalantis-status-badge xalantis-status-%1$s" href="%2$s" target="_blank" rel="noopener noreferrer">'
			. '<span class="xalantis-status-dot" aria-hidden="true"></span>'
			. '<span class="xalantis-status-text">%3$s</span>'
			. '</a></div>',
			esc_attr( $state ),
			esc_url( $status_url ),
			esc_html( $label )
		);
	}

	/**
	 * Fetches and caches the public status widget JSON.
	 *
	 * @param string $public_slug Organisation public slug.
	 * @return array{state: string, label: string}|null
	 */
	private function fetch_status( string $public_slug ): ?array {
		$cache_key = self::TRANSIENT_PREFIX . substr( md5( $this->api_base_url . '|' . $public_slug ), 0, 16 );
		$cached    = get_transient( $cache_key );

		if ( 'unavailable' === $cached ) {
			return null;
		}

		if ( is_array( $cached ) && isset( $cached['state'], $cached['label'] ) && is_string( $cached['state'] ) && is_string( $cached['label'] ) ) {
			return array(
				'state' => $cached['state'],
				'label' => $cached['label'],
			);
		}

		$widget_url = $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/status/widget';
		$response   = wp_remote_get(
			$widget_url,
			array(
				'timeout'     => self::HTTP_TIMEOUT_SECONDS,
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( $cache_key, 'unavailable', self::NEGATIVE_CACHE_TTL_SECONDS );
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			set_transient( $cache_key, 'unavailable', self::NEGATIVE_CACHE_TTL_SECONDS );
			return null;
		}

		$global = isset( $decoded['global'] ) && is_array( $decoded['global'] ) ? $decoded['global'] : $decoded;
		$raw_st = isset( $global['status'] ) && is_string( $global['status'] ) ? strtolower( sanitize_key( $global['status'] ) ) : 'operational';
		$state  = $this->normalize_state( $raw_st );
		$label  = isset( $global['label'] ) && is_string( $global['label'] ) ? trim( sanitize_text_field( $global['label'] ) ) : '';

		$normalized = array(
			'state' => $state,
			'label' => $label,
		);

		set_transient( $cache_key, $normalized, self::CACHE_TTL_SECONDS );

		return $normalized;
	}

	/**
	 * Maps backend status keys onto stable CSS state modifiers.
	 *
	 * @param string $raw_status Raw status slug.
	 */
	private function normalize_state( string $raw_status ): string {
		if ( in_array( $raw_status, array( 'major_outage', 'outage', 'down', 'critical' ), true ) ) {
			return 'outage';
		}
		if ( in_array( $raw_status, array( 'degraded', 'degraded_performance', 'partial_outage', 'incident' ), true ) ) {
			return 'degraded';
		}
		if ( 'maintenance' === $raw_status ) {
			return 'maintenance';
		}

		return 'operational';
	}

	/**
	 * Accessible fallback label describing the status in words (never relying on color alone).
	 *
	 * @param string $state Normalized state key.
	 */
	private function default_state_label( string $state ): string {
		switch ( $state ) {
			case 'outage':
				return __( 'Service disruption', 'xalantis' );
			case 'degraded':
				return __( 'Degraded performance', 'xalantis' );
			case 'maintenance':
				return __( 'Scheduled maintenance', 'xalantis' );
			default:
				return __( 'All systems operational', 'xalantis' );
		}
	}
}
