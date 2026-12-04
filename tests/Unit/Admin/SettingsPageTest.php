<?php

namespace Xalantis\WordPress\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Closure;
use RuntimeException;
use Xalantis\WordPress\Admin\AdminTabsRenderer;
use Xalantis\WordPress\Admin\MenuIcon;
use Xalantis\WordPress\Admin\SettingsPage;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Tests\TestCase;

final class SettingsPageTest extends TestCase {

	private const VALID_API_KEY = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz0123Ab12';

	/**
	 * In-memory copy of the WordPress options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Last URL passed to wp_safe_redirect().
	 *
	 * @var string|null
	 */
	private ?string $redirected_to = null;

	protected function setUp(): void {
		parent::setUp();

		$this->options       = array();
		$this->redirected_to = null;
		$_POST               = array();
		$_GET                = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $value ): string {
				return trim( strip_tags( $value ) );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( string $path = '' ): string {
				return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( string $key, string $value, string $url ): string {
				return $url . '&' . rawurlencode( $key ) . '=' . rawurlencode( $value );
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( string $action ): string {
				echo '<input type="hidden" name="_wpnonce" value="nonce-' . htmlspecialchars( $action, ENT_QUOTES ) . '" />';
				return '';
			}
		);
		Functions\when( 'submit_button' )->alias(
			static function ( string $text ): void {
				echo '<button type="submit">' . htmlspecialchars( $text, ENT_QUOTES ) . '</button>';
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $option_name, $default_value = false ) {
				return array_key_exists( $option_name, $this->options ) ? $this->options[ $option_name ] : $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $option_name, $value ): bool {
				$this->options[ $option_name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $option_name ): bool {
				unset( $this->options[ $option_name ] );
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( string $location ): void {
				$this->redirected_to = $location;
				throw new RuntimeException( 'redirected' );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();

		parent::tearDown();
	}

	public function test_register_wires_menu_actions_and_filters(): void {
		$page = $this->make_page();

		Actions\expectAdded( 'admin_menu' )->once()->with( array( $page, 'add_admin_menu' ) );
		Actions\expectAdded( 'admin_post_xalantis_save_api_key' )->once()->with( array( $page, 'handle_save' ) );
		Actions\expectAdded( 'admin_post_xalantis_delete_api_key' )->once()->with( array( $page, 'handle_delete' ) );
		Actions\expectAdded( 'admin_post_xalantis_test_connection' )->once()->with( array( $page, 'handle_test_connection' ) );
		Filters\expectAdded( 'plugin_action_links_xalantis/xalantis.php' )->once()->with( array( $page, 'add_settings_link' ) );
		Filters\expectAdded( 'plugin_row_meta' )->once()->with( array( $page, 'add_plugin_row_meta' ), 10, 2 );
		Filters\expectAdded( 'removable_query_args' )->once()->with( array( $page, 'add_removable_query_arg' ) );

		$page->register();
	}

	public function test_add_admin_menu_registers_top_level_page_with_brand_icon(): void {
		$page = $this->make_page();

		Functions\expect( 'add_menu_page' )
			->once()
			->with(
				'Xalantis',
				'Xalantis',
				'manage_options',
				SettingsPage::PAGE_SLUG,
				array( $page, 'render' ),
				MenuIcon::data_uri()
			);

		$page->add_admin_menu();
	}

	public function test_add_settings_link_prepends_the_settings_url(): void {
		$links = $this->make_page()->add_settings_link( array( '<a href="deactivate">Deactivate</a>' ) );

		$this->assertCount( 3, $links );
		$this->assertSame( '<a href="https://example.com/wp-admin/admin.php?page=xalantis&tab=about">About</a>', $links[0] );
		$this->assertSame( '<a href="https://example.com/wp-admin/admin.php?page=xalantis">Settings</a>', $links[1] );
	}

	public function test_add_plugin_row_meta_appends_official_website_docs_and_contact_links(): void {
		$page      = $this->make_page();
		$unrelated = $page->add_plugin_row_meta( array( 'Version 1.0' ), 'other-plugin/other.php' );
		$this->assertSame( array( 'Version 1.0' ), $unrelated );

		$meta = $page->add_plugin_row_meta( array( 'Version 0.2.0' ), 'xalantis/xalantis.php' );
		$this->assertCount( 4, $meta );
		$this->assertStringContainsString( SettingsPage::WEBSITE_URL, $meta[1] );
		$this->assertStringContainsString( SettingsPage::DOCS_URL, $meta[2] );
		$this->assertStringContainsString( SettingsPage::CONTACT_URL, $meta[3] );
	}

	public function test_add_removable_query_arg_registers_the_notice_parameter(): void {
		$removable = $this->make_page()->add_removable_query_arg( array( 'updated' ) );

		$this->assertSame( array( 'updated', 'xalantis_notice' ), $removable );
	}

	public function test_handle_save_denies_users_without_manage_options_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )
			->once()
			->andReturnUsing(
				static function ( string $message, string $title, array $args ): void {
					throw new RuntimeException( $message . ':' . $args['response'] );
				}
			);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'You are not allowed to manage the Xalantis connection.:403' );

		$this->make_page()->handle_save();
	}

	public function test_handle_save_rejects_a_malformed_key_and_redirects_with_invalid_key_notice(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'xalantis_save_api_key' );

		$_POST['xalantis_api_key'] = 'not-a-valid-key';

		try {
			$this->make_page()->handle_save();
			$this->fail( 'Expected redirect exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'redirected', $exception->getMessage() );
		}

		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=xalantis&xalantis_notice=invalid_key',
			$this->redirected_to
		);
		$this->assertArrayNotHasKey( CredentialStore::OPTION_NAME, $this->options );
	}

	public function test_handle_save_encrypts_a_valid_key_and_redirects_with_saved_notice(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'xalantis_save_api_key' );

		$_POST['xalantis_api_key'] = '  ' . self::VALID_API_KEY . '  ';
		$store                     = $this->make_store();

		try {
			$this->make_page( $store )->handle_save();
			$this->fail( 'Expected redirect exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'redirected', $exception->getMessage() );
		}

		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=xalantis&xalantis_notice=key_saved',
			$this->redirected_to
		);
		$this->assertSame( self::VALID_API_KEY, $store->api_key() );
	}

