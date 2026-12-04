<?php
/**
 * Shortcode and Gutenberg block for Xalantis Calendar Bookings & CRM Meeting Links.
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
 * Embeds /o/{publicSlug}/booking, /o/{publicSlug}/booking/offers/{offer} or /o/{publicSlug}/meetings/{linkSlug}
 * either inline or inside an accessible <dialog> modal button.
 */
final class BookingEmbed {

	public const SHORTCODE_TAG = 'xalantis_booking';

	public const BLOCK_NAME = 'xalantis/booking';

	private const DEFAULT_HEIGHT = 680;

	/**
	 * Monotonic modal counter for unique dialog IDs.
	 *
	 * @var int
	 */
	private static int $modal_counter = 0;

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
	 * Builds the booking embed handler.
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

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/booking';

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
	 * Renders the inline booking calendar or modal CTA button.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$atts        = is_array( $attributes ) ? $attributes : array();
		$booking_url = $this->resolve_booking_url( $atts );

		if ( null === $booking_url ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$display = isset( $atts['display'] ) && 'modal' === $atts['display'] ? 'modal' : 'inline';
		$height  = isset( $atts['height'] ) && is_numeric( $atts['height'] ) && (int) $atts['height'] >= 360
			? (int) $atts['height']
			: self::DEFAULT_HEIGHT;
		$title   = __( 'Book an appointment', 'xalantis' );

		if ( 'modal' === $display ) {
			if ( function_exists( 'wp_enqueue_script' ) ) {
				wp_enqueue_script( FrontendAssets::SCRIPT_HANDLE );
			}

			++self::$modal_counter;
			$dialog_id    = 'xalantis-booking-dialog-' . self::$modal_counter;
			$button_label = isset( $atts['button_label'] ) && is_string( $atts['button_label'] ) && '' !== trim( $atts['button_label'] )
				? trim( $atts['button_label'] )
				: $title;

			return sprintf(
				'<div class="xalantis-block-wrap"><button type="button" class="xalantis-button" data-xalantis-booking-target="%1$s">%2$s</button>'
				. '<dialog id="%1$s" class="xalantis-booking-dialog" aria-label="%3$s">'
				. '<div class="xalantis-booking-dialog-header"><strong>%3$s</strong>'
				. '<button type="button" class="xalantis-booking-close" data-xalantis-dialog-close="1">%4$s</button></div>'
				. '<iframe class="xalantis-embed-frame" title="%3$s" data-src="%5$s" height="%6$d"></iframe>'
				. '</dialog></div>',
				esc_attr( $dialog_id ),
				esc_html( $button_label ),
				esc_attr( $title ),
				esc_html__( 'Close', 'xalantis' ),
				esc_url( $booking_url ),
				$height
			);
		}

		return sprintf(
			'<iframe class="xalantis-embed-frame" title="%1$s" src="%2$s" height="%3$d" loading="lazy"></iframe>',
			esc_attr( $title ),
			esc_url( $booking_url ),
			$height
		);
	}

	/**
	 * Resolves the target booking URL from attributes and effective Public Hub slug.
	 *
	 * @param array<string, mixed> $atts Shortcode/block attributes.
	 */
	private function resolve_booking_url( array $atts ): ?string {
		$public_slug = isset( $atts['public_slug'] ) && is_string( $atts['public_slug'] ) && 1 === preg_match( SiteSettings::SLUG_PATTERN, $atts['public_slug'] )
			? $atts['public_slug']
			: $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );

		if ( '' === $public_slug ) {
			return null;
		}

		$meeting_slug = isset( $atts['meeting_slug'] ) && is_string( $atts['meeting_slug'] )
			? strtolower( trim( sanitize_text_field( $atts['meeting_slug'] ) ) )
			: '';

		if ( '' !== $meeting_slug && 1 === preg_match( SiteSettings::SLUG_PATTERN, $meeting_slug ) ) {
			return $this->append_lang_param(
				$this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/meetings/' . rawurlencode( $meeting_slug ),
				$atts
			);
		}

		$offer_uuid = isset( $atts['offer_uuid'] ) && is_string( $atts['offer_uuid'] )
			? strtolower( trim( $atts['offer_uuid'] ) )
			: '';

		if ( '' !== $offer_uuid && 1 === preg_match( SiteSettings::UUID_PATTERN, $offer_uuid ) ) {
			return $this->append_lang_param(
				$this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/booking/offers/' . rawurlencode( $offer_uuid ),
				$atts
			);
		}

		return $this->append_lang_param(
			$this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/booking',
			$atts
		);
	}

	/**
	 * Appends ?lang={locale} for Xalantis PublicLocaleResolver when an explicit or active non-default locale is present.
	 *
	 * @param string               $url  Base booking URL.
	 * @param array<string, mixed> $atts Shortcode/block attributes.
	 */
	private function append_lang_param( string $url, array $atts ): string {
		$explicit = isset( $atts['locale'] ) && is_string( $atts['locale'] ) ? $atts['locale'] : '';
		$lang     = LocaleManager::two_letter_code( $explicit );

		if ( '' !== $lang && in_array( $lang, LocaleManager::SUPPORTED_TWO_LETTER_CODES, true ) ) {
			$url .= '?' . http_build_query( array( 'lang' => $lang ), '', '&', PHP_QUERY_RFC3986 );
		}

		return $url;
	}
}
