<?php
/**
 * Probes the Xalantis API connection and stores the latest report.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Connection;

use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Http\ApiResult;

defined( 'ABSPATH' ) || exit;

/**
 * Calls GET /api/v1/connection?origin=<site_origin> (ADR-0271) and caches the report.
 */
final class ConnectionProbe {

	public const OPTION_NAME = 'xalantis_connection_report';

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
	 * Deletes the stored connection report.
	 */
	public function clear(): void {
		delete_option( self::OPTION_NAME );
	}
}
