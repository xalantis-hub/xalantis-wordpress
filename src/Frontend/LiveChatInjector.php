<?php
/**
 * Site-wide Xalantis Live Chat launcher (window.$xalantisChat) and CTA button shortcode.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Closure;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the official Xalantis Live Chat widget (/sdk/livechat.js) via window.xalantisChatSettings
 * with optional HMAC visitor verification (ADR-0344, ADR-0348, ADR-0350) and [xalantis_livechat_button].
 */
final class LiveChatInjector {

	public const SCRIPT_HANDLE = 'xalantis-livechat-sdk';

	public const BUTTON_SHORTCODE_TAG = 'xalantis_livechat_button';

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Lazy provider or instance of CredentialStore (avoids calling wp_salt() until needed).
	 *
	 * @var CredentialStore|Closure
	 */
	private $credential_store;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the injector.
	 *
	 * @param SiteSettings            $site_settings    Site settings store.
	 * @param CredentialStore|Closure $credential_store Secret store or lazy provider.
	 * @param string                  $api_base_url     Active Xalantis base URL.
	 */
	public function __construct(
		SiteSettings $site_settings,
		$credential_store,
		string $api_base_url
	) {
		$this->site_settings    = $site_settings;
		$this->credential_store = $credential_store;
		$this->api_base_url     = rtrim( $api_base_url, '/' );
	}

