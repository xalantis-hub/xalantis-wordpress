<?php
/**
 * Constants and optional third-party plugin function signatures for static analysis.
 *
 * ABSPATH is already provided by the WordPress PHPStan extension.
 *
 * @package Xalantis
 */

define( 'XALANTIS_PLUGIN_VERSION', '0.0.0' );
define( 'XALANTIS_PLUGIN_FILE', __FILE__ );
define( 'WP_UNINSTALL_PLUGIN', 'xalantis/xalantis.php' );
define( 'WPINC', 'wp-includes' );

if ( ! function_exists( 'wc_get_order' ) ) {
	/**
	 * WooCommerce optional stub.
	 *
	 * @param int $order_id Order ID.
	 * @return object|false
	 */
	function wc_get_order( int $order_id ) {
		unset( $order_id );
		return false;
	}
}

if ( ! function_exists( 'wc_get_customer_order_count' ) ) {
	/**
	 * WooCommerce optional stub.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	function wc_get_customer_order_count( int $user_id ): int {
		unset( $user_id );
		return 0;
	}
}

if ( ! function_exists( 'wc_get_customer_total_spent' ) ) {
	/**
	 * WooCommerce optional stub.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	function wc_get_customer_total_spent( int $user_id ): string {
		unset( $user_id );
		return '0';
	}
}

if ( ! function_exists( 'WC' ) ) {
	/**
	 * WooCommerce optional stub.
	 *
	 * @return object|null
	 */
	function WC() {
		return null;
	}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * WP-CLI optional stub.
	 */
	class WP_CLI {
		/**
		 * Registers a WP-CLI command.
		 *
		 * @param string          $name     Command name.
		 * @param callable|string $callable Handler class or callable.
		 */
		public static function add_command( string $name, $callable ): bool {
			unset( $name, $callable );
			return true;
		}

		/**
		 * Prints a success message.
		 *
		 * @param string $message Message text.
		 */
		public static function success( string $message ): void {
			unset( $message );
		}

		/**
		 * Prints a line.
		 *
		 * @param string $message Message text.
		 */
		public static function line( string $message = '' ): void {
			unset( $message );
		}

		/**
		 * Prints an error and exits.
		 *
		 * @param string $message Error text.
		 */
		public static function error( string $message ): void {
			unset( $message );
		}
	}
}
