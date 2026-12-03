<?php
/**
 * Minimal WordPress REST doubles for isolated PHPUnit tests.
 *
 * @package Xalantis
 */

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {

		private string $method;

		private string $route;

		private string $body = '';

		/**
		 * @var array<string, string>
		 */
		private array $headers = array();

		/**
		 * @var array<string, mixed>
		 */
		private array $params = array();

		public function __construct( string $method = 'GET', string $route = '' ) {
			$this->method = $method;
			$this->route  = $route;
		}

		public function set_body( string $body ): void {
			$this->body = $body;
		}

		public function get_body(): string {
			return $this->body;
		}

		public function set_header( string $key, string $value ): void {
			$normalized                   = strtolower( str_replace( '-', '_', $key ) );
			$this->headers[ $normalized ] = $value;
		}

		public function get_header( string $key ): ?string {
			$normalized = strtolower( str_replace( '-', '_', $key ) );
			return $this->headers[ $normalized ] ?? null;
		}

		public function set_param( string $key, $value ): void {
			$this->params[ $key ] = $value;
		}

		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {

		/**
		 * @var mixed
		 */
		private $data;

		private int $status;

		/**
		 * @param mixed $data   Response body data.
		 * @param int   $status HTTP status code.
		 */
		public function __construct( $data = null, int $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		/**
		 * @return mixed
		 */
		public function get_data() {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}
	}
}
