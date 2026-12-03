<?php

namespace Xalantis\WordPress\Tests\Unit\Queue;

use Brain\Monkey\Functions;
use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Tests\TestCase;

final class RetryQueueTest extends TestCase {

	/**
	 * In-memory options store.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();

		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $val ): string {
				return trim( strip_tags( $val ) );
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			function ( string $name, $default_value = false ) {
				return $this->options[ $name ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	public function test_it_queues_retryable_failures_and_replays_with_identical_idempotency_key(): void {
		$captured = array();

		Functions\when( 'wp_remote_request' )->alias(
			static function ( string $url, array $args ) use ( &$captured ): array {
				$captured[] = array(
					'url'  => $url,
					'args' => $args,
				);

				if ( 1 === count( $captured ) ) {
					return array(
						'response' => array( 'code' => 503 ),
						'body'     => '{"success":false,"error":{"code":"UNAVAILABLE","message":"Retry"}}',
						'headers'  => array(),
					);
				}

				return array(
					'response' => array( 'code' => 201 ),
					'body'     => '{"success":true,"data":{"uuid":"11111111-1111-4111-8111-111111111111"}}',
					'headers'  => array(),
				);
			}
		);

		$call_count = 0;
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function () use ( &$call_count ): int {
				++$call_count;
				return 1 === $call_count ? 503 : 201;
			}
		);
		$body_count = 0;
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function () use ( &$body_count ): string {
				++$body_count;
				return 1 === $body_count
					? '{"success":false,"error":{"code":"UNAVAILABLE","message":"Retry"}}'
					: '{"success":true,"data":{"uuid":"11111111-1111-4111-8111-111111111111"}}';
			}
		);

		$client = new ApiClient( 'https://xalantis.com', 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz012345', 'xalantis-wordpress/test' );
		$logger = new SyncLogger();
		$queue  = new RetryQueue(
			Closure::fromCallable(
				static function () use ( $client ): ApiClient {
					return $client;
				}
			),
			$logger
		);

		$first = $queue->post_with_retry(
			$client,
			'contact',
			'contacts',
			array( 'email' => 'awa@example.com' ),
			'idem-fixed-key-001'
		);

		self::assertFalse( $first->is_successful() );
		self::assertSame( 1, $queue->pending_count() );
		self::assertCount( 1, $queue->export_by_email( 'AWA@example.com' ) );

		$processed = $queue->process_due_items( true );
		self::assertSame( 1, $processed );
		self::assertSame( 0, $queue->pending_count() );
		self::assertSame( 'idem-fixed-key-001', $captured[0]['args']['headers']['Idempotency-Key'] );
		self::assertSame( 'idem-fixed-key-001', $captured[1]['args']['headers']['Idempotency-Key'] );
		self::assertSame( SyncLogger::OUTCOME_SUCCESS, $logger->entries()[0]['outcome'] );
	}

	public function test_it_erases_queued_items_matching_email_for_gdpr(): void {
		$logger = new SyncLogger();
		$queue  = new RetryQueue(
			Closure::fromCallable(
				static function (): ?ApiClient {
					return null;
				}
			),
			$logger
		);

		$queue->enqueue( 'newsletter', 'marketing/subscription-requests', array( 'email' => 'delete.me@example.com' ), 'idem-1' );
		$queue->enqueue( 'newsletter', 'marketing/subscription-requests', array( 'email' => 'keep.me@example.com' ), 'idem-2' );
		$queue->enqueue( 'woocommerce_finance', 'finance/invoices', array( 'customer' => array( 'email' => 'delete.me@example.com' ) ), 'idem-3' );

		self::assertCount( 2, $queue->export_by_email( 'DELETE.ME@example.com' ) );
		self::assertSame( 2, $queue->erase_by_email( 'DELETE.ME@example.com' ) );
		self::assertSame( 1, $queue->pending_count() );
	}
}
