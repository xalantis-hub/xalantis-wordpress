<?php

namespace Xalantis\WordPress\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Security\SecretBox;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Tests\TestCase;

final class CredentialStoreTest extends TestCase {

	private const STORED_API_KEY = 'sk_' . 'live_StoredStoredStoredStored0001';

	private const CONSTANT_API_KEY = 'sk_' . 'live_ConstantConstantConstant0002';

	/**
	 * In-memory copy of the WordPress options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	private SecretBox $secret_box;

	protected function setUp(): void {
		parent::setUp();

		$this->options    = array();
		$this->secret_box = new SecretBox( str_repeat( 'k', 64 ) );

		Functions\when( 'get_option' )->alias(
			function ( string $option_name, $default_value = false ) {
				return array_key_exists( $option_name, $this->options ) ? $this->options[ $option_name ] : $default_value;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $option_name ): bool {
				unset( $this->options[ $option_name ] );

				return true;
			}
		);
	}

	public function test_a_fresh_site_has_no_key(): void {
		$credential_store = new CredentialStore( $this->secret_box, null );

		$this->assertNull( $credential_store->api_key() );
		$this->assertSame( CredentialStore::STATUS_MISSING, $credential_store->status() );
		$this->assertNull( $credential_store->masked_api_key() );
	}

	public function test_it_saves_the_key_encrypted_and_not_autoloaded(): void {
		Functions\expect( 'update_option' )
			->once()
			->with( CredentialStore::OPTION_NAME, \Mockery::type( 'string' ), false )
			->andReturnUsing(
				function ( string $option_name, string $encrypted_value ): bool {
					$this->options[ $option_name ] = $encrypted_value;

					return true;
				}
			);

		$credential_store = new CredentialStore( $this->secret_box, null );
		$credential_store->save_api_key( self::STORED_API_KEY );

		$this->assertStringNotContainsString( self::STORED_API_KEY, $this->options[ CredentialStore::OPTION_NAME ] );
		$this->assertSame( self::STORED_API_KEY, $credential_store->api_key() );
		$this->assertSame( CredentialStore::STATUS_STORED, $credential_store->status() );
		$this->assertSame( 'sk_live_••••0001', $credential_store->masked_api_key() );
	}

	public function test_it_refuses_to_save_a_malformed_key(): void {
		Functions\expect( 'update_option' )->never();
		$this->expectException( \InvalidArgumentException::class );

		( new CredentialStore( $this->secret_box, null ) )->save_api_key( 'not-a-key' );
	}

	public function test_the_wp_config_constant_takes_precedence_over_the_database(): void {
		$this->options[ CredentialStore::OPTION_NAME ] = $this->secret_box->encrypt( self::STORED_API_KEY );

		$credential_store = new CredentialStore( $this->secret_box, self::CONSTANT_API_KEY );

		$this->assertSame( self::CONSTANT_API_KEY, $credential_store->api_key() );
		$this->assertSame( CredentialStore::STATUS_CONSTANT, $credential_store->status() );
		$this->assertTrue( $credential_store->is_defined_by_constant() );
	}

	public function test_a_malformed_constant_is_ignored(): void {
		$this->options[ CredentialStore::OPTION_NAME ] = $this->secret_box->encrypt( self::STORED_API_KEY );

		$credential_store = new CredentialStore( $this->secret_box, 'placeholder' );

		$this->assertFalse( $credential_store->is_defined_by_constant() );
		$this->assertSame( self::STORED_API_KEY, $credential_store->api_key() );
	}

	public function test_a_key_encrypted_with_old_salts_is_reported_as_unreadable(): void {
		$this->options[ CredentialStore::OPTION_NAME ] = ( new SecretBox( str_repeat( 'o', 64 ) ) )->encrypt( self::STORED_API_KEY );

		$credential_store = new CredentialStore( $this->secret_box, null );

		$this->assertNull( $credential_store->api_key() );
		$this->assertSame( CredentialStore::STATUS_UNREADABLE, $credential_store->status() );
	}

	public function test_deleting_the_key_disconnects_the_site(): void {
		$this->options[ CredentialStore::OPTION_NAME ] = $this->secret_box->encrypt( self::STORED_API_KEY );

		$credential_store = new CredentialStore( $this->secret_box, null );
		$credential_store->delete_api_key();

		$this->assertNull( $credential_store->api_key() );
		$this->assertSame( CredentialStore::STATUS_MISSING, $credential_store->status() );
	}
}
