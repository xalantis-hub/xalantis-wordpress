<?php
/**
 * Snapshot of the Xalantis connection returned by GET /api/v1/connection.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Connection;

use Xalantis\WordPress\Settings\ApiBaseUrlResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable report of the organisation, API key, active modules and feature readiness.
 */
final class ConnectionReport {

	/**
	 * UUID of the connected tenant.
	 *
	 * @var string
	 */
	private string $tenant_uuid;

	/**
	 * Display name of the connected tenant.
	 *
	 * @var string
	 */
	private string $tenant_name;

	/**
	 * Label given to the API key in Xalantis.
	 *
	 * @var string
	 */
	private string $api_key_name;

	/**
	 * Masked prefix of the API key.
	 *
	 * @var string
	 */
	private string $api_key_prefix;

	/**
	 * Scopes granted to the API key.
	 *
	 * @var array<int, string>
	 */
	private array $api_key_scopes;

	/**
	 * ISO-8601 expiration timestamp of the key, or null when it does not expire.
	 *
	 * @var string|null
	 */
	private ?string $api_key_expires_at;

	/**
	 * Canonical slugs of the modules active on the tenant.
	 *
	 * @var array<int, string>
	 */
	private array $active_modules;

	/**
	 * Whether the public support widget is enabled and has at least one allowed origin.
	 *
	 * @var bool
	 */
	private bool $support_widget_available;

	/**
	 * Public Hub slug of the tenant, when published.
	 *
	 * @var string|null
	 */
	private ?string $support_widget_public_slug;

	/**
	 * Canonical iframe URL of the support widget, when available.
	 *
	 * @var string|null
	 */
	private ?string $support_widget_url;

	/**
	 * Whether the WordPress site origin is in the widget allowlist.
	 *
	 * @var bool|null
	 */
	private ?bool $support_widget_origin_allowed;

	/**
	 * Origin of the WordPress site tested against the allowlist.
	 *
	 * @var string
	 */
	private string $site_origin;

	/**
	 * Builds the report.
	 *
	 * @param string             $tenant_uuid                   UUID of the tenant.
	 * @param string             $tenant_name                   Name of the tenant.
	 * @param string             $api_key_name                  Label of the API key.
	 * @param string             $api_key_prefix                Masked prefix of the API key.
	 * @param array<int, string> $api_key_scopes                Granted scopes.
	 * @param string|null        $api_key_expires_at            ISO-8601 expiry or null.
	 * @param array<int, string> $active_modules                Active module slugs.
	 * @param bool               $support_widget_available      Whether the widget is available.
	 * @param string|null        $support_widget_public_slug    Public Hub slug.
	 * @param string|null        $support_widget_url            Canonical iframe URL.
	 * @param bool|null          $support_widget_origin_allowed Whether the site origin is allowed.
	 * @param string             $site_origin                   Origin sent with the probe.
	 */
	private function __construct(
		string $tenant_uuid,
		string $tenant_name,
		string $api_key_name,
		string $api_key_prefix,
		array $api_key_scopes,
		?string $api_key_expires_at,
		array $active_modules,
		bool $support_widget_available,
		?string $support_widget_public_slug,
		?string $support_widget_url,
		?bool $support_widget_origin_allowed,
		string $site_origin
	) {
		$this->tenant_uuid                   = $tenant_uuid;
		$this->tenant_name                   = $tenant_name;
		$this->api_key_name                  = $api_key_name;
		$this->api_key_prefix                = $api_key_prefix;
		$this->api_key_scopes                = $api_key_scopes;
		$this->api_key_expires_at            = $api_key_expires_at;
		$this->active_modules                = $active_modules;
		$this->support_widget_available      = $support_widget_available;
		$this->support_widget_public_slug    = $support_widget_public_slug;
		$this->support_widget_url            = $support_widget_url;
		$this->support_widget_origin_allowed = $support_widget_origin_allowed;
		$this->site_origin                   = $site_origin;
	}

