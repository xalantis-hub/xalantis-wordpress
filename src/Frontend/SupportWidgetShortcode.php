<?php
/**
 * Shortcode and block rendering the Xalantis public support widget.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Embeds the canonical Xalantis support widget iframe (ADR-0106, ADR-0276).
 *
 * The iframe URL comes from the verified connection probe report (or from the
 * configured Public Hub slug on Startup plans without API keys), never from
 * untrusted visitor attributes.
 */
final class SupportWidgetShortcode {

	public const SHORTCODE_TAG = 'xalantis_support_widget';

	public const BLOCK_NAME = 'xalantis/support-widget';

	private const DEFAULT_WIDTH = 380;

	private const DEFAULT_HEIGHT = 680;

	/**
	 * Connection probe providing the verified widget URL.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Optional site settings for Startup fallback slug.
	 *
	 * @var SiteSettings|null
	 */
	private ?SiteSettings $site_settings;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the shortcode handler.
	 *
	 * @param ConnectionProbe   $connection_probe Connection probe service.
	 * @param SiteSettings|null $site_settings    Optional site settings for Startup mode.
	 * @param string            $api_base_url     Active Xalantis base URL.
	 */
	public function __construct(
		ConnectionProbe $connection_probe,
		?SiteSettings $site_settings = null,
		string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL
	) {
		$this->connection_probe = $connection_probe;
		$this->site_settings    = $site_settings;
		$this->api_base_url     = rtrim( $api_base_url, '/' );
	}

	/**
	 * Registers the shortcode and, when the block editor is available, the dynamic block.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the dynamic block wrapper around the shortcode renderer.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/support-widget';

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
	 * Renders the support widget iframe when embeddable.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$widget_url = $this->resolve_widget_url();

		if ( null === $widget_url ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( 'xalantis-frontend' );
		}

		$atts = is_array( $attributes ) ? $attributes : array();

		$title  = isset( $atts['title'] ) && is_string( $atts['title'] ) && '' !== trim( $atts['title'] )
			? trim( $atts['title'] )
			: __( 'Support', 'xalantis' );
		$width  = isset( $atts['width'] ) && is_numeric( $atts['width'] ) && (int) $atts['width'] >= 240
			? (int) $atts['width']
			: self::DEFAULT_WIDTH;
		$height = isset( $atts['height'] ) && is_numeric( $atts['height'] ) && (int) $atts['height'] >= 320
			? (int) $atts['height']
			: self::DEFAULT_HEIGHT;

		$locale = $this->resolve_locale( $atts );

		if ( '' !== $locale ) {
			$widget_url .= '?' . http_build_query( array( 'locale' => $locale ), '', '&', PHP_QUERY_RFC3986 );
		}

		return sprintf(
			'<iframe title="%1$s" src="%2$s" width="%3$d" height="%4$d" loading="lazy" style="border:0;border-radius:12px;max-width:100%%"></iframe>',
			esc_attr( $title ),
			esc_url( $widget_url ),
			$width,
			$height
		);
	}

	/**
	 * Determines the canonical widget URL from the verified probe or Startup fallback slug.
	 */
	private function resolve_widget_url(): ?string {
		$report = $this->connection_probe->stored_report();

		if ( null !== $report ) {
			return $report->is_support_widget_embeddable() ? $report->support_widget_url() : null;
		}

		if ( null !== $this->site_settings && '' !== $this->site_settings->public_slug() ) {
			return $this->api_base_url . '/o/' . rawurlencode( $this->site_settings->public_slug() ) . '/support/widget';
		}

		return null;
	}

	/**
	 * Resolves the 2-letter widget locale from explicit attributes or WordPress site locale.
	 *
	 * @param array<string, mixed> $atts Shortcode or block attributes.
	 */
	private function resolve_locale( array $atts ): string {
		if ( isset( $atts['locale'] ) && is_string( $atts['locale'] ) && 1 === preg_match( '/^[a-z]{2}\z/', $atts['locale'] ) ) {
			return $atts['locale'];
		}

		if ( function_exists( 'get_locale' ) ) {
			$site_locale = strtolower( trim( (string) get_locale() ) );
			if ( '' !== $site_locale && 0 !== strpos( $site_locale, 'en' ) ) {
				$short = substr( $site_locale, 0, 2 );
				if ( 1 === preg_match( '/^[a-z]{2}\z/', $short ) ) {
					return $short;
				}
			}
		}

		return '';
	}
}
