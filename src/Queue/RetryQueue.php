<?php
/**
 * Asynchronous retry queue for retryable Xalantis API writes.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Queue;

use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Http\ApiResult;
use Xalantis\WordPress\Logging\SyncLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Persists failed writes when ApiResult::is_retryable() is true and replays them via WP-Cron.
 *
 * Every retry reuses the exact original Idempotency-Key and payload so Xalantis
 * guarantees at-most-once side effects even across timeouts.
 */
final class RetryQueue {

	public const OPTION_NAME = 'xalantis_retry_queue';

	public const CRON_HOOK = 'xalantis_process_retry_queue';

	private const MAX_QUEUE_SIZE = 100;

	private const MAX_ATTEMPTS = 5;

	/**
	 * Backoff schedule in seconds for attempts 1..4.
	 */
	private const BACKOFF_SECONDS = array( 60, 180, 600, 1800 );

	/**
	 * Callback returning an ApiClient or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Diagnostic sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $logger;

	/**
	 * Builds the retry queue.
	 *
	 * @param Closure    $api_client_provider Returns an ApiClient when connected.
	 * @param SyncLogger $logger              Diagnostic logger.
	 */
	public function __construct( Closure $api_client_provider, SyncLogger $logger ) {
		$this->api_client_provider = $api_client_provider;
		$this->logger              = $logger;
	}

	/**
	 * Hooks the background worker into WP-Cron.
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'handle_cron' ) );
	}

	/**
	 * WP-Cron callback processing due retry items.
	 */
	public function handle_cron(): void {
		$this->process_due_items( false );
	}

	/**
	 * Sends a POST write immediately and queues it for retry on transient failure (0, 429, 5xx).
	 *
	 * @param ApiClient            $api_client      Authenticated API client.
	 * @param string               $feature         Feature identifier (for example "newsletter").
	 * @param string               $path            Relative API path (for example "contacts").
	 * @param array<string, mixed> $payload         JSON body.
	 * @param string               $idempotency_key Stable idempotency key.
	 */
	public function post_with_retry(
		ApiClient $api_client,
		string $feature,
		string $path,
		array $payload,
		string $idempotency_key
	): ApiResult {
		$result = $api_client->post( $path, $payload, $idempotency_key );

		if ( $result->is_successful() ) {
			$this->logger->record( $feature, $path, SyncLogger::OUTCOME_SUCCESS, $result->status_code(), null, 1 );
			return $result;
		}

		if ( $result->is_retryable() && $this->enqueue( $feature, $path, $payload, $idempotency_key, $result->retry_after_seconds() ) ) {
			$this->logger->record( $feature, $path, SyncLogger::OUTCOME_QUEUED, $result->status_code(), $result->error_code(), 1 );
			return $result;
		}

		$this->logger->record( $feature, $path, SyncLogger::OUTCOME_FAILED, $result->status_code(), $result->error_code(), 1 );

		return $result;
	}

	/**
	 * Enqueues a retryable write if not already queued under the same idempotency key.
	 *
	 * @param string               $feature             Feature identifier.
	 * @param string               $path                Relative API path.
	 * @param array<string, mixed> $payload             Original JSON body.
	 * @param string               $idempotency_key     Original idempotency key.
	 * @param int|null             $retry_after_seconds Optional server-requested delay.
	 */
	public function enqueue(
		string $feature,
		string $path,
		array $payload,
		string $idempotency_key,
		?int $retry_after_seconds = null
	): bool {
		$items = $this->items();

		foreach ( $items as $existing ) {
			if ( $existing['idempotency_key'] === $idempotency_key ) {
				return true;
			}
		}

		if ( count( $items ) >= self::MAX_QUEUE_SIZE ) {
			return false;
		}

		$delay        = $this->compute_delay( 1, $retry_after_seconds );
		$next_attempt = time() + $delay;
		$items[]      = array(
			'feature'         => sanitize_key( $feature ),
			'path'            => $path,
			'payload'         => $payload,
			'idempotency_key' => $idempotency_key,
			'attempts'        => 1,
			'next_attempt_at' => $next_attempt,
			'queued_at'       => gmdate( 'c' ),
		);

		update_option( self::OPTION_NAME, $items, false );
		$this->schedule_next_run( $next_attempt );

		return true;
	}