	/**
	 * Hydrates a report from the "data" payload of GET /api/v1/connection.
	 *
	 * @param mixed  $payload     Decoded "data" member of the API response.
	 * @param string $site_origin Origin sent with the probe.
	 */
	public static function from_api_payload( $payload, string $site_origin ): ?self {
		if ( ! is_array( $payload ) ) {
			return null;
		}

		$tenant         = isset( $payload['tenant'] ) && is_array( $payload['tenant'] ) ? $payload['tenant'] : null;
		$api_key        = isset( $payload['api_key'] ) && is_array( $payload['api_key'] ) ? $payload['api_key'] : null;
		$support_widget = isset( $payload['support_widget'] ) && is_array( $payload['support_widget'] ) ? $payload['support_widget'] : null;

		if ( null === $tenant || null === $api_key || null === $support_widget ) {
			return null;
		}

		if ( empty( $tenant['uuid'] ) || ! is_string( $tenant['uuid'] ) || empty( $tenant['name'] ) || ! is_string( $tenant['name'] ) ) {
			return null;
		}

		if ( ! isset( $api_key['name'] ) || ! is_string( $api_key['name'] ) || ! isset( $api_key['prefix'] ) || ! is_string( $api_key['prefix'] ) ) {
			return null;
		}

		$scopes         = isset( $api_key['scopes'] ) && is_array( $api_key['scopes'] ) ? self::string_list( $api_key['scopes'] ) : array();
		$expires_at     = isset( $api_key['expires_at'] ) && is_string( $api_key['expires_at'] ) && '' !== $api_key['expires_at'] ? $api_key['expires_at'] : null;
		$active_modules = isset( $payload['modules'] ) && is_array( $payload['modules'] ) ? self::string_list( $payload['modules'] ) : array();

		$available      = isset( $support_widget['available'] ) && true === $support_widget['available'];
		$public_slug    = isset( $support_widget['public_slug'] ) && is_string( $support_widget['public_slug'] ) && '' !== $support_widget['public_slug']
			? $support_widget['public_slug']
			: null;
		$widget_url     = isset( $support_widget['widget_url'] ) && is_string( $support_widget['widget_url'] ) && self::is_valid_widget_url( $support_widget['widget_url'] )
			? $support_widget['widget_url']
			: null;
		$origin_allowed = isset( $support_widget['origin_allowed'] ) && is_bool( $support_widget['origin_allowed'] )
			? $support_widget['origin_allowed']
			: null;

		return new self(
			$tenant['uuid'],
			$tenant['name'],
			$api_key['name'],
			$api_key['prefix'],
			$scopes,
			$expires_at,
			$active_modules,
			$available,
			$public_slug,
			$widget_url,
			$origin_allowed,
			$site_origin
		);
	}

	/**
	 * Serialises the report for storage in the WordPress options table.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'tenant'         => array(
				'uuid' => $this->tenant_uuid,
				'name' => $this->tenant_name,
			),
			'api_key'        => array(
				'name'       => $this->api_key_name,
				'prefix'     => $this->api_key_prefix,
				'scopes'     => $this->api_key_scopes,
				'expires_at' => $this->api_key_expires_at,
			),
			'modules'        => $this->active_modules,
			'support_widget' => array(
				'available'      => $this->support_widget_available,
				'public_slug'    => $this->support_widget_public_slug,
				'widget_url'     => $this->support_widget_url,
				'origin_allowed' => $this->support_widget_origin_allowed,
			),
			'site_origin'    => $this->site_origin,
		);
	}

	/**
	 * Restores a report previously saved with to_array().
	 *
	 * @param mixed $stored Raw option value.
	 */
	public static function from_array( $stored ): ?self {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$site_origin = isset( $stored['site_origin'] ) && is_string( $stored['site_origin'] ) ? $stored['site_origin'] : '';

		return self::from_api_payload( $stored, $site_origin );
	}

	/**
	 * UUID of the connected tenant.
	 */
	public function tenant_uuid(): string {
		return $this->tenant_uuid;
	}

	/**
	 * Display name of the connected tenant.
	 */
	public function tenant_name(): string {
		return $this->tenant_name;
	}

	/**
	 * Label given to the API key in Xalantis.
	 */
	public function api_key_name(): string {
		return $this->api_key_name;
	}

	/**
	 * Masked prefix of the API key.
	 */
	public function api_key_prefix(): string {
		return $this->api_key_prefix;
	}

	/**
	 * Scopes granted to the API key.
	 *
	 * @return array<int, string>
	 */
	public function api_key_scopes(): array {
		return $this->api_key_scopes;
	}

	/**
	 * ISO-8601 expiration timestamp of the key, or null.
	 */
	public function api_key_expires_at(): ?string {
		return $this->api_key_expires_at;
	}

	/**
	 * Canonical slugs of the modules active on the tenant.
	 *
	 * @return array<int, string>
	 */
	public function active_modules(): array {
		return $this->active_modules;
	}

	/**
	 * Whether the support widget is enabled on Xalantis.
	 */
	public function support_widget_available(): bool {
		return $this->support_widget_available;
	}

	/**
	 * Public Hub slug of the tenant, when published.
	 */
	public function support_widget_public_slug(): ?string {
		return $this->support_widget_public_slug;
	}

	/**
	 * Canonical iframe URL of the support widget, when available.
	 */
	public function support_widget_url(): ?string {
		return $this->support_widget_url;
	}

	/**
	 * Whether the site origin is in the widget allowlist.
	 */
	public function support_widget_origin_allowed(): ?bool {
		return $this->support_widget_origin_allowed;
	}

	/**
	 * Origin sent with the probe.
	 */
	public function site_origin(): string {
		return $this->site_origin;
	}

	/**
	 * Whether the support widget can safely be embedded on this WordPress site.
	 */
	public function is_support_widget_embeddable(): bool {
		return $this->support_widget_available
			&& true === $this->support_widget_origin_allowed
			&& null !== $this->support_widget_url;
	}

