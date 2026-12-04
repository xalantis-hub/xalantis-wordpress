<?php

namespace Xalantis\WordPress\Tests\Unit;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Integrations\WooCommerceFinanceSyncService;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class UninstallTest extends TestCase {

	private const EXPECTED_OPTIONS = array(
		CredentialStore::OPTION_NAME,
		CredentialStore::LIVECHAT_HMAC_OPTION_NAME,
		CredentialStore::WEBHOOK_SECRET_OPTION_NAME,
		ConnectionProbe::OPTION_NAME,
		SiteSettings::OPTION_NAME,
		RetryQueue::OPTION_NAME,
		SyncLogger::OPTION_NAME,
	);

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'xalantis/xalantis.php' );
		}
	}

	public function test_uninstall_deletes_all_options_and_cron_hooks_on_a_single_site(): void {
		Functions\when( 'is_multisite' )->justReturn( false );

		$deleted = array();
		Functions\when( 'delete_option' )->alias(
			static function ( string $option_name ) use ( &$deleted ): bool {
				$deleted[] = $option_name;
				return true;
			}
		);

		$cleared_hooks = array();
		Functions\when( 'wp_unschedule_hook' )->alias(
			static function ( string $hook ) use ( &$cleared_hooks ): int {
				$cleared_hooks[] = $hook;
				return 1;
			}
		);

		require dirname( __DIR__, 2 ) . '/uninstall.php';

		self::assertSame( self::EXPECTED_OPTIONS, $deleted );
		self::assertSame(
			array(
				ConnectionProbe::CRON_HOOK,
				RetryQueue::CRON_HOOK,
				WooCommerceFinanceSyncService::RETRY_ORDER_CRON_HOOK,
			),
			$cleared_hooks
		);
	}

	public function test_uninstall_paginates_and_deletes_blog_options_on_multisite(): void {
		Functions\when( 'is_multisite' )->justReturn( true );

		$first_batch  = range( 1, 100 );
		$second_batch = array( 101, 102 );

		Functions\expect( 'get_sites' )
			->once()
			->with(
				array(
					'fields'        => 'ids',
					'number'        => 100,
					'offset'        => 0,
					'no_found_rows' => true,
				)
			)
			->andReturn( $first_batch );

		Functions\expect( 'get_sites' )
			->once()
			->with(
				array(
					'fields'        => 'ids',
					'number'        => 100,
					'offset'        => 100,
					'no_found_rows' => true,
				)
			)
			->andReturn( $second_batch );

		$deleted_calls = array();
		Functions\when( 'delete_blog_option' )->alias(
			static function ( int $blog_id, string $option_name ) use ( &$deleted_calls ): bool {
				$deleted_calls[] = array( $blog_id, $option_name );
				return true;
			}
		);

		require dirname( __DIR__, 2 ) . '/uninstall.php';

		self::assertCount( 102 * count( self::EXPECTED_OPTIONS ), $deleted_calls );
		self::assertSame( array( 1, CredentialStore::OPTION_NAME ), $deleted_calls[0] );
		self::assertSame( array( 102, SyncLogger::OPTION_NAME ), $deleted_calls[ count( $deleted_calls ) - 1 ] );
	}
}
