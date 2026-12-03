<?php
/**
 * Non-secret configuration of the plugin (Startup public slug, Live Chat, form bridges, WooCommerce).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and persists non-secret plugin settings in a single option.
 */
final class SiteSettings {

	public const OPTION_NAME = 'xalantis_site_settings';

	public const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

	public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,119}\z/';

	public const WEBSITE_TOKEN_PATTERN = '/^[A-Za-z0-9_-]{12,64}\z/';

	public const SUPPORTED_FORM_BUILDERS = array(
		'cf7',
		'wpforms',
		'elementor',
		'gravityforms',
		'fluentforms',
	);

	public const SUPPORTED_DESTINATIONS = array(
		'crm',
		'ticket',
		'both',
	);

	public const SUPPORTED_FINANCE_PAYMENT_METHODS = array(
		'card',
		'mobile_money',
		'bank_transfer',
		'cash',
		'cheque',
		'other',
	);

	public const SUPPORTED_FINANCE_TAX_CODES = array(
		'',
		'TVA',
		'TVAB',
		'TVAC',
		'TVAD',
	);

	/**
	 * Cached merged settings array.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cached = null;

	/**
	 * Default values for every setting.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'public_slug'                        => '',
			'livechat_enabled'                   => false,
			'livechat_website_token'             => '',
			'livechat_position'                  => 'right',
			'livechat_style'                     => 'bubble',
			'livechat_label'                     => '',
			'livechat_identify_users'            => true,
			'livechat_respect_consent'           => false,
			'livechat_excluded_paths'            => '',
			'utm_tracking_enabled'               => true,
			'form_bridges_enabled'               => array(),
			'form_bridges_destination'           => 'crm',
			'form_bridges_pipeline_uuid'         => '',
			'form_bridges_stage_uuid'            => '',
			'form_bridges_ticket_category_uuid'  => '',
			'form_bridges_newsletter_topic_uuid' => '',
			'woocommerce_sync_customers'         => false,
			'woocommerce_sync_orders'            => false,
			'woocommerce_sync_finance'           => false,
			'woocommerce_finance_payment_method' => 'card',
			'woocommerce_finance_tax_code'       => '',
			'woocommerce_finance_wallet_uuid'    => '',
			'woocommerce_checkout_optin'         => false,
			'woocommerce_checkout_topic_uuid'    => '',
			'woocommerce_order_tickets'          => false,
			'woocommerce_pipeline_uuid'          => '',
			'woocommerce_stage_uuid'             => '',
			'woocommerce_automation_webhook_url' => '',
		);
	}

	/**
	 * Returns the current sanitized settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->cached ) {
			$stored       = get_option( self::OPTION_NAME, array() );
			$this->cached = self::sanitize( is_array( $stored ) ? $stored : array() );
		}

		return $this->cached;
	}

	/**
	 * Merges and persists partial settings updates.
	 *
	 * @param array<string, mixed> $changes Partial map of new setting values.
	 * @param string               $base_url Active Xalantis base URL used to validate webhook URLs.
	 */
	public function update( array $changes, string $base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL ): void {
		$merged       = array_merge( $this->all(), $changes );
		$sanitized    = self::sanitize( $merged, $base_url );
		$this->cached = $sanitized;

		update_option( self::OPTION_NAME, $sanitized, true );
	}

	/**
	 * Deletes all saved settings.
	 */
	public function clear(): void {
		$this->cached = null;
		delete_option( self::OPTION_NAME );
	}

	/**
	 * Public Hub slug explicitly configured by the administrator (for Startup plan or override).
	 */
	public function public_slug(): string {
		$all = $this->all();
		return (string) $all['public_slug'];
	}

	/**
	 * Whether the site-wide Live Chat launcher is enabled and has a valid website token.
	 */
	public function is_livechat_active(): bool {
		$all = $this->all();
		return true === $all['livechat_enabled'] && '' !== $all['livechat_website_token'];
	}

	/**
	 * Whether a specific third-party form builder bridge is enabled.
	 *
	 * @param string $builder_slug One of SUPPORTED_FORM_BUILDERS.
	 */
	public function is_form_bridge_enabled( string $builder_slug ): bool {
		$all     = $this->all();
		$enabled = is_array( $all['form_bridges_enabled'] ) ? $all['form_bridges_enabled'] : array();
		return in_array( $builder_slug, $enabled, true );
	}

	/**
	 * Sanitizes an arbitrary input map against the settings schema.
	 *
	 * @param array<string, mixed> $input    Candidate values.
	 * @param string               $base_url Active Xalantis base URL.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input, string $base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL ): array {
		$defaults = self::defaults();

		$public_slug = isset( $input['public_slug'] ) && is_string( $input['public_slug'] )
			? strtolower( trim( sanitize_text_field( $input['public_slug'] ) ) )
			: '';
		if ( 1 !== preg_match( self::SLUG_PATTERN, $public_slug ) ) {
			$public_slug = '';
		}

		$website_token = isset( $input['livechat_website_token'] ) && is_string( $input['livechat_website_token'] )
			? trim( sanitize_text_field( $input['livechat_website_token'] ) )
			: '';
		if ( 1 !== preg_match( self::WEBSITE_TOKEN_PATTERN, $website_token ) ) {
			$website_token = '';
		}

		$position = isset( $input['livechat_position'] ) && 'left' === $input['livechat_position'] ? 'left' : 'right';
		$style    = isset( $input['livechat_style'] ) && 'pill' === $input['livechat_style'] ? 'pill' : 'bubble';
		$label    = isset( $input['livechat_label'] ) && is_string( $input['livechat_label'] )
			? substr( trim( sanitize_text_field( $input['livechat_label'] ) ), 0, 80 )
			: '';

		$excluded_paths = isset( $input['livechat_excluded_paths'] ) && is_string( $input['livechat_excluded_paths'] )
			? self::sanitize_excluded_paths( $input['livechat_excluded_paths'] )
			: '';

		$bridges = array();
		if ( isset( $input['form_bridges_enabled'] ) && is_array( $input['form_bridges_enabled'] ) ) {
			foreach ( $input['form_bridges_enabled'] as $candidate ) {
				if ( is_string( $candidate ) && in_array( $candidate, self::SUPPORTED_FORM_BUILDERS, true ) && ! in_array( $candidate, $bridges, true ) ) {
					$bridges[] = $candidate;
				}
			}
		}

		$destination = isset( $input['form_bridges_destination'] ) && is_string( $input['form_bridges_destination'] ) && in_array( $input['form_bridges_destination'], self::SUPPORTED_DESTINATIONS, true )
			? $input['form_bridges_destination']
			: $defaults['form_bridges_destination'];

		$automation_url = isset( $input['woocommerce_automation_webhook_url'] ) && is_string( $input['woocommerce_automation_webhook_url'] )
			? self::sanitize_automation_webhook_url( $input['woocommerce_automation_webhook_url'], $base_url )
			: '';

		$finance_method = isset( $input['woocommerce_finance_payment_method'] )
			&& is_string( $input['woocommerce_finance_payment_method'] )
			&& in_array( $input['woocommerce_finance_payment_method'], self::SUPPORTED_FINANCE_PAYMENT_METHODS, true )
			? $input['woocommerce_finance_payment_method']
			: $defaults['woocommerce_finance_payment_method'];

		$raw_tax_code     = isset( $input['woocommerce_finance_tax_code'] ) && is_string( $input['woocommerce_finance_tax_code'] )
			? strtoupper( trim( sanitize_text_field( $input['woocommerce_finance_tax_code'] ) ) )
			: '';
		$finance_tax_code = in_array( $raw_tax_code, self::SUPPORTED_FINANCE_TAX_CODES, true ) ? $raw_tax_code : '';

		return array(
			'public_slug'                        => $public_slug,
			'livechat_enabled'                   => ! empty( $input['livechat_enabled'] ),
			'livechat_website_token'             => $website_token,
			'livechat_position'                  => $position,
			'livechat_style'                     => $style,
			'livechat_label'                     => $label,
			'livechat_identify_users'            => array_key_exists( 'livechat_identify_users', $input ) ? ! empty( $input['livechat_identify_users'] ) : true,
			'livechat_respect_consent'           => ! empty( $input['livechat_respect_consent'] ),
			'livechat_excluded_paths'            => $excluded_paths,
			'utm_tracking_enabled'               => array_key_exists( 'utm_tracking_enabled', $input ) ? ! empty( $input['utm_tracking_enabled'] ) : true,
			'form_bridges_enabled'               => $bridges,
			'form_bridges_destination'           => $destination,
			'form_bridges_pipeline_uuid'         => self::sanitize_uuid( $input['form_bridges_pipeline_uuid'] ?? '' ),
			'form_bridges_stage_uuid'            => self::sanitize_uuid( $input['form_bridges_stage_uuid'] ?? '' ),
			'form_bridges_ticket_category_uuid'  => self::sanitize_uuid( $input['form_bridges_ticket_category_uuid'] ?? '' ),
			'form_bridges_newsletter_topic_uuid' => self::sanitize_uuid( $input['form_bridges_newsletter_topic_uuid'] ?? '' ),
			'woocommerce_sync_customers'         => ! empty( $input['woocommerce_sync_customers'] ),
			'woocommerce_sync_orders'            => ! empty( $input['woocommerce_sync_orders'] ),
			'woocommerce_sync_finance'           => ! empty( $input['woocommerce_sync_finance'] ),
			'woocommerce_finance_payment_method' => $finance_method,
			'woocommerce_finance_tax_code'       => $finance_tax_code,
			'woocommerce_finance_wallet_uuid'    => self::sanitize_uuid( $input['woocommerce_finance_wallet_uuid'] ?? '' ),
			'woocommerce_checkout_optin'         => ! empty( $input['woocommerce_checkout_optin'] ),
			'woocommerce_checkout_topic_uuid'    => self::sanitize_uuid( $input['woocommerce_checkout_topic_uuid'] ?? '' ),
			'woocommerce_order_tickets'          => ! empty( $input['woocommerce_order_tickets'] ),
			'woocommerce_pipeline_uuid'          => self::sanitize_uuid( $input['woocommerce_pipeline_uuid'] ?? '' ),
			'woocommerce_stage_uuid'             => self::sanitize_uuid( $input['woocommerce_stage_uuid'] ?? '' ),
			'woocommerce_automation_webhook_url' => $automation_url,
		);
	}

	/**
	 * Validates a UUID string, returning empty string when invalid.
	 *
	 * @param mixed $candidate Candidate UUID.
	 */
	private static function sanitize_uuid( $candidate ): string {
		if ( ! is_string( $candidate ) ) {
			return '';
		}

		$trimmed = strtolower( trim( $candidate ) );

		return 1 === preg_match( self::UUID_PATTERN, $trimmed ) ? $trimmed : '';
	}

	/**
	 * Normalizes newline-separated URL path prefixes.
	 *
	 * @param string $raw Raw textarea value.
	 */
	private static function sanitize_excluded_paths( string $raw ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $raw );

		if ( ! is_array( $lines ) ) {
			return '';
		}

		$clean = array();

		foreach ( $lines as $line ) {
			$trimmed = trim( sanitize_text_field( $line ) );
			if ( '' === $trimmed ) {
				continue;
			}
			if ( '/' !== $trimmed[0] ) {
				$trimmed = '/' . $trimmed;
			}
			$clean[] = substr( $trimmed, 0, 200 );
			if ( count( $clean ) >= 50 ) {
				break;
			}
		}

		return implode( "\n", $clean );
	}

	/**
	 * Accepts only inbound automation webhook URLs pointing to the configured Xalantis host (SSRF protection).
	 *
	 * @param string $url      Candidate webhook URL.
	 * @param string $base_url Active Xalantis base URL.
	 */
	private static function sanitize_automation_webhook_url( string $url, string $base_url ): string {
		$trimmed = trim( $url );

		if ( '' === $trimmed ) {
			return '';
		}

		$parts      = wp_parse_url( $trimmed );
		$base_parts = wp_parse_url( $base_url );

		if (
			! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] )
			|| ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] )
		) {
			return '';
		}

		if (
			strtolower( (string) $parts['scheme'] ) !== strtolower( (string) $base_parts['scheme'] )
			|| strtolower( (string) $parts['host'] ) !== strtolower( (string) $base_parts['host'] )
			|| ( $parts['port'] ?? null ) !== ( $base_parts['port'] ?? null )
		) {
			return '';
		}

		if ( 1 !== preg_match( '#^/webhooks/automations/[0-9a-f-]{36}/[A-Za-z0-9]{48}\z#i', (string) $parts['path'] ) ) {
			return '';
		}

		return rtrim( $base_url, '/' ) . $parts['path'];
	}
}
