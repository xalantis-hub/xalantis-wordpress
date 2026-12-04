<?php

namespace Xalantis\WordPress\Tests\Unit\Support;

use Brain\Monkey\Functions;
use Xalantis\WordPress\Support\UrlNormalizer;
use Xalantis\WordPress\Tests\TestCase;

final class UrlNormalizerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'home_url' )->alias(
			static function ( string $path = '/' ): string {
				return 'https://www.acme.example/' . ltrim( $path, '/' );
			}
		);
	}

	public function test_it_converts_relative_wp_http_referer_paths_to_absolute_urls(): void {
		self::assertSame(
			'https://www.acme.example/newsletter/',
			UrlNormalizer::absolute_local_url( '/newsletter/', 'https://www.acme.example/' )
		);
	}

	public function test_it_strips_internal_feedback_query_args(): void {
		self::assertSame(
			'https://www.acme.example/contact/?utm_source=linkedin',
			UrlNormalizer::absolute_local_url(
				'https://www.acme.example/contact/?utm_source=linkedin&xalantis_newsletter=invalid_input&xalantis_contact=sent',
				'https://www.acme.example/'
			)
		);
	}

	public function test_it_rejects_external_domains_and_protocol_relative_urls(): void {
		self::assertSame(
			'https://www.acme.example/',
			UrlNormalizer::absolute_local_url( 'https://evil.example/phish', 'https://www.acme.example/' )
		);

		self::assertSame(
			'https://www.acme.example/',
			UrlNormalizer::absolute_local_url( '//evil.example/phish', 'https://www.acme.example/' )
		);

		self::assertSame(
			'https://www.acme.example/',
			UrlNormalizer::absolute_local_url( '', '/invalid-fallback' )
		);
	}
}
