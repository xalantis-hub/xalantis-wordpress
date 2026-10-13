<?php

namespace Xalantis\WordPress\Tests\Unit\Admin;

use Xalantis\WordPress\Admin\MenuIcon;
use Xalantis\WordPress\Tests\TestCase;

final class MenuIconTest extends TestCase {

	public function test_data_uri_embeds_a_square_svg_that_wordpress_can_repaint(): void {
		$prefix   = 'data:image/svg+xml;base64,';
		$data_uri = MenuIcon::data_uri();

		self::assertStringStartsWith( $prefix, $data_uri );

		$svg = base64_decode( substr( $data_uri, strlen( $prefix ) ), true );

		self::assertIsString( $svg );
		self::assertNotFalse( simplexml_load_string( $svg ), 'The icon must be well-formed XML.' );
		self::assertMatchesRegularExpression( '/viewBox="[\d.]+ [\d.]+ (\d+) \1"/', $svg, 'The icon must be square.' );
		self::assertStringNotContainsString( '#155dfc', $svg, 'A brand colour would not follow the admin colour scheme.' );
	}
}
