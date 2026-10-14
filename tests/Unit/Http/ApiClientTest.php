<?php

namespace Xalantis\WordPress\Tests\Unit\Http;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Http\ApiResult;
use Xalantis\WordPress\Tests\TestCase;

final class ApiClientTest extends TestCase {

	private const API_KEY = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz012345';

	/**
	 * Arguments received by the last wp_remote_request() call.
	 *
	 * @var array{url: string, args: array<string, mixed>}|null
	 */
	private ?array $last_request = null;

	protected function setUp(): void {
		parent::setUp();

		$this->last_request = null;

		Functions\when( 'is_wp_error' )->alias(
			static function ( $value ): bool {
				return $value instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( array $response ): int {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( array $response ): string {
				return $response['body'];
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( array $response, string $header_name ): string {
				return $response['headers'][ $header_name ] ?? '';
			}
		);
	}

	public function test_a_post_is_authenticated_idempotent_and_never_follows_redirects(): void {
		$this->respond_with( 202, '{"success":true,"data":{"status":"pending_confirmation"},"message":null}' );

		$result = $this->client()->post( 'marketing/subscription-requests', array( 'email' => 'awa@example.com' ), 'idempotency-key-1' );

		$this->assertTrue( $result->is_successful() );
		$this->assertSame( 'https://xalantis.com/api/v1/marketing/subscription-requests', $this->last_request['url'] );

		$request_args = $this->last_request['args'];
		$this->assertSame( 'POST', $request_args['method'] );
		$this->assertSame( 0, $request_args['redirection'] );
		$this->assertSame( 'Bearer ' . self::API_KEY, $request_args['headers']['Authorization'] );
		$this->assertSame( 'idempotency-key-1', $request_args['headers']['Idempotency-Key'] );
		$this->assertSame( 'application/json', $request_args['headers']['Content-Type'] );
		$this->assertSame( 'application/json', $request_args['headers']['Accept'] );
		$this->assertSame( '{"email":"awa@example.com"}', $request_args['body'] );
		$this->assertSame( 'xalantis-wordpress/test', $request_args['user-agent'] );
	}

	public function test_a_get_encodes_query_parameters_with_rfc3986_and_drops_null_values(): void {
		$this->respond_with( 200, '{"success":true,"data":[],"message":null}' );

		$this->client()->get(
			'/knowledge',
			array(
				'search'   => 'facture réglée',
				'category' => null,
				'featured' => false,
				'page'     => 2,
			)
		);

		$this->assertSame(
			'https://xalantis.com/api/v1/knowledge?search=facture%20r%C3%A9gl%C3%A9e&featured=0&page=2',
			$this->last_request['url']
		);
		$this->assertSame( 'GET', $this->last_request['args']['method'] );
	}

	public function test_a_post_refuses_an_empty_idempotency_key(): void {
		Functions\expect( 'wp_remote_request' )->never();
		$this->expectException( \InvalidArgumentException::class );

		$this->client()->post( 'marketing/subscription-requests', array( 'email' => 'awa@example.com' ), '   ' );
	}

	public function test_a_post_refuses_an_unencodable_json_body(): void {
		Functions\when( 'wp_json_encode' )->justReturn( false );
		Functions\expect( 'wp_remote_request' )->never();
		$this->expectException( \InvalidArgumentException::class );

		$this->client()->post( 'marketing/subscription-requests', array( 'email' => "\xB1\x31" ), 'idempotency-key-1' );
	}

	public function test_it_exposes_the_xalantis_error_code(): void {
		$this->respond_with( 401, '{"success":false,"error":{"code":"API_KEY_INVALID","message":"The API key is invalid."}}' );

		$result = $this->client()->get( 'knowledge' );

		$this->assertSame( 401, $result->status_code() );
		$this->assertSame( 'API_KEY_INVALID', $result->error_code() );
	}

	public function test_it_reads_the_retry_after_header(): void {
		$this->respond_with( 429, '{"success":false,"error":{"code":"RATE_LIMITED"}}', array( 'retry-after' => '12' ) );

		$this->assertSame( 12, $this->client()->get( 'knowledge' )->retry_after_seconds() );
	}

	public function test_a_transport_error_becomes_a_retryable_network_failure(): void {
		Functions\when( 'wp_remote_request' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 28' ) );

		$result = $this->client()->get( 'knowledge' );

		$this->assertSame( ApiResult::NETWORK_ERROR_CODE, $result->error_code() );
		$this->assertTrue( $result->is_retryable() );
	}

	/**
	 * @dataProvider unsafe_paths
	 */
	public function test_it_refuses_unsafe_paths( string $unsafe_path ): void {
		Functions\expect( 'wp_remote_request' )->never();
		$this->expectException( \InvalidArgumentException::class );

		$this->client()->get( $unsafe_path );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function unsafe_paths(): array {
		return array(
			'parent directory'    => array( 'knowledge/../internal/tenants' ),
			'absolute url'        => array( 'https://evil.example.com/steal' ),
			'query injection'     => array( 'knowledge?debug=1' ),
			'trailing line break' => array( "knowledge\n" ),
			'empty'               => array( '' ),
		);
	}

	private function client(): ApiClient {
		return new ApiClient( 'https://xalantis.com', self::API_KEY, 'xalantis-wordpress/test' );
	}

	/**
	 * Makes the next wp_remote_request() call return a canned response.
	 *
	 * @param int                   $status_code HTTP status.
	 * @param string                $body        Raw body.
	 * @param array<string, string> $headers     Lower-cased response headers.
	 */
	private function respond_with( int $status_code, string $body, array $headers = array() ): void {
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ) use ( $status_code, $body, $headers ): array {
				$this->last_request = array(
					'url'  => $url,
					'args' => $args,
				);

				return array(
					'response' => array( 'code' => $status_code ),
					'body'     => $body,
					'headers'  => $headers,
				);
			}
		);
	}
}
