<?php

namespace Xalantis\WordPress\Tests\Unit\Connection;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Tests\TestCase;

final class ConnectionProbeTest extends TestCase {

	private const API_KEY = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz012345';

	/**
	 * In-memory copy of the WordPress options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Last URL requested by wp_remote_request().
	 *
	 * @var string|null
	 */
	private ?string $last_url = null;

	protected function setUp(): void {
		parent::setUp();

		$this->options  = array();
		$this->last_url = null;

		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'get_option' )->alias(
			function ( string $name, $default_value = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default_value;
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

	public function test_it_normalizes_the_site_origin_and_stores_the_connection_report(): void {
		$this->respond_with(
			200,
			wp_json_encode(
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
						'modules'        => array( 'crm', 'service-desk' ),
						'support_widget' => array(
							'available'      => true,
							'public_slug'    => 'acme',
							'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
							'origin_allowed' => true,
						),
					),
				)
			)
		);

		$probe  = new ConnectionProbe( 'https://WWW.Acme.Example:8443/blog/' );
		$result = $probe->probe( new ApiClient( 'https://xalantis.com', self::API_KEY, 'xalantis-wordpress/test' ) );

		self::assertTrue( $result->is_successful() );
		self::assertSame(
			'https://xalantis.com/api/v1/connection?origin=https%3A%2F%2Fwww.acme.example%3A8443',
			$this->last_url
		);

		$report = $probe->stored_report();
		self::assertNotNull( $report );
		self::assertSame( 'Acme SARL', $report->tenant_name() );
		self::assertSame( 'https://www.acme.example:8443', $report->site_origin() );
		self::assertTrue( $report->is_support_widget_embeddable() );
	}

	public function test_it_clears_the_stored_report_when_the_key_is_rejected(): void {
		$this->options[ ConnectionProbe::OPTION_NAME ] = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'Site WordPress',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array(),
				'expires_at' => null,
			),
			'modules'        => array(),
			'support_widget' => array(
				'available'      => false,
				'public_slug'    => null,
				'widget_url'     => null,
				'origin_allowed' => null,
			),
			'site_origin'    => 'https://www.acme.example',
		);

		$this->respond_with( 401, '{"success":false,"error":{"code":"API_KEY_INVALID","message":"Invalid key"}}' );

		$probe  = new ConnectionProbe( 'https://www.acme.example/' );
		$result = $probe->probe( new ApiClient( 'https://xalantis.com', self::API_KEY, 'xalantis-wordpress/test' ) );

		self::assertFalse( $result->is_successful() );
		self::assertNull( $probe->stored_report() );
	}

	private function respond_with( int $status_code, string $body ): void {
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url ) use ( $status_code, $body ): array {
				$this->last_url = $url;

				return array(
					'response' => array( 'code' => $status_code ),
					'body'     => $body,
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status_code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
	}
}
