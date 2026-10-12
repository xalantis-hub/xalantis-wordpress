<?php
/**
 * Minimal stand-in for the WordPress WP_Error class.
 *
 * @package Xalantis
 */

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Mirrors the WP_Error methods used by the plugin.
	 */
	class WP_Error {

		/**
		 * Error message.
		 *
		 * @var string
		 */
		private string $message;

		/**
		 * Builds the error.
		 *
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 */
		public function __construct( string $code = '', string $message = '' ) {
			unset( $code );
			$this->message = $message;
		}

		/**
		 * Returns the error message.
		 */
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
