<?php
/**
 * PSR-4 autoloader for the plugin classes.
 *
 * The plugin ships without a vendor directory so that it never conflicts with
 * the Composer dependencies bundled by other plugins.
 *
 * @package Xalantis
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		$namespace_prefix = 'Xalantis\\WordPress\\';

		if ( 0 !== strpos( $class_name, $namespace_prefix ) ) {
			return;
		}

		$relative_class = substr( $class_name, strlen( $namespace_prefix ) );
		$class_file     = __DIR__ . '/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( is_readable( $class_file ) ) {
			require_once $class_file;
		}
	}
);
