<?php

namespace Xalantis\WordPress\Tests\Unit\Frontend;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Closure;
use RuntimeException;
use Xalantis\WordPress\Frontend\NewsletterForm;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Tests\TestCase;

final class NewsletterFormTest extends TestCase {

	private const API_KEY = 'sk_' . 'live_AbCdEfGhIjKlMnOpQrStUvWxYz012345';

	/**
	 * Last URL passed to wp_safe_redirect().
	 *
	 * @var string|null
	 */
	private ?string $redirected_to = null;

	/**
	 * Last request sent through wp_remote_request().
	 *
	 * @var array{url: string, args: array<string, mixed>}|null
	 */
	private ?array $last_request = null;

	protected function setUp(): void {
		parent::setUp();

		$this->redirected_to = null;
		$this->last_request  = null;
		$_POST               = array();
		$_GET                = array();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		NewsletterForm::reset_instance_counter();

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'rest_url' )->alias(
			static function ( string $path = '' ): string {
				return 'https://www.acme.example/wp-json/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( string $value ): string {
				return trim( strip_tags( $value ) );
			}
		);
		Functions\when( 'sanitize_email' )->alias(
			static function ( string $email ): string {
				return trim( $email );
			}
		);
		Functions\when( 'is_email' )->alias(
			static function ( string $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( string $path = '' ): string {
				return 'https://www.acme.example/wp-admin/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'home_url' )->alias(
			static function ( string $path = '/' ): string {
				return 'https://www.acme.example/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'wp_get_referer' )->justReturn( 'https://www.acme.example/newsletter/' );
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'wp_salt' )->justReturn( str_repeat( 's', 64 ) );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( string $action, string $name ): string {
				echo '<input type="hidden" name="' . htmlspecialchars( $name, ENT_QUOTES ) . '" value="valid-nonce" />';
				return '';
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( string $key, string $value, string $url ): string {
				return $url . '?' . rawurlencode( $key ) . '=' . rawurlencode( $value );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( string $location ): void {
				$this->redirected_to = $location;
				throw new RuntimeException( 'redirected' );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();

		parent::tearDown();
	}

	public function test_register_wires_shortcode_block_and_admin_post_actions(): void {
		$form = $this->make_form( $this->make_client() );

		Functions\expect( 'add_shortcode' )
			->once()
			->with( NewsletterForm::SHORTCODE_TAG, array( $form, 'render' ) );
		Actions\expectAdded( 'init' )->once()->with( array( $form, 'register_block' ) );
		Actions\expectAdded( 'rest_api_init' )->once()->with( array( $form, 'register_rest_routes' ) );
		Actions\expectAdded( 'admin_post_' . NewsletterForm::SUBMIT_ACTION )->once()->with( array( $form, 'handle_submission' ) );
		Actions\expectAdded( 'admin_post_nopriv_' . NewsletterForm::SUBMIT_ACTION )->once()->with( array( $form, 'handle_submission' ) );
		Filters\expectAdded( 'removable_query_args' )->once()->with( array( $form, 'add_removable_query_arg' ) );

		$form->register();
	}

	public function test_render_returns_empty_string_when_disconnected(): void {
		$form = $this->make_form( null );

		self::assertSame( '', $form->render() );
	}

	public function test_render_outputs_form_and_feedback_when_connected(): void {
		$_GET['xalantis_newsletter'] = 'pending_confirmation';

		$form = $this->make_form( $this->make_client() );
		$html = $form->render(
			array(
				'button_label' => 'Je m’inscris',
				'topic_uuid'   => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
			)
		);

		self::assertStringContainsString( 'If this address can be subscribed, a confirmation email is on its way.', $html );
		self::assertStringContainsString( 'name="xalantis_topic_uuid" value="a1b2c3d4-e5f6-4890-abcd-ef1234567890"', $html );
		self::assertStringContainsString( 'Je m’inscris', $html );
	}

	public function test_submission_silently_succeeds_when_honeypot_is_filled(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\expect( 'wp_remote_request' )->never();

		$_POST['xalantis_newsletter_nonce'] = 'valid-nonce';
		$_POST['xalantis_website']          = 'https://spam.example';
		$_POST['xalantis_email']            = 'bot@example.com';
		$_POST['xalantis_consent']          = '1';

		try {
			$this->make_form( $this->make_client() )->handle_submission();
			self::fail( 'Expected redirect.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'redirected', $exception->getMessage() );
		}

		self::assertSame(
			'https://www.acme.example/newsletter/?xalantis_newsletter=pending_confirmation',
			$this->redirected_to
		);
	}

	public function test_submission_posts_normalized_opt_in_request_to_xalantis(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->last_request = array(
					'url'  => $url,
					'args' => $args,
				);

				return array(
					'response' => array( 'code' => 202 ),
					'body'     => '{"success":true,"data":{"status":"pending_confirmation"},"message":null}',
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 202 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"success":true,"data":{"status":"pending_confirmation"},"message":null}' );

		$_POST['xalantis_newsletter_nonce'] = 'valid-nonce';
		$_POST['xalantis_email']            = 'Awa@Example.com';
		$_POST['xalantis_consent']          = '1';
		$_POST['xalantis_topic_uuid']       = 'a1b2c3d4-e5f6-4890-abcd-ef1234567890';

		try {
			$this->make_form( $this->make_client() )->handle_submission();
			self::fail( 'Expected redirect.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'redirected', $exception->getMessage() );
		}

		self::assertSame(
			'https://www.acme.example/newsletter/?xalantis_newsletter=pending_confirmation',
			$this->redirected_to
		);
		self::assertNotNull( $this->last_request );
		self::assertSame( 'https://xalantis.com/api/v1/marketing/subscription-requests', $this->last_request['url'] );
		self::assertNotEmpty( $this->last_request['args']['headers']['Idempotency-Key'] );

		$decoded_body = json_decode( $this->last_request['args']['body'], true );
		self::assertSame( 'awa@example.com', $decoded_body['email'] );
		self::assertSame( 'wordpress', $decoded_body['source'] );
		self::assertSame( 'fr_FR', $decoded_body['locale'] );
		self::assertSame( 'a1b2c3d4-e5f6-4890-abcd-ef1234567890', $decoded_body['topic_uuid'] );
		self::assertTrue( $decoded_body['consent']['accepted'] );
		self::assertSame( 'https://www.acme.example/newsletter/', $decoded_body['consent']['source_url'] );
	}

	public function test_submission_anchors_relative_wp_http_referer_to_absolute_home_url(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wp_get_referer' )->justReturn( '/page-audit-xalantis/' );
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->last_request = array(
					'url'  => $url,
					'args' => $args,
				);

				return array(
					'response' => array( 'code' => 202 ),
					'body'     => '{"success":true,"data":{"status":"pending_confirmation"},"message":null}',
					'headers'  => array(),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 202 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"success":true,"data":{"status":"pending_confirmation"},"message":null}' );

		$_POST['xalantis_newsletter_nonce'] = 'valid-nonce';
		$_POST['xalantis_email']            = 'awa@example.com';
		$_POST['xalantis_consent']          = '1';

		try {
			$this->make_form( $this->make_client() )->handle_submission();
			self::fail( 'Expected redirect.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'redirected', $exception->getMessage() );
		}

		$decoded_body = json_decode( $this->last_request['args']['body'], true );
		self::assertSame( 'https://www.acme.example/page-audit-xalantis/', $decoded_body['consent']['source_url'] );
	}

	public function test_multiple_forms_on_same_page_generate_unique_html_ids(): void {
		$form   = $this->make_form( $this->make_client() );
		$first  = $form->render();
		$second = $form->render();

		self::assertStringContainsString( 'id="xalantis-newsletter-email"', $first );
		self::assertStringContainsString( 'id="xalantis-newsletter-email-2"', $second );
	}

	private function make_client(): ApiClient {
		return new ApiClient( 'https://xalantis.com', self::API_KEY, 'xalantis-wordpress/test' );
	}

	private function make_form( ?ApiClient $client ): NewsletterForm {
		return new NewsletterForm(
			Closure::fromCallable(
				static function () use ( $client ): ?ApiClient {
					return $client;
				}
			)
		);
	}
}
