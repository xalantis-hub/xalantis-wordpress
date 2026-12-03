<?php

namespace Xalantis\WordPress\Tests\Unit\Webhooks;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WP_REST_Request;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Tests\TestCase;
use Xalantis\WordPress\Webhooks\InboundWebhookController;

final class InboundWebhookControllerTest extends TestCase {

	private const WEBHOOK_SECRET = 'whsec_test_secret_value_1234567890';

	/**
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options    = array();
		$this->transients = array();

		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $v ): string {
				return trim( strip_tags( $v ) );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $v ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ) ?? '';
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $k, $d = false ) {
				return $this->options[ $k ] ?? $d;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $k, $v ): bool {
				$this->options[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $k ): bool {
				unset( $this->options[ $k ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( string $k ) {
				return $this->transients[ $k ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $k, $v ): bool {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
	}

	public function test_verify_signature_accepts_valid_v2_and_rejects_expired_replay(): void {
		$controller = $this->make_controller( self::WEBHOOK_SECRET );
		$body       = '{"event":"knowledge.article.published"}';
		$now        = 1700000000;

		$valid_hex = hash_hmac( 'sha256', $now . '.' . $body, self::WEBHOOK_SECRET );
		$valid_v2  = 't=' . $now . ',v1=' . $valid_hex;

		self::assertTrue( $controller->verify_signature( $body, self::WEBHOOK_SECRET, $valid_v2, '', $now ) );
		self::assertFalse( $controller->verify_signature( $body, self::WEBHOOK_SECRET, $valid_v2, '', $now + 301 ) );
		self::assertFalse( $controller->verify_signature( $body . 'x', self::WEBHOOK_SECRET, $valid_v2, '', $now ) );
	}

	public function test_verify_signature_accepts_legacy_v1_hmac(): void {
		$controller = $this->make_controller( self::WEBHOOK_SECRET );
		$body       = '{"event":"status.incident.updated"}';
		$sig_v1     = hash_hmac( 'sha256', $body, self::WEBHOOK_SECRET );

		self::assertTrue( $controller->verify_signature( $body, self::WEBHOOK_SECRET, '', $sig_v1 ) );
		self::assertTrue( $controller->verify_signature( $body, self::WEBHOOK_SECRET, '', 'sha256=' . $sig_v1 ) );
		self::assertFalse( $controller->verify_signature( $body, self::WEBHOOK_SECRET, '', str_repeat( '0', 64 ) ) );
	}

	public function test_handle_webhook_returns_404_when_secret_is_not_configured(): void {
		$controller = $this->make_controller( null );
		$request    = new WP_REST_Request( 'POST', '/xalantis/v1/webhooks' );

		$response = $controller->handle_webhook( $request );

		self::assertSame( 404, $response->get_status() );
	}

	public function test_handle_webhook_accepts_signed_payload_deduplicates_and_dispatches_action(): void {
		$controller = $this->make_controller( self::WEBHOOK_SECRET );
		$body       = '{"event":"public_hub.updated","slug":"acme"}';
		$ts         = time();
		$sig_v2     = 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, self::WEBHOOK_SECRET );

		$this->options[ ConnectionProbe::OPTION_NAME ] = array( 'site_origin' => 'https://example.com' );

		Actions\expectDone( 'xalantis_webhook_received' )
			->once()
			->with( 'public_hub.updated', array( 'event' => 'public_hub.updated', 'slug' => 'acme' ) );

		$request = new WP_REST_Request( 'POST', '/xalantis/v1/webhooks' );
		$request->set_body( $body );
		$request->set_header( 'x_webhook_signature_v2', $sig_v2 );
		$request->set_header( 'x_webhook_event', 'public_hub.updated' );
		$request->set_header( 'x_webhook_idempotency_key', 'evt-uuid-123' );

		$first = $controller->handle_webhook( $request );

		self::assertSame( 200, $first->get_status() );
		self::assertSame( array( 'received' => true, 'event' => 'public_hub.updated' ), $first->get_data() );
		self::assertArrayNotHasKey( ConnectionProbe::OPTION_NAME, $this->options );

		$duplicate = $controller->handle_webhook( $request );
		self::assertSame( 200, $duplicate->get_status() );
		self::assertSame( array( 'received' => true, 'replayed' => true ), $duplicate->get_data() );
	}

	private function make_controller( ?string $webhook_secret ): InboundWebhookController {
		$store = new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), null, null, $webhook_secret );
		return new InboundWebhookController(
			$store,
			new ConnectionProbe( 'https://example.com/' ),
			new SyncLogger()
		);
	}
}
