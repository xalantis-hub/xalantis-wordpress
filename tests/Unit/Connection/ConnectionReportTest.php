<?php

namespace Xalantis\WordPress\Tests\Unit\Connection;

use Xalantis\WordPress\Connection\ConnectionReport;
use Xalantis\WordPress\Tests\TestCase;

final class ConnectionReportTest extends TestCase {

	public function test_it_hydrates_and_round_trips_a_valid_connection_payload(): void {
		$payload = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'Site WordPress',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array( 'crm:collect' ),
				'expires_at' => '2027-01-01T00:00:00+00:00',
			),
			'modules'        => array( 'crm', 'service-desk' ),
			'support_widget' => array(
				'available'      => true,
				'public_slug'    => 'acme',
				'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
				'origin_allowed' => true,
			),
		);

		$report = ConnectionReport::from_api_payload( $payload, 'https://www.acme.example' );

		self::assertNotNull( $report );
		self::assertSame( 'a1b2c3d4-e5f6-4890-abcd-ef1234567890', $report->tenant_uuid() );
		self::assertSame( 'Acme SARL', $report->tenant_name() );
		self::assertSame( 'Site WordPress', $report->api_key_name() );
		self::assertSame( 'sk_live_AbCd...', $report->api_key_prefix() );
		self::assertSame( array( 'crm:collect' ), $report->api_key_scopes() );
		self::assertSame( '2027-01-01T00:00:00+00:00', $report->api_key_expires_at() );
		self::assertSame( array( 'crm', 'service-desk' ), $report->active_modules() );
		self::assertTrue( $report->support_widget_available() );
		self::assertSame( 'acme', $report->support_widget_public_slug() );
		self::assertSame( 'https://xalantis.com/o/acme/support/widget', $report->support_widget_url() );
		self::assertTrue( $report->support_widget_origin_allowed() );
		self::assertSame( 'https://www.acme.example', $report->site_origin() );
		self::assertTrue( $report->is_support_widget_embeddable() );
		self::assertTrue( $report->has_scope( 'crm:collect' ) );
		self::assertFalse( $report->has_scope( 'tickets:write' ) );

		$restored = ConnectionReport::from_array( $report->to_array() );
		self::assertNotNull( $restored );
		self::assertSame( $report->to_array(), $restored->to_array() );
	}

	public function test_widget_is_not_embeddable_when_origin_is_not_allowed(): void {
		$report = ConnectionReport::from_api_payload(
			array(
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
				'modules'        => array( 'service-desk' ),
				'support_widget' => array(
					'available'      => true,
					'public_slug'    => 'acme',
					'widget_url'     => 'https://xalantis.com/o/acme/support/widget',
					'origin_allowed' => false,
				),
			),
			'https://www.autre.example'
		);

		self::assertNotNull( $report );
		self::assertTrue( $report->support_widget_available() );
		self::assertFalse( $report->support_widget_origin_allowed() );
		self::assertFalse( $report->is_support_widget_embeddable() );
	}

	public function test_it_rejects_an_unsafe_widget_url(): void {
		$report = ConnectionReport::from_api_payload(
			array(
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
					'available'      => true,
					'public_slug'    => 'acme',
					'widget_url'     => 'javascript:alert(1)',
					'origin_allowed' => true,
				),
			),
			'https://www.acme.example'
		);

		self::assertNotNull( $report );
		self::assertNull( $report->support_widget_url() );
		self::assertFalse( $report->is_support_widget_embeddable() );
	}

	public function test_it_returns_null_for_incomplete_payloads(): void {
		self::assertNull( ConnectionReport::from_api_payload( null, 'https://www.acme.example' ) );
		self::assertNull( ConnectionReport::from_api_payload( array( 'tenant' => array() ), 'https://www.acme.example' ) );
		self::assertNull( ConnectionReport::from_array( 'not-an-array' ) );
	}

	public function test_finance_sync_readiness_requires_explicit_scopes_and_active_finance_module(): void {
		$base = array(
			'tenant'         => array(
				'uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
				'name' => 'Acme SARL',
			),
			'api_key'        => array(
				'name'       => 'WooCommerce Key',
				'prefix'     => 'sk_live_AbCd...',
				'scopes'     => array( '*', 'finance:*' ),
				'expires_at' => null,
			),
			'modules'        => array( 'finance' ),
			'support_widget' => array(
				'available'      => false,
				'public_slug'    => null,
				'widget_url'     => null,
				'origin_allowed' => null,
			),
		);

		$wildcard_only = ConnectionReport::from_api_payload( $base, 'https://www.acme.example' );
		self::assertNotNull( $wildcard_only );
		self::assertFalse( $wildcard_only->is_finance_sync_ready() );

		$base['api_key']['scopes'] = array( 'finance:invoices:write', 'finance:payments:write' );
		$explicit_ready            = ConnectionReport::from_api_payload( $base, 'https://www.acme.example' );
		self::assertNotNull( $explicit_ready );
		self::assertTrue( $explicit_ready->is_finance_sync_ready() );
	}
}
