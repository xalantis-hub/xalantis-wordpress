<?php
/**
 * Bounded, PII-free synchronisation log for administrator diagnostics.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Records recent outbound API outcomes without storing secrets, tokens or personal data.
 */
final class SyncLogger {

	public const OPTION_NAME = 'xalantis_sync_log';

	public const OUTCOME_SUCCESS = 'success';

	public const OUTCOME_QUEUED = 'queued';

	public const OUTCOME_FAILED = 'failed';

	private const MAX_ENTRIES = 50;

	/**
	 * Appends a diagnostic entry to the ring buffer.
	 *
	 * @param string      $feature     Feature slug (for example "newsletter", "contact", "woocommerce").
	 * @param string      $endpoint    Relative API path (for example "contacts").
	 * @param string      $outcome     One of the OUTCOME_* constants.
	 * @param int         $status_code HTTP status code (0 on network failure).
	 * @param string|null $error_code  Machine-readable error code when unsuccessful.
	 * @param int         $attempts    Attempt count (1 for first attempt).
	 */
	public function record(
		string $feature,
		string $endpoint,
		string $outcome,
		int $status_code,
		?string $error_code = null,
		int $attempts = 1
	): void {
		$entries = $this->entries();

		array_unshift(
			$entries,
			array(
				'occurred_at' => gmdate( 'c' ),
				'feature'     => sanitize_key( $feature ),
				'endpoint'    => substr( sanitize_text_field( $endpoint ), 0, 120 ),
				'outcome'     => in_array( $outcome, array( self::OUTCOME_SUCCESS, self::OUTCOME_QUEUED, self::OUTCOME_FAILED ), true )
					? $outcome
					: self::OUTCOME_FAILED,
				'status_code' => max( 0, $status_code ),
				'error_code'  => null !== $error_code && '' !== $error_code ? substr( sanitize_text_field( $error_code ), 0, 80 ) : null,
				'attempts'    => max( 1, $attempts ),
			)
		);

		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
		}

		update_option( self::OPTION_NAME, $entries, false );
	}

	/**
	 * Returns stored log entries, newest first.
	 *
	 * @return array<int, array{occurred_at: string, feature: string, endpoint: string, outcome: string, status_code: int, error_code: string|null, attempts: int}>
	 */
	public function entries(): array {
		$stored = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$valid = array();

		foreach ( $stored as $item ) {
			if ( ! is_array( $item ) || empty( $item['occurred_at'] ) || ! is_string( $item['occurred_at'] ) ) {
				continue;
			}

			$valid[] = array(
				'occurred_at' => $item['occurred_at'],
				'feature'     => isset( $item['feature'] ) && is_string( $item['feature'] ) ? $item['feature'] : 'api',
				'endpoint'    => isset( $item['endpoint'] ) && is_string( $item['endpoint'] ) ? $item['endpoint'] : '',
				'outcome'     => isset( $item['outcome'] ) && is_string( $item['outcome'] ) ? $item['outcome'] : self::OUTCOME_FAILED,
				'status_code' => isset( $item['status_code'] ) && is_numeric( $item['status_code'] ) ? (int) $item['status_code'] : 0,
				'error_code'  => isset( $item['error_code'] ) && is_string( $item['error_code'] ) ? $item['error_code'] : null,
				'attempts'    => isset( $item['attempts'] ) && is_numeric( $item['attempts'] ) ? max( 1, (int) $item['attempts'] ) : 1,
			);
		}

		return $valid;
	}

	/**
	 * Clears all stored log entries.
	 */
	public function clear(): void {
		delete_option( self::OPTION_NAME );
	}
}
