<?php
/**
 * Shortcode and Gutenberg block for Xalantis Prospect Events (/o/{publicSlug}/events).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\LocaleManager;

defined( 'ABSPATH' ) || exit;

/**
 * Embeds B2B prospect event registration pages via [xalantis_events] and xalantis/events.
 */
final class EventsShortcode {

	public const SHORTCODE_TAG = 'xalantis_events';

	public const BLOCK_NAME = 'xalantis/events';

	private const DEFAULT_HEIGHT = 640;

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
	 * Builds the events embed handler.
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
	 * Registers shortcode and Gutenberg block.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the dynamic block.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/events';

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
	 * Renders the events registration iframe.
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

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$event_slug = isset( $atts['event_slug'] ) && is_string( $atts['event_slug'] )
			? strtolower( trim( sanitize_text_field( $atts['event_slug'] ) ) )
			: '';
		$height     = isset( $atts['height'] ) && is_numeric( $atts['height'] ) && (int) $atts['height'] >= 320
			? (int) $atts['height']
			: self::DEFAULT_HEIGHT;

		$url = $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/events';
		if ( '' !== $event_slug && 1 === preg_match( SiteSettings::SLUG_PATTERN, $event_slug ) ) {
			$url .= '/' . rawurlencode( $event_slug );
		}

		$explicit_locale = isset( $atts['locale'] ) && is_string( $atts['locale'] ) ? $atts['locale'] : '';
		$lang            = LocaleManager::two_letter_code( $explicit_locale );
		if ( '' !== $lang && in_array( $lang, LocaleManager::SUPPORTED_TWO_LETTER_CODES, true ) ) {
			$url .= '?' . http_build_query( array( 'lang' => $lang ), '', '&', PHP_QUERY_RFC3986 );
		}

		return sprintf(
			'<iframe class="xalantis-embed-frame" title="%1$s" src="%2$s" height="%3$d" loading="lazy"></iframe>',
			esc_attr__( 'Events', 'xalantis' ),
			esc_url( $url ),
			$height
		);
	}
}
