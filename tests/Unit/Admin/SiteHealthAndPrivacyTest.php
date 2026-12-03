<?php

namespace Xalantis\WordPress\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use Closure;
use Xalantis\WordPress\Admin\SiteHealth;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Privacy\PrivacyIntegration;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class SiteHealthAndPrivacyTest extends TestCase {

	/**
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $v ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ) ?? '';
			}
		);
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/admin.php?page=xalantis' );
		Functions\when( 'wp_next_scheduled' )->justReturn( 1700000000 );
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
	}

	public function test_site_health_reports_critical_when_api_key_is_expired(): void {
		$api_key = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz0123Ab12';
		$store   = new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), $api_key );
		$probe   = new ConnectionProbe( 'https://example.com/' );
		$queue   = new RetryQueue( Closure::fromCallable( static fn() => null ), new SyncLogger() );

		$this->options[ ConnectionProbe::OPTION_NAME ] = array(
			'tenant'         => array( 'uuid' => 't1', 'name' => 'Acme' ),
			'api_key'        => array(
				'name'       => 'Key',
				'prefix'     => 'sk_live_AbCd',
				'scopes'     => array( 'crm:collect' ),
				'expires_at' => '2020-01-01T00:00:00Z',
			),
			'modules'        => array( 'crm' ),
			'support_widget' => array( 'available' => false ),
		);

		$health = new SiteHealth( $store, new SiteSettings(), $probe, $queue, 'https://xalantis.com' );
		$result = $health->run_connection_test();

		self::assertSame( 'critical', $result['status'] );
		self::assertSame( 'Your Xalantis API key has expired', $result['label'] );

		$debug = $health->register_debug_info( array() );
		self::assertArrayHasKey( 'xalantis', $debug );
		self::assertSame( 'constant', $debug['xalantis']['fields']['key_status']['value'] );
	}

	public function test_privacy_integration_exports_and_erases_queued_items_by_email(): void {
		$queue = new RetryQueue( Closure::fromCallable( static fn() => null ), new SyncLogger() );
		$queue->enqueue( 'newsletter', 'api/v1/newsletter/subscriptions', array( 'email' => 'alice@example.com' ), 'idem-alice' );
		$queue->enqueue( 'contact', 'api/v1/crm/contacts', array( 'email' => 'bob@example.com' ), 'idem-bob' );

		$privacy  = new PrivacyIntegration( $queue );
		$exported = $privacy->export_personal_data( 'alice@example.com' );

		self::assertTrue( $exported['done'] );
		self::assertCount( 1, $exported['data'] );

		$erased = $privacy->erase_personal_data( 'alice@example.com' );
		self::assertTrue( $erased['items_removed'] );
		self::assertSame( 1, $queue->pending_count() );
	}
}
