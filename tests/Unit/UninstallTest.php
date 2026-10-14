<?php

namespace Xalantis\WordPress\Tests\Unit;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Tests\TestCase;

final class UninstallTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'xalantis/xalantis.php' );
		}
	}

	public function test_uninstall_deletes_the_option_on_a_single_site(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\expect( 'delete_option' )
			->once()
			->with( CredentialStore::OPTION_NAME );

		require dirname( __DIR__, 2 ) . '/uninstall.php';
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

		$deleted_blog_ids = array();
		Functions\when( 'delete_blog_option' )->alias(
			static function ( int $blog_id, string $option_name ) use ( &$deleted_blog_ids ): bool {
				self::assertSame( CredentialStore::OPTION_NAME, $option_name );
				$deleted_blog_ids[] = $blog_id;
				return true;
			}
		);

		require dirname( __DIR__, 2 ) . '/uninstall.php';

		self::assertCount( 102, $deleted_blog_ids );
		self::assertSame( 1, $deleted_blog_ids[0] );
		self::assertSame( 102, $deleted_blog_ids[101] );
	}
}