	/**
	 * Replays due items in the queue.
	 *
	 * @param bool $force_all When true (manual admin/CLI flush), ignores next_attempt_at timestamps.
	 * @return int Number of items processed during this run.
	 */
	public function process_due_items( bool $force_all = false ): int {
		$items = $this->items();

		if ( array() === $items ) {
			return 0;
		}

		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return 0;
		}

		$now           = time();
		$remaining     = array();
		$earliest_next = null;
		$processed     = 0;

		foreach ( $items as $item ) {
			if ( ! $force_all && $item['next_attempt_at'] > $now ) {
				$remaining[]   = $item;
				$earliest_next = null === $earliest_next ? $item['next_attempt_at'] : min( $earliest_next, $item['next_attempt_at'] );
				continue;
			}

			++$processed;
			$attempt_number = $item['attempts'] + 1;
			$result         = $api_client->post( $item['path'], $item['payload'], $item['idempotency_key'] );

			if ( $result->is_successful() ) {
				$this->logger->record( $item['feature'], $item['path'], SyncLogger::OUTCOME_SUCCESS, $result->status_code(), null, $attempt_number );
				continue;
			}

			if ( $result->is_retryable() && $attempt_number < self::MAX_ATTEMPTS ) {
				$delay                   = $this->compute_delay( $attempt_number, $result->retry_after_seconds() );
				$item['attempts']        = $attempt_number;
				$item['next_attempt_at'] = $now + $delay;
				$remaining[]             = $item;
				$earliest_next           = null === $earliest_next ? $item['next_attempt_at'] : min( $earliest_next, $item['next_attempt_at'] );
				$this->logger->record( $item['feature'], $item['path'], SyncLogger::OUTCOME_QUEUED, $result->status_code(), $result->error_code(), $attempt_number );
				continue;
			}

			$this->logger->record( $item['feature'], $item['path'], SyncLogger::OUTCOME_FAILED, $result->status_code(), $result->error_code(), $attempt_number );
		}

		if ( array() === $remaining ) {
			delete_option( self::OPTION_NAME );
		} else {
			update_option( self::OPTION_NAME, $remaining, false );
			if ( null !== $earliest_next ) {
				$this->schedule_next_run( $earliest_next );
			}
		}

