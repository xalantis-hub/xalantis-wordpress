<?php
/**
 * Probes the Xalantis API connection and stores the latest report.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Connection;

use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Http\ApiResult;

defined( 'ABSPATH' ) || exit;

/**
 * Calls GET /api/v1/connection?origin=<site_origin> (ADR-0276) and caches the report.
 */
final class ConnectionProbe {

	public const OPTION_NAME = 'xalantis_connection_report';

	public const CRON_HOOK = 'xalantis_refresh_connection';

	public const AUTO_PROBE_LOCK_TRANSIENT = 'xalantis_auto_probe_lock';

	/**
	 * Home URL of the WordPress site.
	 *
	 * @var string
	 */
	private string $site_url;

	/**
	 * Builds the probe.
	 *
	 * @param string $site_url Home URL of the WordPress site.
	 */
	public function __construct( string $site_url ) {
		$this->site_url = $site_url;
	}

	/**
	 * Registers periodic WP-Cron refresh and automatic initial probe for wp-config.php keys.
	 *
	 * @param Closure $api_client_provider Callback returning an ApiClient or null.
	 */
	public function register_refresh( Closure $api_client_provider ): void {
		add_action(
			self::CRON_HOOK,
			function () use ( $api_client_provider ): void {
				$api_client = $api_client_provider();
				if ( $api_client instanceof ApiClient ) {
					$this->probe( $api_client );
				}
			}
		);

		add_action(
			'init',
			function () use ( $api_client_provider ): void {
				$api_client = $api_client_provider();
				if ( ! $api_client instanceof ApiClient ) {
					return;
				}

				if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) ) {
					if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
						wp_schedule_event( time() + 43200, 'twicedaily', self::CRON_HOOK );
					}
				}

				if ( null === $this->stored_report() && function_exists( 'get_transient' ) && false === get_transient( self::AUTO_PROBE_LOCK_TRANSIENT ) ) {
					set_transient( self::AUTO_PROBE_LOCK_TRANSIENT, '1', 300 );
					$this->probe( $api_client );
				}
			},
			20
		);
	}

	/**
	 * Extracts the scheme://host[:port] origin of the WordPress site.
	 */
	public function site_origin(): string {
		$parts = wp_parse_url( $this->site_url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );

		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}

	/**
	 * Probes Xalantis with the given API client and updates the stored report.
	 *
	 * @param ApiClient $api_client Authenticated API client.
	 */
	public function probe( ApiClient $api_client ): ApiResult {
		$origin = $this->site_origin();
		$query  = '' !== $origin ? array( 'origin' => $origin ) : array();
		$result = $api_client->get( 'connection', $query );

		if ( $result->is_successful() ) {
			$report = ConnectionReport::from_api_payload( $result->data(), $origin );

			if ( null !== $report ) {
				update_option( self::OPTION_NAME, $report->to_array(), false );
			}

			return $result;
		}

		if ( 401 === $result->status_code() || 403 === $result->status_code() ) {
			$this->clear();
		}

		return $result;
	}

	/**
	 * Returns the last stored connection report, if any.
	 */
	public function stored_report(): ?ConnectionReport {
		return ConnectionReport::from_array( get_option( self::OPTION_NAME ) );
	}

	/**
	 * Resolves the active Public Hub slug from the connection report or fallback SiteSettings.
	 *
	 * @param string $fallback_slug Fallback slug configured in SiteSettings.
	 */
	public function effective_public_slug( string $fallback_slug = '' ): string {
		$report = $this->stored_report();

		if ( null !== $report && null !== $report->support_widget_public_slug() && '' !== $report->support_widget_public_slug() ) {
			return $report->support_widget_public_slug();
		}

		return trim( $fallback_slug );
	}

	/**
	 * Deletes the stored connection report.
	 */
	public function clear(): void {
		delete_option( self::OPTION_NAME );
	}
}
