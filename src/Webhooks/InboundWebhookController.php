<?php
/**
 * Signed inbound webhook receiver for Xalantis outbound webhooks (TICKET-138 v2 & v1 HMAC).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Webhooks;

use Closure;
use WP_REST_Request;
use WP_REST_Response;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Support\TransientCacheCleaner;

defined( 'ABSPATH' ) || exit;

/**
 * Receives signed webhooks at POST /wp-json/xalantis/v1/webhooks, enforces replay & idempotency
 * guards, invalidates cached content transients and fires the xalantis_webhook_received action.
 */
final class InboundWebhookController {

	public const REST_NAMESPACE = 'xalantis/v1';

	public const REST_ROUTE = '/webhooks';

	private const REPLAY_TOLERANCE_SECONDS = 300;

	private const IDEMPOTENCY_TRANSIENT_PREFIX = 'xalantis_wh_';

	private const IDEMPOTENCY_TTL_SECONDS = 86400;

	/**
	 * Lazy provider or instance of CredentialStore.
	 *
	 * @var CredentialStore|Closure
	 */
	private $credential_store;

	/**
	 * Connection probe.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Diagnostic sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $sync_logger;

	/**
	 * Builds the webhook controller.
	 *
	 * @param CredentialStore|Closure $credential_store Secret store or lazy provider.
	 * @param ConnectionProbe         $connection_probe Connection probe.
	 * @param SyncLogger              $sync_logger      Sync logger.
	 */
	public function __construct(
		$credential_store,
		ConnectionProbe $connection_probe,
		SyncLogger $sync_logger
	) {
		$this->credential_store = $credential_store;
		$this->connection_probe = $connection_probe;
		$this->sync_logger      = $sync_logger;
	}

	/**
	 * Registers the REST route on rest_api_init.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Registers POST /wp-json/xalantis/v1/webhooks.
	 */
	public function register_rest_routes(): void {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Verifies HMAC signature, guards against replay/duplicates, purges caches and dispatches hook.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 */
	public function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$store  = $this->credential_store instanceof Closure ? ( $this->credential_store )() : $this->credential_store;
		$secret = $store instanceof CredentialStore ? $store->webhook_secret() : null;

		if ( null === $secret ) {
			return new WP_REST_Response(
				array(
					'received' => false,
					'error'    => 'webhook_not_configured',
				),
				404
			);
		}

		$raw_body = (string) $request->get_body();
		$sig_v2   = (string) $request->get_header( 'x_webhook_signature_v2' );
		$sig_v1   = (string) $request->get_header( 'x_webhook_signature' );

		if ( ! $this->verify_signature( $raw_body, $secret, $sig_v2, $sig_v1 ) ) {
			$this->sync_logger->record( 'inbound_webhook', 'wp-json/xalantis/v1/webhooks', SyncLogger::OUTCOME_FAILED, 401, 'INVALID_SIGNATURE' );
			return new WP_REST_Response(
				array(
					'received' => false,
					'error'    => 'invalid_signature',
				),
				401
			);
		}

		$idempotency_key = trim( (string) $request->get_header( 'x_webhook_idempotency_key' ) );
		if ( '' !== $idempotency_key ) {
			$idem_transient = self::IDEMPOTENCY_TRANSIENT_PREFIX . substr( hash( 'sha256', $idempotency_key ), 0, 28 );
			if ( false !== get_transient( $idem_transient ) ) {
				return new WP_REST_Response(
					array(
						'received' => true,
						'replayed' => true,
					),
					200
				);
			}
			set_transient( $idem_transient, '1', self::IDEMPOTENCY_TTL_SECONDS );
		}

		$decoded    = json_decode( $raw_body, true );
		$payload    = is_array( $decoded ) ? $decoded : array();
		$header_evt = trim( (string) $request->get_header( 'x_webhook_event' ) );
		$event_name = '' !== $header_evt
			? sanitize_text_field( $header_evt )
			: ( isset( $payload['event'] ) && is_string( $payload['event'] ) ? sanitize_text_field( $payload['event'] ) : 'unknown' );

		TransientCacheCleaner::flush_all();

		if ( 0 === strpos( $event_name, 'tenant.' ) || 0 === strpos( $event_name, 'public_hub.' ) ) {
			$this->connection_probe->clear();
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'xalantis_webhook_received', $event_name, $payload );
		}

		$this->sync_logger->record( 'inbound_webhook', $event_name, SyncLogger::OUTCOME_SUCCESS, 200 );

		return new WP_REST_Response(
			array(
				'received' => true,
				'event'    => $event_name,
			),
			200
		);
	}

	/**
	 * Verifies X-Webhook-Signature-V2 (t={ts},v1={hex} with ±300s window) or X-Webhook-Signature (v1).
	 *
	 * @param string   $raw_body      Raw HTTP request body.
	 * @param string   $secret        Shared webhook secret.
	 * @param string   $signature_v2  X-Webhook-Signature-V2 header value.
	 * @param string   $signature_v1  X-Webhook-Signature header value.
	 * @param int|null $now_timestamp Optional Unix timestamp for testing.
	 */
	public function verify_signature(
		string $raw_body,
		string $secret,
		string $signature_v2,
		string $signature_v1,
		?int $now_timestamp = null
	): bool {
		$trimmed_v2 = trim( $signature_v2 );

		if ( '' !== $trimmed_v2 ) {
			if ( 1 !== preg_match( '/\At=(\d+),v1=([0-9a-f]{64})\z/i', $trimmed_v2, $matches ) ) {
				return false;
			}

			$timestamp = (int) $matches[1];
			$given_hex = strtolower( $matches[2] );
			$now       = null !== $now_timestamp ? $now_timestamp : time();

			if ( abs( $now - $timestamp ) > self::REPLAY_TOLERANCE_SECONDS ) {
				return false;
			}

			$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );

			return hash_equals( $expected, $given_hex );
		}

		$trimmed_v1 = trim( $signature_v1 );
		if ( '' === $trimmed_v1 ) {
			return false;
		}

		if ( 0 === stripos( $trimmed_v1, 'sha256=' ) ) {
			$trimmed_v1 = substr( $trimmed_v1, 7 );
		}

		if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/i', $trimmed_v1 ) ) {
			return false;
		}

		$expected_v1 = hash_hmac( 'sha256', $raw_body, $secret );

		return hash_equals( $expected_v1, strtolower( $trimmed_v1 ) );
	}
}