	/**
	 * Whether the API key grants a given scope (including module wildcards such as crm:* or *).
	 *
	 * @param string $scope Scope identifier, for example "crm:collect".
	 */
	public function has_scope( string $scope ): bool {
		if ( in_array( $scope, $this->api_key_scopes, true ) || in_array( '*', $this->api_key_scopes, true ) ) {
			return true;
		}

		$colon_pos = strpos( $scope, ':' );
		if ( false !== $colon_pos ) {
			$wildcard = substr( $scope, 0, $colon_pos ) . ':*';
			if ( in_array( $wildcard, $this->api_key_scopes, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a canonical module is active on the connected organisation.
	 *
	 * @param string $module_slug Canonical module slug (for example "crm", "service-desk", "forms").
	 */
	public function has_module( string $module_slug ): bool {
		return in_array( $module_slug, $this->active_modules, true );
	}

	/**
	 * Whether double opt-in newsletter collection is ready (crm module + crm:collect scope).
	 */
	public function is_newsletter_ready(): bool {
		return $this->has_module( 'crm' ) && $this->has_scope( 'crm:collect' );
	}

	/**
	 * Whether CRM contact/client/deal writes are ready (crm module + crm:write scope).
	 */
	public function is_crm_write_ready(): bool {
		return $this->has_module( 'crm' ) && $this->has_scope( 'crm:write' );
	}

	/**
	 * Whether Service Desk ticket creation is ready (service-desk module + tickets:write scope).
	 */
	public function is_tickets_write_ready(): bool {
		return $this->has_module( 'service-desk' ) && $this->has_scope( 'tickets:write' );
	}

	/**
	 * Whether Knowledge Base read/search is ready (service-desk module + knowledge:read scope).
	 */
	public function is_knowledge_read_ready(): bool {
		return $this->has_module( 'service-desk' ) && $this->has_scope( 'knowledge:read' );
	}

	/**
	 * Whether Xalantis Forms listing is ready (forms module + forms:read scope).
	 */
	public function is_forms_read_ready(): bool {
		return $this->has_module( 'forms' ) && $this->has_scope( 'forms:read' );
	}

	/**
	 * Whether the API key explicitly lists a scope without relying on legacy wildcards.
	 *
	 * Sensitive Finance scopes (finance:invoices:write, finance:payments:write) are never
	 * granted implicitly by * or finance:* in Xalantis.
	 *
	 * @param string $scope Exact scope identifier.
	 */
	public function has_explicit_scope( string $scope ): bool {
		return in_array( $scope, $this->api_key_scopes, true );
	}

	/**
	 * Whether external e-commerce invoice & credit-note creation is ready.
	 */
	public function is_finance_invoices_write_ready(): bool {
		return $this->has_module( 'finance' ) && $this->has_explicit_scope( 'finance:invoices:write' );
	}

	/**
	 * Whether external e-commerce payment recording is ready.
	 */
	public function is_finance_payments_write_ready(): bool {
		return $this->has_module( 'finance' ) && $this->has_explicit_scope( 'finance:payments:write' );
	}

	/**
	 * Whether full WooCommerce -> Xalantis Finance synchronisation (invoices, payments & credit notes) is ready.
	 */
	public function is_finance_sync_ready(): bool {
		return $this->is_finance_invoices_write_ready() && $this->is_finance_payments_write_ready();
	}

	/**
	 * Whether the API key expiration date has passed.
	 *
	 * @param int|null $now_timestamp Optional reference Unix timestamp.
	 */
	public function is_expired( ?int $now_timestamp = null ): bool {
		if ( null === $this->api_key_expires_at ) {
			return false;
		}

		$expires_ts = strtotime( $this->api_key_expires_at );

		if ( false === $expires_ts ) {
			return false;
		}

		$now = null !== $now_timestamp ? $now_timestamp : time();

		return $expires_ts <= $now;
	}

	/**
	 * Whether the API key expires within the given number of days.
	 *
	 * @param int      $days          Horizon in days.
	 * @param int|null $now_timestamp Optional reference Unix timestamp.
	 */
	public function expires_within_days( int $days, ?int $now_timestamp = null ): bool {
		if ( null === $this->api_key_expires_at ) {
			return false;
		}

		$expires_ts = strtotime( $this->api_key_expires_at );

		if ( false === $expires_ts ) {
			return false;
		}

		$now = null !== $now_timestamp ? $now_timestamp : time();

		return $expires_ts > $now && ( $expires_ts - $now ) <= ( max( 1, $days ) * 86400 );
	}

	/**
	 * Filters an array down to non-empty strings.
	 *
	 * @param array<mixed> $items Candidate items.
	 * @return array<int, string>
	 */
	private static function string_list( array $items ): array {
		$strings = array();

		foreach ( $items as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$strings[] = $item;
			}
		}

		return $strings;
	}

	/**
	 * Checks that the widget URL is a valid HTTPS (or local HTTP) URL pointing to /o/{slug}/support/widget.
	 *
	 * @param string $url Candidate widget URL.
	 */
	private static function is_valid_widget_url( string $url ): bool {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return false;
		}

		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		if ( ! ApiBaseUrlResolver::is_acceptable( $origin ) ) {
			return false;
		}

		return 1 === preg_match( '#^/o/[a-z0-9-]+/support/widget\z#i', $parts['path'] );
	}
}