	public function test_handle_test_connection_probes_xalantis_and_redirects_with_verified_notice(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'xalantis_test_connection' );

		$body = (string) wp_json_encode(
			array(
				'success' => true,
				'data'    => array(
					'tenant'         => array(
						'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
						'name' => 'Acme SARL',
					),
					'api_key'        => array(
						'name'       => 'Site WordPress',
						'prefix'     => 'sk_live_AbCd...',
						'scopes'     => array( 'crm:collect' ),
						'expires_at' => null,
					),
					'modules'        => array( 'crm' ),
					'support_widget' => array(
						'available'      => true,
						'public_slug'    => 'acme',
						'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
						'origin_allowed' => false,
					),
				),
			)
		);
		Functions\when( 'wp_remote_request' )->justReturn(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => $body,
				'headers'  => array(),
			)
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );

		$store = $this->make_store();
		$store->save_api_key( self::VALID_API_KEY );
		$probe = new ConnectionProbe( 'https://example.com/' );
		$page  = new SettingsPage(
			$store,
			'xalantis/xalantis.php',
			'https://example.com/logo.svg',
			'https://xalantis.com',
			$probe,
			Closure::fromCallable(
				static function (): ApiClient {
					return new ApiClient( 'https://xalantis.com', self::VALID_API_KEY, 'xalantis-wordpress/test' );
				}
			)
		);

		try {
			$page->handle_test_connection();
			$this->fail( 'Expected redirect exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'redirected', $exception->getMessage() );
		}

		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=xalantis&xalantis_notice=connection_verified',
			$this->redirected_to
		);
		$this->assertNotNull( $probe->stored_report() );
		$this->assertSame( 'Acme SARL', $probe->stored_report()->tenant_name() );
	}

	public function test_handle_delete_removes_the_saved_key_and_report_and_redirects_with_deleted_notice(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'xalantis_delete_api_key' );

		$store = $this->make_store();
		$store->save_api_key( self::VALID_API_KEY );
		$probe                                         = new ConnectionProbe( 'https://example.com/' );
		$this->options[ ConnectionProbe::OPTION_NAME ] = array( 'site_origin' => 'https://example.com' );

		$page = new SettingsPage(
			$store,
			'xalantis/xalantis.php',
			'https://example.com/logo.svg',
			'https://xalantis.com',
			$probe
		);

		try {
			$page->handle_delete();
			$this->fail( 'Expected redirect exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'redirected', $exception->getMessage() );
		}

		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=xalantis&xalantis_notice=key_deleted',
			$this->redirected_to
		);
		$this->assertNull( $store->api_key() );
		$this->assertArrayNotHasKey( ConnectionProbe::OPTION_NAME, $this->options );
	}

	public function test_render_outputs_nothing_when_user_lacks_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$html = $this->render_page( $this->make_page() );

		$this->assertSame( '', $html );
	}

	public function test_render_shows_save_form_and_hide_delete_form_when_key_is_missing(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$html = $this->render_page( $this->make_page() );

		$this->assertStringContainsString( 'This site is not connected to Xalantis yet.', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_save_api_key"', $html );
		$this->assertStringNotContainsString( 'name="action" value="xalantis_delete_api_key"', $html );
		$this->assertStringNotContainsString( 'XALANTIS_API_BASE_URL', $html );
	}

	public function test_render_shows_masked_key_report_and_forms_when_key_is_stored(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$_GET['xalantis_notice'] = 'key_saved';

		$store = $this->make_store();
		$store->save_api_key( self::VALID_API_KEY );
		$probe                                         = new ConnectionProbe( 'https://example.com/' );
		$this->options[ ConnectionProbe::OPTION_NAME ] = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'Site WordPress',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array( 'crm:collect' ),
				'expires_at' => null,
			),
			'modules'        => array( 'crm', 'service-desk' ),
			'support_widget' => array(
				'available'      => true,
				'public_slug'    => 'acme',
				'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
				'origin_allowed' => false,
			),
			'site_origin'    => 'https://example.com',
		);

		$page = new SettingsPage(
			$store,
			'xalantis/xalantis.php',
			'https://example.com/logo.svg',
			'http://xalantis-application.test',
			$probe
		);
		$html = $this->render_page( $page );

		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'The API key has been saved.', $html );
		$this->assertStringContainsString( 'This site uses the API key sk_live_••••Ab12.', $html );
		$this->assertStringContainsString( 'Acme SARL', $html );
		$this->assertStringContainsString( 'Site WordPress', $html );
		$this->assertStringContainsString( 'crm:collect', $html );
		$this->assertStringContainsString( 'is not in the allowed domains of your Public Hub Support surface yet', $html );
		$this->assertStringContainsString( 'http://xalantis-application.test', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_test_connection"', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_save_api_key"', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_delete_api_key"', $html );
	}

	public function test_render_hides_save_and_delete_forms_when_key_is_defined_by_constant(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$store = new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), self::VALID_API_KEY );
		$html  = $this->render_page( $this->make_page( $store ) );

		$this->assertStringContainsString( 'This site uses the API key defined in wp-config.php (sk_live_••••Ab12).', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_test_connection"', $html );
		$this->assertStringNotContainsString( 'name="action" value="xalantis_save_api_key"', $html );
		$this->assertStringNotContainsString( 'name="action" value="xalantis_delete_api_key"', $html );
	}

	public function test_render_explains_unreadable_key_and_shows_both_forms(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->options[ CredentialStore::OPTION_NAME ] = 'v1:unreadable';
		$html                                          = $this->render_page( $this->make_page() );

		$this->assertStringContainsString( 'The saved API key can no longer be read', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_save_api_key"', $html );
		$this->assertStringContainsString( 'name="action" value="xalantis_delete_api_key"', $html );
	}

	public function test_render_about_tab_displays_xalantis_overview_website_and_contact_links(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$_GET['tab'] = 'about';

		$store    = $this->make_store();
		$settings = new SiteSettings();
		$logger   = new SyncLogger();
		$queue    = new RetryQueue(
			Closure::fromCallable(
				static function (): ?ApiClient {
					return null;
				}
			),
			$logger
		);
		$tabs     = new AdminTabsRenderer( $settings, $store, $queue, $logger );
		$page     = new SettingsPage( $store, 'xalantis/xalantis.php', 'https://example.com/logo.svg', 'https://xalantis.com', null, null, $tabs );
		$html     = $this->render_page( $page );

		$this->assertStringContainsString( 'Xalantis — The All-in-One Operating System for Modern Businesses', $html );
		$this->assertStringContainsString( SettingsPage::WEBSITE_URL, $html );
		$this->assertStringContainsString( SettingsPage::DOCS_URL, $html );
		$this->assertStringContainsString( SettingsPage::CONTACT_URL, $html );
		$this->assertStringContainsString( SettingsPage::HELP_URL, $html );
		$this->assertStringContainsString( SettingsPage::PRICING_URL, $html );
		$this->assertStringContainsString( SettingsPage::DEVELOPERS_URL, $html );
	}

	public function test_render_shows_welcome_banner_when_site_is_not_connected(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$store    = $this->make_store();
		$settings = new SiteSettings();
		$logger   = new SyncLogger();
		$queue    = new RetryQueue(
			Closure::fromCallable(
				static function (): ?ApiClient {
					return null;
				}
			),
			$logger
		);
		$tabs     = new AdminTabsRenderer( $settings, $store, $queue, $logger );
		$page     = new SettingsPage( $store, 'xalantis/xalantis.php', 'https://example.com/logo.svg', 'https://xalantis.com', null, null, $tabs );
		$html     = $this->render_page( $page );

		$this->assertStringContainsString( 'What is Xalantis?', $html );
		$this->assertStringContainsString( SettingsPage::WEBSITE_URL, $html );
		$this->assertStringContainsString( SettingsPage::CONTACT_URL, $html );
	}

	private function make_store(): CredentialStore {
		return new CredentialStore( new SecretBox( str_repeat( 'k', 64 ) ), null );
	}

	private function make_page( ?CredentialStore $store = null, string $api_base_url = 'https://xalantis.com' ): SettingsPage {
		return new SettingsPage(
			$store ?? $this->make_store(),
			'xalantis/xalantis.php',
			'https://example.com/wp-content/plugins/xalantis/assets/images/xalantis-logo.svg',
			$api_base_url
		);
	}

	private function render_page( SettingsPage $page ): string {
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}
}