		return $processed;
	}

	/**
	 * Number of pending items currently in the retry queue.
	 */
	public function pending_count(): int {
		return count( $this->items() );
	}

	/**
	 * Exports pending items matching an email address (WordPress GDPR personal data exporter).
	 *
	 * @param string $email Visitor email address.
	 * @return array<int, array{feature: string, path: string, queued_at: string}>
	 */
	public function export_by_email( string $email ): array {
		$needle  = strtolower( trim( $email ) );
		$matches = array();

		if ( '' === $needle ) {
			return $matches;
		}

		foreach ( $this->items() as $item ) {
			if ( $this->payload_mentions_email( $item['payload'], $needle ) ) {
				$matches[] = array(
					'feature'   => $item['feature'],
					'path'      => $item['path'],
					'queued_at' => $item['queued_at'],
				);
			}
		}

		return $matches;
	}

	/**
	 * Removes pending items matching an email address (WordPress GDPR personal data eraser).
	 *
	 * @param string $email Visitor email address.
	 * @return int Number of removed items.
	 */
	public function erase_by_email( string $email ): int {
		$needle = strtolower( trim( $email ) );

		if ( '' === $needle ) {
			return 0;
		}

		$items     = $this->items();
		$remaining = array();
		$removed   = 0;

		foreach ( $items as $item ) {
			if ( $this->payload_mentions_email( $item['payload'], $needle ) ) {
				++$removed;
				continue;
			}
			$remaining[] = $item;
		}

		if ( $removed > 0 ) {
			if ( array() === $remaining ) {
				delete_option( self::OPTION_NAME );
			} else {
				update_option( self::OPTION_NAME, $remaining, false );
			}
		}

		return $removed;
	}

	/**
	 * Clears the entire retry queue.
	 */
	public function clear(): void {
		delete_option( self::OPTION_NAME );
	}

	/**
	 * Returns validated queued items.
	 *
	 * @return array<int, array{feature: string, path: string, payload: array<string, mixed>, idempotency_key: string, attempts: int, next_attempt_at: int, queued_at: string}>
	 */
	private function items(): array {
		$stored = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$valid = array();

		foreach ( $stored as $item ) {
			if (
				! is_array( $item )
				|| empty( $item['path'] ) || ! is_string( $item['path'] )
				|| ! isset( $item['payload'] ) || ! is_array( $item['payload'] )
				|| empty( $item['idempotency_key'] ) || ! is_string( $item['idempotency_key'] )
			) {
				continue;
			}

			$valid[] = array(
				'feature'         => isset( $item['feature'] ) && is_string( $item['feature'] ) ? $item['feature'] : 'api',
				'path'            => $item['path'],
				'payload'         => $item['payload'],
				'idempotency_key' => $item['idempotency_key'],
				'attempts'        => isset( $item['attempts'] ) && is_numeric( $item['attempts'] ) ? max( 1, (int) $item['attempts'] ) : 1,
				'next_attempt_at' => isset( $item['next_attempt_at'] ) && is_numeric( $item['next_attempt_at'] ) ? (int) $item['next_attempt_at'] : 0,
				'queued_at'       => isset( $item['queued_at'] ) && is_string( $item['queued_at'] ) ? $item['queued_at'] : '',
			);
		}

		return $valid;
	}

	/**
	 * Computes retry delay respecting server Retry-After headers and bounded backoff.
	 *
	 * @param int      $attempt_number      1-based attempt number.
	 * @param int|null $retry_after_seconds Optional server Retry-After delay.
	 */
	private function compute_delay( int $attempt_number, ?int $retry_after_seconds ): int {
		$index   = min( count( self::BACKOFF_SECONDS ) - 1, max( 0, $attempt_number - 1 ) );
		$default = self::BACKOFF_SECONDS[ $index ];

		if ( null !== $retry_after_seconds && $retry_after_seconds > 0 ) {
			return min( 3600, max( $default, $retry_after_seconds ) );
		}

		return $default;
	}

	/**
	 * Schedules a single WP-Cron run when none is scheduled sooner.
	 *
	 * @param int $timestamp Unix timestamp.
	 */
	private function schedule_next_run( int $timestamp ): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}

		$existing = wp_next_scheduled( self::CRON_HOOK );

		if ( false === $existing || $existing > $timestamp ) {
			wp_schedule_single_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Checks whether a queued payload contains a given lowercase email.
	 *
	 * @param array<string, mixed> $payload Queued JSON payload.
	 * @param string               $email   Normalized lowercase email.
	 */
	private function payload_mentions_email( array $payload, string $email ): bool {
		foreach ( array( 'email', 'requester_email' ) as $field ) {
			if ( isset( $payload[ $field ] ) && is_string( $payload[ $field ] ) && strtolower( trim( $payload[ $field ] ) ) === $email ) {
				return true;
			}
		}

		if (
			isset( $payload['customer'] )
			&& is_array( $payload['customer'] )
			&& isset( $payload['customer']['email'] )
			&& is_string( $payload['customer']['email'] )
			&& strtolower( trim( $payload['customer']['email'] ) ) === $email
		) {
			return true;
		}

		return false;
	}
}