	/**
	 * Hooks script enqueueing and the CTA button shortcode.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_livechat' ), 20 );
		add_shortcode( self::BUTTON_SHORTCODE_TAG, array( $this, 'render_button_shortcode' ) );
	}

	/**
	 * Enqueues the official Xalantis Live Chat SDK with window.xalantisChatSettings before load
	 * and optional verified visitor identity after load.
	 */
	public function enqueue_livechat(): void {
		$settings_js = $this->build_settings_script();

		if ( '' === $settings_js ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->sdk_url(),
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Served dynamically by Xalantis with its own Cache-Control headers.
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		wp_add_inline_script( self::SCRIPT_HANDLE, $settings_js, 'before' );

		$identity_js = $this->build_identity_script();
		if ( '' !== $identity_js ) {
			wp_add_inline_script( self::SCRIPT_HANDLE, $identity_js, 'after' );
		}
	}

	/**
	 * Canonical URL of the Xalantis Live Chat JS SDK.
	 */
	public function sdk_url(): string {
		return $this->api_base_url . '/sdk/livechat.js';
	}

	/**
	 * Builds the combined inline JS configuration (window.xalantisChatSettings + optional setUser).
	 */
	public function build_inline_bootstrap(): string {
		$settings_js = $this->build_settings_script();

		if ( '' === $settings_js ) {
			return '';
		}

		return $settings_js . $this->build_identity_script();
	}

	/**
	 * Builds the pre-SDK window.xalantisChatSettings assignment (official Xalantis embed contract).
	 */
	public function build_settings_script(): string {
		if ( ! $this->site_settings->is_livechat_active() || $this->is_excluded_context() ) {
			return '';
		}

		$settings      = $this->site_settings->all();
		$website_token = (string) $settings['livechat_website_token'];
		$locale        = $this->resolve_two_letter_locale();

		$chat_settings = array(
			'websiteToken' => $website_token,
			'baseUrl'      => $this->api_base_url,
		);

		if ( '' !== $locale ) {
			$chat_settings['locale'] = $locale;
		}

		if ( ! empty( $settings['livechat_respect_consent'] ) && ! $this->has_statistics_consent() ) {
			$chat_settings['presence'] = false;
		}

		$encoded = wp_json_encode( $chat_settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( false === $encoded ) {
			return '';
		}

		return 'window.xalantisChatSettings=' . $encoded . ';';
	}

	/**
	 * Builds the post-SDK setUser(identifier, userProps, identifierHash) & setCustomAttributes calls.
	 */
	public function build_identity_script(): string {
		$settings = $this->site_settings->all();
		if ( empty( $settings['livechat_identify_users'] ) ) {
			return '';
		}

		$identity_payload = $this->build_authenticated_user_payload();
		if ( null === $identity_payload ) {
			return '';
		}

		$encoded_id    = wp_json_encode( $identity_payload['identifier'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$encoded_props = wp_json_encode( $identity_payload['user_props'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$encoded_hash  = wp_json_encode( $identity_payload['identifier_hash'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$encoded_attrs = wp_json_encode( $identity_payload['custom_attributes'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		if ( false === $encoded_id || false === $encoded_props || false === $encoded_hash ) {
			return '';
		}

		$calls = 'window.$xalantisChat.setUser(' . $encoded_id . ',' . $encoded_props . ',' . $encoded_hash . ');';

		if ( false !== $encoded_attrs && array() !== $identity_payload['custom_attributes'] ) {
			$calls .= 'window.$xalantisChat.setCustomAttributes(' . $encoded_attrs . ');';
		}

		return 'if(window.$xalantisChat){' . $calls . '}';
	}

	/**
	 * Renders a button that opens the Live Chat panel on click.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode attributes.
	 */
	public function render_button_shortcode( $attributes = array() ): string {
		if ( ! $this->site_settings->is_livechat_active() ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( FrontendAssets::SCRIPT_HANDLE );
		}

		$atts  = is_array( $attributes ) ? $attributes : array();
		$label = isset( $atts['label'] ) && is_string( $atts['label'] ) && '' !== trim( $atts['label'] )
			? trim( $atts['label'] )
			: __( 'Chat with us', 'xalantis' );

		return sprintf(
			'<div class="xalantis-block-wrap"><button type="button" class="xalantis-button xalantis-livechat-trigger" data-xalantis-open-chat="1">%s</button></div>',
			esc_html( $label )
		);
	}

	/**
	 * Builds the verified visitor identity and custom attributes for a logged-in WordPress user.
	 *
	 * @return array{identifier: string, user_props: array<string, string>, identifier_hash: string|null, custom_attributes: array<string, scalar>}|null
	 */
	private function build_authenticated_user_payload(): ?array {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! function_exists( 'wp_get_current_user' ) ) {
			return null;
		}

		$current_user = wp_get_current_user();

		if ( 0 === (int) $current_user->ID || '' === $current_user->user_email ) {
			return null;
		}

		$identifier  = 'wp-user-' . (int) $current_user->ID;
		$store       = $this->credential_store instanceof Closure ? ( $this->credential_store )() : $this->credential_store;
		$hmac_secret = $store instanceof CredentialStore ? $store->livechat_hmac_secret() : null;
		$hash        = null !== $hmac_secret ? hash_hmac( 'sha256', $identifier, $hmac_secret ) : null;

		$custom_attributes = array(
			'wp_user_id' => (int) $current_user->ID,
			'wp_roles'   => implode( ',', $current_user->roles ),
		);

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'xalantis_livechat_custom_attributes', $custom_attributes, $current_user );
			if ( is_array( $filtered ) ) {
				$custom_attributes = array();
				foreach ( $filtered as $key => $val ) {
					if ( is_string( $key ) && '' !== $key && is_scalar( $val ) ) {
						$custom_attributes[ substr( $key, 0, 64 ) ] = $val;
					}
				}
			}
		}

		return array(
			'identifier'        => $identifier,
			'user_props'        => array(
				'email' => (string) $current_user->user_email,
				'name'  => '' !== $current_user->display_name ? (string) $current_user->display_name : (string) $current_user->user_login,
			),
			'identifier_hash'   => $hash,
			'custom_attributes' => $custom_attributes,
		);
	}

	/**
	 * Checks whether the current request is a feed, embed, preview or excluded path.
	 */
	private function is_excluded_context(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return true;
		}
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return true;
		}
		if ( function_exists( 'is_embed' ) && is_embed() ) {
			return true;
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return true;
		}

		$settings       = $this->site_settings->all();
		$excluded_paths = (string) $settings['livechat_excluded_paths'];

		if ( '' === $excluded_paths ) {
			return false;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		$path_only   = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		if ( '' === $path_only ) {
			return false;
		}

		foreach ( explode( "\n", $excluded_paths ) as $prefix ) {
			$trimmed = trim( $prefix );
			if ( '' !== $trimmed && 0 === strpos( $path_only, $trimmed ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks WP Consent API statistics consent when available.
	 */
	private function has_statistics_consent(): bool {
		if ( function_exists( 'wp_has_consent' ) ) {
			return (bool) wp_has_consent( 'statistics' );
		}

		return false;
	}

	/**
	 * Resolves a 2-letter locale supported by Live Chat (fr or en).
	 */
	private function resolve_two_letter_locale(): string {
		if ( ! function_exists( 'get_locale' ) ) {
			return '';
		}

		$short = substr( strtolower( trim( (string) get_locale() ) ), 0, 2 );

		return in_array( $short, array( 'fr', 'en' ), true ) ? $short : '';
	}
}
