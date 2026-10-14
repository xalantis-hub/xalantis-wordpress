<?php

namespace Xalantis\WordPress\Tests\Unit\Http;

use Xalantis\WordPress\Http\ApiResult;
use Xalantis\WordPress\Tests\TestCase;

final class ApiResultTest extends TestCase {

	public function test_it_maps_a_successful_envelope(): void {
		$result = ApiResult::from_http_response( 202, array( 'success' => true, 'data' => array( 'status' => 'pending_confirmation' ), 'message' => null ), null );

		$this->assertTrue( $result->is_successful() );
		$this->assertFalse( $result->is_retryable() );
		$this->assertSame( array( 'status' => 'pending_confirmation' ), $result->data() );
		$this->assertNull( $result->error_code() );
		$this->assertNull( $result->error_details() );
	}

	public function test_it_maps_a_204_no_content_response_as_successful(): void {
		$result = ApiResult::from_http_response( 204, null, null );

		$this->assertTrue( $result->is_successful() );
		$this->assertFalse( $result->is_retryable() );
		$this->assertSame( 204, $result->status_code() );
		$this->assertNull( $result->data() );
		$this->assertNull( $result->error_code() );
	}

	public function test_it_maps_an_error_envelope_with_details(): void {
		$result = ApiResult::from_http_response(
			422,
			array(
				'success' => false,
				'error'   => array(
					'code'    => 'VALIDATION_ERROR',
					'message' => 'The given data was invalid.',
					'details' => array(
						'email' => array( 'The email field must be a valid email address.' ),
					),
				),
			),
			null
		);

		$this->assertFalse( $result->is_successful() );
		$this->assertFalse( $result->is_retryable() );
		$this->assertSame( 422, $result->status_code() );
		$this->assertSame( 'VALIDATION_ERROR', $result->error_code() );
		$this->assertSame( 'The given data was invalid.', $result->error_message() );
		$this->assertSame(
			array( 'email' => array( 'The email field must be a valid email address.' ) ),
			$result->error_details()
		);
	}

	public function test_it_flags_an_unexpected_redirect_without_retrying(): void {
		$result = ApiResult::from_http_response( 301, null, null );

		$this->assertFalse( $result->is_successful() );
		$this->assertFalse( $result->is_retryable() );
		$this->assertSame( 301, $result->status_code() );
		$this->assertSame( ApiResult::UNEXPECTED_REDIRECT_CODE, $result->error_code() );
		$this->assertNotNull( $result->error_message() );
	}

	public function test_a_success_flag_with_an_error_status_is_not_a_success(): void {
		$result = ApiResult::from_http_response( 500, array( 'success' => true ), null );

		$this->assertFalse( $result->is_successful() );
		$this->assertTrue( $result->is_retryable() );
	}

	/**
	 * @dataProvider invalid_bodies
	 *
	 * @param mixed $invalid_body Decoded body that does not follow the envelope.
	 */
	public function test_it_flags_responses_outside_the_envelope( $invalid_body ): void {
		$result = ApiResult::from_http_response( 200, $invalid_body, null );

		$this->assertFalse( $result->is_successful() );
		$this->assertSame( ApiResult::INVALID_RESPONSE_CODE, $result->error_code() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public function invalid_bodies(): array {
		return array(
			'html error page'      => array( null ),
			'bare list'            => array( array( 1, 2 ) ),
			'no success flag'      => array( array( 'data' => array() ) ),
			'non-bool success flag' => array( array( 'success' => 'true', 'data' => array() ) ),
		);
	}

	public function test_a_rate_limit_is_retryable_and_keeps_its_delay(): void {
		$result = ApiResult::from_http_response( 429, array( 'success' => false, 'error' => array( 'code' => 'RATE_LIMITED' ) ), 30 );

		$this->assertTrue( $result->is_retryable() );
		$this->assertSame( 30, $result->retry_after_seconds() );
	}

	public function test_a_network_failure_is_retryable(): void {
		$result = ApiResult::network_failure( 'cURL error 28: Operation timed out' );

		$this->assertSame( 0, $result->status_code() );
		$this->assertSame( ApiResult::NETWORK_ERROR_CODE, $result->error_code() );
		$this->assertTrue( $result->is_retryable() );
	}
}
