<?php

namespace Xalantis\WordPress\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use ReflectionProperty;
use Xalantis\WordPress\Plugin;
use Xalantis\WordPress\Tests\TestCase;

final class PluginTest extends TestCase {

	protected function tearDown(): void {
		$instance = new ReflectionProperty( Plugin::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		parent::tearDown();
	}

	public function test_boot_defers_wiring_until_pluggable_functions_exist(): void {
		Functions\expect( 'wp_salt' )->never();
		Functions\expect( 'is_admin' )->never();
		Actions\expectAdded( 'plugins_loaded' )->once();

		Plugin::boot( '/plugins/xalantis/xalantis.php' );

		self::assertInstanceOf( Plugin::class, Plugin::instance() );
	}

	public function test_boot_is_idempotent(): void {
		Actions\expectAdded( 'plugins_loaded' )->once();

		Plugin::boot( '/plugins/xalantis/xalantis.php' );
		$first_instance = Plugin::instance();
		Plugin::boot( '/plugins/xalantis/xalantis.php' );

		self::assertSame( $first_instance, Plugin::instance() );
	}

	public function test_register_hooks_skips_admin_screens_on_the_front_end(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\expect( 'wp_salt' )->never();
		Actions\expectAdded( 'admin_menu' )->never();

		Plugin::boot( '/plugins/xalantis/xalantis.php' );
		Plugin::instance()->register_hooks();

		self::assertNotNull( Plugin::instance() );
	}
}
