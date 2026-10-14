<?php

namespace Xalantis\WordPress\Tests\Unit\Settings;

use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Tests\TestCase;

final class ApiBaseUrlResolverTest extends TestCase {

	public function test_it_uses_production_when_no_url_is_configured(): void {
		$this->assertSame( 'https://xalantis.com', ApiBaseUrlResolver::resolve( null ) );
	}

	public function test_it_accepts_an_https_url_and_drops_the_trailing_slash(): void {
		$this->assertSame( 'https://staging.xalantis.com', ApiBaseUrlResolver::resolve( 'https://staging.xalantis.com/' ) );
	}

	/**
	 * @dataProvider local_development_urls
	 */
	public function test_it_accepts_plain_http_for_local_development( string $local_url ): void {
		$this->assertSame( $local_url, ApiBaseUrlResolver::resolve( $local_url ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function local_development_urls(): array {
		return array(
			'herd site'      => array( 'http://xalantis-application.test' ),
			'localhost port' => array( 'http://localhost:8000' ),
			'loopback ip'    => array( 'http://127.0.0.1:8000' ),
		);
	}

	/**
	 * @dataProvider unsafe_urls
	 *
	 * @param mixed $unsafe_url Rejected configuration value.
	 */
	public function test_it_falls_back_to_production_for_unsafe_urls( $unsafe_url ): void {
		$this->assertSame( 'https://xalantis.com', ApiBaseUrlResolver::resolve( $unsafe_url ) );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public function unsafe_urls(): array {
		return array(
			'plain http on the internet' => array( 'http://xalantis.com' ),
			'look-alike local suffix'    => array( 'http://evil.test.example.com' ),
			'embedded credentials'       => array( 'https://user:secret@xalantis.com' ),
			'non-root path'              => array( 'https://staging.xalantis.com/api/v1' ),
			'path traversal'             => array( 'https://staging.xalantis.com/../evil' ),
			'query string'               => array( 'https://xalantis.com?redirect=evil' ),
			'fragment'                   => array( 'https://xalantis.com#section' ),
			'other scheme'               => array( 'ftp://xalantis.com' ),
			'not a url'                  => array( 'xalantis' ),
			'not a string'               => array( true ),
		);
	}
}
