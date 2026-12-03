<?php

namespace Xalantis\WordPress\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use ReflectionProperty;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Plugin;
use Xalantis\WordPress\Settings\CredentialStore;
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
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'plugin_basename' )->justReturn( 'xalantis/xalantis.php' );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\expect( 'wp_salt' )->never();
		Functions\expect( 'add_shortcode' )->times( 10 );
		Actions\expectAdded( 'admin_menu' )->never();

		Plugin::boot( '/plugins/xalantis/xalantis.php' );
		Plugin::instance()->register_hooks();

		self::assertNotNull( Plugin::instance() );
	}

	public function test_register_hooks_registers_settings_page_in_admin(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_salt' )->justReturn( str_repeat( 's', 32 ) );
		Functions\when( 'plugin_basename' )->justReturn( 'xalantis/xalantis.php' );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'plugins_url' )->justReturn( 'https://example.com/wp-content/plugins/xalantis/assets/images/xalantis-logo.svg' );
		Functions\expect( 'add_shortcode' )->times( 10 );

		Actions\expectAdded( 'admin_menu' )->once();
		Actions\expectAdded( 'admin_post_xalantis_save_api_key' )->once();
		Actions\expectAdded( 'admin_post_xalantis_delete_api_key' )->once();
		Actions\expectAdded( 'admin_post_xalantis_test_connection' )->once();
		Filters\expectAdded( 'plugin_action_links_xalantis/xalantis.php' )->once();
		Filters\expectAdded( 'removable_query_args' )->times( 3 );

		Plugin::boot( '/plugins/xalantis/xalantis.php' );
		Plugin::instance()->register_hooks();
	}

	public function test_api_client_returns_null_when_disconnected_and_client_when_connected(): void {
		Functions\when( 'wp_salt' )->justReturn( str_repeat( 's', 32 ) );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );

		$options = array();
		Functions\when( 'get_option' )->alias(
			static function ( string $name ) use ( &$options ) {
				return $options[ $name ] ?? false;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $name, $value ) use ( &$options ): bool {
				$options[ $name ] = $value;
				return true;
			}
		);

		Plugin::boot( '/plugins/xalantis/xalantis.php' );
		$plugin = Plugin::instance();

		self::assertNotNull( $plugin );
		self::assertNull( $plugin->api_client() );

		$plugin->credential_store()->save_api_key( 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz0123Ab12' );

		self::assertInstanceOf( ApiClient::class, $plugin->api_client() );
		self::assertSame( 'https://xalantis.com', $plugin->api_base_url() );
		self::assertSame( CredentialStore::STATUS_STORED, $plugin->credential_store()->status() );
	}
}
