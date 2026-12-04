<?php
/**
 * Shortcode, Gutenberg block and oEmbed handler for Xalantis Forms (/f/{slug}/embed).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\LocaleManager;

defined( 'ABSPATH' ) || exit;

/**
 * Embeds published Xalantis Forms via [xalantis_form], xalantis/form block or direct URL paste.
 */
final class XalantisFormEmbed {

	public const SHORTCODE_TAG = 'xalantis_form';

	public const BLOCK_NAME = 'xalantis/form';

	public const EMBED_HANDLER_ID = 'xalantis_form_url';

	private const DEFAULT_HEIGHT = 640;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the embed handler.
	 *
	 * @param string $api_base_url Active Xalantis base URL.
	 */
	public function __construct( string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL ) {
		$this->api_base_url = rtrim( $api_base_url, '/' );
	}

	/**
	 * Registers shortcode, block and URL embed handler.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block_and_embed' ) );
	}

	/**
	 * Registers the dynamic block and WordPress embed handler for /f/{slug} URLs.
	 */
	public function register_block_and_embed(): void {
		if ( function_exists( 'register_block_type' ) ) {
			$block_dir = dirname( __DIR__, 2 ) . '/blocks/form';

			if ( file_exists( $block_dir . '/block.json' ) ) {
				register_block_type(
					$block_dir,
					array(
						'render_callback' => array( $this, 'render' ),
					)
				);
			} else {
				register_block_type(
					self::BLOCK_NAME,
					array(
						'render_callback' => array( $this, 'render' ),
					)
				);
			}
		}

		if ( function_exists( 'wp_embed_register_handler' ) ) {
			$quoted_base = preg_quote( $this->api_base_url, '#' );
			wp_embed_register_handler(
				self::EMBED_HANDLER_ID,
				'#' . $quoted_base . '/f/([a-z0-9-]+)(?:/embed)?/?\z#i',
				array( $this, 'handle_url_embed' )
			);
		}
	}

	/**
	 * Callback for wp_embed_register_handler when a user pastes a Xalantis Form URL on its own line.
	 *
	 * @param array<int, string> $matches Regex matches.
	 */
	public function handle_url_embed( array $matches ): string {
		$slug = isset( $matches[1] ) ? strtolower( $matches[1] ) : '';

		return $this->render( array( 'slug' => $slug ) );
	}

	/**
	 * Renders the Xalantis Form iframe.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$atts = is_array( $attributes ) ? $attributes : array();
		$slug = isset( $atts['slug'] ) && is_string( $atts['slug'] )
			? strtolower( trim( sanitize_text_field( $atts['slug'] ) ) )
			: '';

		if ( '' === $slug || 1 !== preg_match( SiteSettings::SLUG_PATTERN, $slug ) ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$height = isset( $atts['height'] ) && is_numeric( $atts['height'] ) && (int) $atts['height'] >= 280
			? (int) $atts['height']
			: self::DEFAULT_HEIGHT;
		$title  = isset( $atts['title'] ) && is_string( $atts['title'] ) && '' !== trim( $atts['title'] )
			? trim( $atts['title'] )
			: __( 'Form', 'xalantis' );

		$embed_url       = $this->api_base_url . '/f/' . rawurlencode( $slug ) . '/embed';
		$explicit_locale = isset( $atts['locale'] ) && is_string( $atts['locale'] ) ? $atts['locale'] : '';
		$lang            = LocaleManager::two_letter_code( $explicit_locale );
		if ( '' !== $lang && in_array( $lang, LocaleManager::SUPPORTED_TWO_LETTER_CODES, true ) ) {
			$embed_url .= '?' . http_build_query( array( 'lang' => $lang ), '', '&', PHP_QUERY_RFC3986 );
		}

		return sprintf(
			'<iframe class="xalantis-embed-frame" title="%1$s" src="%2$s" height="%3$d" loading="lazy"></iframe>',
			esc_attr( $title ),
			esc_url( $embed_url ),
			$height
		);
	}
}
