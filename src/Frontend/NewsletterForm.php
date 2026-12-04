<?php
/**
 * Newsletter double opt-in sign-up form, REST endpoint and submission handler.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Closure;
use WP_REST_Request;
use WP_REST_Response;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Support\ClientIpRateLimiter;
use Xalantis\WordPress\Support\LocaleManager;
use Xalantis\WordPress\Support\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the [xalantis_newsletter] form and forwards sign-ups to POST /api/v1/marketing/subscription-requests.
 *
 * Supports both cache-safe REST/AJAX submission (/wp-json/xalantis/v1/newsletter)
 * so full-page caches never fail with expired nonces, and progressive admin-post.php fallback.
 */
final class NewsletterForm {

	public const SHORTCODE_TAG = 'xalantis_newsletter';

	public const BLOCK_NAME = 'xalantis/newsletter';

	public const SUBMIT_ACTION = 'xalantis_newsletter_subscribe';

	public const REST_NAMESPACE = 'xalantis/v1';

	public const REST_ROUTE = '/newsletter';

	private const NONCE_NAME = 'xalantis_newsletter_nonce';

	private const HONEYPOT_FIELD = 'xalantis_website';

	private const STATUS_QUERY_ARG = 'xalantis_newsletter';

	private const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

	private const STATUS_INVALID_INPUT = 'invalid_input';

	private const STATUS_UNAVAILABLE = 'unavailable';

	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

	/**
	 * Monotonic instance counter guaranteeing unique DOM IDs across multiple forms on a page.
	 *
	 * @var int
	 */
	private static int $instance_counter = 0;

	/**
	 * Callback returning an ApiClient for the active API key, or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Optional connection probe used to verify crm:collect scope readiness.
	 *
	 * @var ConnectionProbe|null
	 */
	private ?ConnectionProbe $connection_probe;

	/**
	 * Optional retry queue for transient network/5xx/429 failures.
	 *
	 * @var RetryQueue|null
	 */
	private ?RetryQueue $retry_queue;

	/**
	 * Public endpoint rate limiter.
	 *
	 * @var ClientIpRateLimiter
	 */
	private ClientIpRateLimiter $rate_limiter;

	/**
	 * Builds the newsletter handler.
	 *
	 * @param Closure                  $api_client_provider Returns an ApiClient when the site is connected.
	 * @param ConnectionProbe|null     $connection_probe    Optional probe checking scope readiness.
	 * @param RetryQueue|null          $retry_queue         Optional retry queue for transient errors.
	 * @param ClientIpRateLimiter|null $rate_limiter        Optional IP rate limiter.
	 */
	public function __construct(
		Closure $api_client_provider,
		?ConnectionProbe $connection_probe = null,
		?RetryQueue $retry_queue = null,
		?ClientIpRateLimiter $rate_limiter = null
	) {
		$this->api_client_provider = $api_client_provider;
		$this->connection_probe    = $connection_probe;
		$this->retry_queue         = $retry_queue;
		$this->rate_limiter        = $rate_limiter ?? new ClientIpRateLimiter();
	}

	/**
	 * Resets the DOM instance counter (used by unit tests).
	 */
	public static function reset_instance_counter(): void {
		self::$instance_counter = 0;
	}

	/**
	 * Registers the shortcode, dynamic block, REST endpoint and fallback form submission hooks.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_post_' . self::SUBMIT_ACTION, array( $this, 'handle_submission' ) );
		add_action( 'admin_post_nopriv_' . self::SUBMIT_ACTION, array( $this, 'handle_submission' ) );
		add_filter( 'removable_query_args', array( $this, 'add_removable_query_arg' ) );
	}

	/**
	 * Registers the dynamic block wrapper around the shortcode renderer.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/newsletter';

		if ( file_exists( $block_dir . '/block.json' ) ) {
			register_block_type(
				$block_dir,
				array(
					'render_callback' => array( $this, 'render' ),
				)
			);
			return;
		}

		register_block_type(
			self::BLOCK_NAME,
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Registers the cache-safe public REST endpoint POST /wp-json/xalantis/v1/newsletter.
	 */
	public function register_rest_routes(): void {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_rest_submission' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Strips the single-use newsletter feedback query argument from the browser URL bar.
	 *
	 * @param array<int, string> $removable_query_args Query variable names WordPress removes from the URL.
	 * @return array<int, string>
	 */
	public function add_removable_query_arg( array $removable_query_args ): array {
		$removable_query_args[] = self::STATUS_QUERY_ARG;

		return $removable_query_args;
	}

	/**
	 * Renders the newsletter sign-up form when the site is connected and authorised for newsletter collection.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return '';
		}

		if ( null !== $this->connection_probe ) {
			$report = $this->connection_probe->stored_report();
			if ( null !== $report && ! $report->is_newsletter_ready() ) {
				return '';
			}
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( 'xalantis-frontend' );
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'xalantis-frontend' );
		}

		++self::$instance_counter;
		$suffix = 1 === self::$instance_counter ? '' : '-' . self::$instance_counter;

		$atts          = is_array( $attributes ) ? $attributes : array();
		$consent_text  = isset( $atts['consent_text'] ) && is_string( $atts['consent_text'] ) && '' !== trim( $atts['consent_text'] )
			? substr( trim( sanitize_text_field( $atts['consent_text'] ) ), 0, 500 )
			: $this->default_consent_text();
		$button_label  = isset( $atts['button_label'] ) && is_string( $atts['button_label'] ) && '' !== trim( $atts['button_label'] )
			? trim( $atts['button_label'] )
			: __( 'Subscribe', 'xalantis' );
		$topic_uuid    = isset( $atts['topic_uuid'] ) && is_string( $atts['topic_uuid'] ) && 1 === preg_match( self::UUID_PATTERN, $atts['topic_uuid'] )
			? $atts['topic_uuid']
			: '';
		$audience_uuid = isset( $atts['audience_uuid'] ) && is_string( $atts['audience_uuid'] ) && 1 === preg_match( self::UUID_PATTERN, $atts['audience_uuid'] )
			? $atts['audience_uuid']
			: '';
		$show_name     = ! empty( $atts['show_name'] ) && 'false' !== $atts['show_name'];
		$rest_endpoint = function_exists( 'rest_url' ) ? rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) : '';

		ob_start();
		if ( 1 === self::$instance_counter ) {
			$this->render_feedback();
		}
		?>
		<form
			method="post"
			action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			class="xalantis-form xalantis-newsletter-form"
			<?php if ( '' !== $rest_endpoint ) : ?>
				data-xalantis-rest="<?php echo esc_url( $rest_endpoint ); ?>"
			<?php endif; ?>
		>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SUBMIT_ACTION ); ?>" />
			<?php wp_nonce_field( self::SUBMIT_ACTION, self::NONCE_NAME ); ?>
			<input type="hidden" name="xalantis_consent_text" value="<?php echo esc_attr( $consent_text ); ?>" />
			<?php if ( '' !== $topic_uuid ) : ?>
				<input type="hidden" name="xalantis_topic_uuid" value="<?php echo esc_attr( $topic_uuid ); ?>" />
			<?php endif; ?>
			<?php if ( '' !== $audience_uuid ) : ?>
				<input type="hidden" name="xalantis_audience_uuid" value="<?php echo esc_attr( $audience_uuid ); ?>" />
			<?php endif; ?>
			<?php $active_locale = LocaleManager::current_locale(); ?>
			<?php if ( '' !== $active_locale ) : ?>
				<input type="hidden" name="xalantis_locale" value="<?php echo esc_attr( $active_locale ); ?>" />
			<?php endif; ?>
			<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">
				<label for="<?php echo esc_attr( 'xalantis-newsletter-website' . $suffix ); ?>"><?php esc_html_e( 'Website', 'xalantis' ); ?></label>
				<input type="text" id="<?php echo esc_attr( 'xalantis-newsletter-website' . $suffix ); ?>" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" tabindex="-1" autocomplete="off" />
			</div>
			<?php if ( $show_name ) : ?>
				<div class="xalantis-field-row">
					<p class="xalantis-field">
						<label for="<?php echo esc_attr( 'xalantis-newsletter-first-name' . $suffix ); ?>"><?php esc_html_e( 'First name', 'xalantis' ); ?></label>
						<input type="text" id="<?php echo esc_attr( 'xalantis-newsletter-first-name' . $suffix ); ?>" name="xalantis_first_name" autocomplete="given-name" maxlength="255" />
					</p>
					<p class="xalantis-field">
						<label for="<?php echo esc_attr( 'xalantis-newsletter-last-name' . $suffix ); ?>"><?php esc_html_e( 'Last name', 'xalantis' ); ?></label>
						<input type="text" id="<?php echo esc_attr( 'xalantis-newsletter-last-name' . $suffix ); ?>" name="xalantis_last_name" autocomplete="family-name" maxlength="255" />
					</p>
				</div>
			<?php endif; ?>
			<p class="xalantis-field">
				<label for="<?php echo esc_attr( 'xalantis-newsletter-email' . $suffix ); ?>"><?php esc_html_e( 'Email address', 'xalantis' ); ?></label><br />
				<input type="email" id="<?php echo esc_attr( 'xalantis-newsletter-email' . $suffix ); ?>" name="xalantis_email" required autocomplete="email" />
			</p>
			<p class="xalantis-field xalantis-field-checkbox">
				<label for="<?php echo esc_attr( 'xalantis-newsletter-consent' . $suffix ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( 'xalantis-newsletter-consent' . $suffix ); ?>" name="xalantis_consent" value="1" required />
					<span><?php echo esc_html( $consent_text ); ?></span>
				</label>
			</p>
			<p class="xalantis-actions">
				<button type="submit" class="xalantis-button"><?php echo esc_html( $button_label ); ?></button>
			</p>
			<div class="xalantis-inline-feedback" role="status" aria-live="polite" hidden></div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handles a cache-safe REST/AJAX submission to POST /wp-json/xalantis/v1/newsletter.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public function handle_rest_submission( WP_REST_Request $request ): WP_REST_Response {
		$json_params      = $request->get_json_params();
		$input            = array() !== $json_params ? $json_params : $request->get_body_params();
		$requested_locale = isset( $input['xalantis_locale'] ) && is_string( $input['xalantis_locale'] )
			? $input['xalantis_locale']
			: ( isset( $input['locale'] ) && is_string( $input['locale'] ) ? $input['locale'] : '' );

		return LocaleManager::with_locale(
			$requested_locale,
			function () use ( $input, $request, $requested_locale ): WP_REST_Response {
				if ( ! empty( $input[ self::HONEYPOT_FIELD ] ) ) {
					return new WP_REST_Response(
						array(
							'success' => true,
							'status'  => self::STATUS_PENDING_CONFIRMATION,
							'message' => $this->feedback_message( self::STATUS_PENDING_CONFIRMATION ),
						),
						200
					);
				}

				if ( ! $this->rate_limiter->allow( 'newsletter', 8, 60 ) ) {
					return new WP_REST_Response(
						array(
							'success' => false,
							'status'  => self::STATUS_UNAVAILABLE,
							'message' => $this->feedback_message( self::STATUS_UNAVAILABLE ),
						),
						429
					);
				}

				$source_url = UrlNormalizer::absolute_local_url(
					$input['source_url'] ?? $request->get_header( 'referer' ),
					home_url( '/' )
				);

				$outcome = $this->process_subscription(
					array(
						'email'         => isset( $input['xalantis_email'] ) && is_string( $input['xalantis_email'] ) ? $input['xalantis_email'] : ( isset( $input['email'] ) && is_string( $input['email'] ) ? $input['email'] : '' ),
						'consent'       => isset( $input['xalantis_consent'] ) ? (string) $input['xalantis_consent'] : ( ! empty( $input['consent'] ) ? '1' : '' ),
						'consent_text'  => isset( $input['xalantis_consent_text'] ) && is_string( $input['xalantis_consent_text'] ) ? $input['xalantis_consent_text'] : '',
						'first_name'    => isset( $input['xalantis_first_name'] ) && is_string( $input['xalantis_first_name'] ) ? $input['xalantis_first_name'] : '',
						'last_name'     => isset( $input['xalantis_last_name'] ) && is_string( $input['xalantis_last_name'] ) ? $input['xalantis_last_name'] : '',
						'topic_uuid'    => isset( $input['xalantis_topic_uuid'] ) && is_string( $input['xalantis_topic_uuid'] ) ? $input['xalantis_topic_uuid'] : '',
						'audience_uuid' => isset( $input['xalantis_audience_uuid'] ) && is_string( $input['xalantis_audience_uuid'] ) ? $input['xalantis_audience_uuid'] : '',
						'locale'        => $requested_locale,
						'source_url'    => $source_url,
					)
				);

				$http_code = self::STATUS_PENDING_CONFIRMATION === $outcome
					? 200
					: ( self::STATUS_INVALID_INPUT === $outcome ? 422 : 503 );

				return new WP_REST_Response(
					array(
						'success' => self::STATUS_PENDING_CONFIRMATION === $outcome,
						'status'  => $outcome,
						'message' => $this->feedback_message( $outcome ),
					),
					$http_code
				);
			}
		);
	}

	/**
	 * Handles a progressive-enhancement POST submission to admin-post.php.
	 */
	public function handle_submission(): void {
		if ( '' !== $this->posted_string( self::HONEYPOT_FIELD ) ) {
			$this->redirect_with_status( self::STATUS_PENDING_CONFIRMATION );
			return;
		}

		$nonce = $this->posted_string( self::NONCE_NAME );

		// On cached pages (>24h), WordPress nonces expire for anonymous visitors.
		// Fall back to strict local-origin + IP rate-limit protection instead of dropping valid sign-ups.
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::SUBMIT_ACTION ) ) {
			$http_referer = isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] )
				? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) )
				: '';

			if ( '' === $http_referer || ! $this->is_same_site_url( $http_referer ) || ! $this->rate_limiter->allow( 'newsletter_fallback', 5, 60 ) ) {
				$this->redirect_with_status( self::STATUS_INVALID_INPUT );
				return;
			}
		}

		$outcome = $this->process_subscription(
			array(
				'email'         => $this->posted_string( 'xalantis_email' ),
				'consent'       => $this->posted_string( 'xalantis_consent' ),
				'consent_text'  => $this->posted_string( 'xalantis_consent_text' ),
				'first_name'    => $this->posted_string( 'xalantis_first_name' ),
				'last_name'     => $this->posted_string( 'xalantis_last_name' ),
				'topic_uuid'    => $this->posted_string( 'xalantis_topic_uuid' ),
				'audience_uuid' => $this->posted_string( 'xalantis_audience_uuid' ),
				'locale'        => $this->posted_string( 'xalantis_locale' ),
				'source_url'    => $this->return_url(),
			)
		);

		$this->redirect_with_status( $outcome );
	}

	/**
	 * Validates and forwards a subscription payload to Xalantis.
	 *
	 * @param array<string, string> $data Raw form values.
	 * @return string One of the STATUS_* constants.
	 */
	private function process_subscription( array $data ): string {
		$email   = sanitize_email( trim( $data['email'] ?? '' ) );
		$consent = trim( $data['consent'] ?? '' );

		if ( '' === $email || ! is_email( $email ) || '1' !== $consent ) {
			return self::STATUS_INVALID_INPUT;
		}

		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return self::STATUS_UNAVAILABLE;
		}

		$consent_text = trim( sanitize_text_field( $data['consent_text'] ?? '' ) );
		if ( '' === $consent_text ) {
			$consent_text = $this->default_consent_text();
		}

		$topic_uuid      = trim( sanitize_text_field( $data['topic_uuid'] ?? '' ) );
		$audience_uuid   = trim( sanitize_text_field( $data['audience_uuid'] ?? '' ) );
		$first_name      = substr( trim( sanitize_text_field( $data['first_name'] ?? '' ) ), 0, 255 );
		$last_name       = substr( trim( sanitize_text_field( $data['last_name'] ?? '' ) ), 0, 255 );
		$source_url      = UrlNormalizer::absolute_local_url( $data['source_url'] ?? '', home_url( '/' ) );
		$resolved_locale = LocaleManager::current_locale( $data['locale'] ?? '' );

		$payload = array(
			'email'   => strtolower( $email ),
			'source'  => 'wordpress',
			'locale'  => substr( '' !== $resolved_locale ? $resolved_locale : ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' ), 0, 16 ),
			'consent' => array(
				'accepted'    => true,
				'text'        => substr( $consent_text, 0, 2000 ),
				'occurred_at' => gmdate( 'c' ),
				'source_url'  => $source_url,
			),
		);

		if ( '' !== $first_name ) {
			$payload['first_name'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$payload['last_name'] = $last_name;
		}
		if ( 1 === preg_match( self::UUID_PATTERN, $topic_uuid ) ) {
			$payload['topic_uuid'] = $topic_uuid;
		}
		if ( 1 === preg_match( self::UUID_PATTERN, $audience_uuid ) ) {
			$payload['audience_uuid'] = $audience_uuid;
		}

		$idempotency_key = hash_hmac(
			'sha256',
			strtolower( $email ) . '|' . $topic_uuid . '|' . $audience_uuid . '|' . (string) floor( time() / 600 ),
			wp_salt( 'auth' )
		);

		$result = null !== $this->retry_queue
			? $this->retry_queue->post_with_retry( $api_client, 'newsletter', 'marketing/subscription-requests', $payload, $idempotency_key )
			: $api_client->post( 'marketing/subscription-requests', $payload, $idempotency_key );

		if ( $result->is_successful() || ( null !== $this->retry_queue && $result->is_retryable() ) ) {
			return self::STATUS_PENDING_CONFIRMATION;
		}

		return 422 === $result->status_code() ? self::STATUS_INVALID_INPUT : self::STATUS_UNAVAILABLE;
	}

	/**
	 * Renders feedback above the form after a submission redirect.
	 */
	private function render_feedback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only display of a message chosen from a fixed list; sanitized with sanitize_key() on the next line.
		$raw_status = isset( $_GET[ self::STATUS_QUERY_ARG ] ) && is_string( $_GET[ self::STATUS_QUERY_ARG ] ) ? wp_unslash( $_GET[ self::STATUS_QUERY_ARG ] ) : '';
		$status     = sanitize_key( $raw_status );
		$message    = $this->feedback_message( $status );

		if ( '' === $message ) {
			return;
		}

		printf(
			'<p class="xalantis-newsletter-feedback" role="status">%s</p>',
			esc_html( $message )
		);
	}

	/**
	 * Human-readable feedback message for a status code.
	 *
	 * @param string $status Status code.
	 */
	private function feedback_message( string $status ): string {
		$messages = array(
			self::STATUS_PENDING_CONFIRMATION => __( 'If this address can be subscribed, a confirmation email is on its way.', 'xalantis' ),
			self::STATUS_INVALID_INPUT        => __( 'Please enter a valid email address and accept the consent checkbox.', 'xalantis' ),
			self::STATUS_UNAVAILABLE          => __( 'The subscription service is temporarily unavailable. Please try again in a moment.', 'xalantis' ),
		);

		return $messages[ $status ] ?? '';
	}

	/**
	 * Default consent statement recorded with each subscription request.
	 */
	private function default_consent_text(): string {
		return __( 'I agree to receive newsletter emails and understand that I can unsubscribe at any time.', 'xalantis' );
	}

	/**
	 * Reads a trimmed string field from $_POST.
	 *
	 * @param string $field_name POST field name.
	 */
	private function posted_string( string $field_name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce or same-origin+rate-limit is verified in handle_submission(); value is sanitized by caller or sanitize_text_field().
		$raw_value = isset( $_POST[ $field_name ] ) && is_string( $_POST[ $field_name ] ) ? wp_unslash( $_POST[ $field_name ] ) : '';

		return trim( sanitize_text_field( $raw_value ) );
	}

	/**
	 * Safe absolute local URL to return the visitor to after submission (and record as consent.source_url).
	 */
	private function return_url(): string {
		$referer = wp_get_referer();

		return UrlNormalizer::absolute_local_url( $referer, home_url( '/' ) );
	}

	/**
	 * Checks whether an HTTP Referer URL belongs to the current WordPress host.
	 *
	 * @param string $url Candidate referer URL.
	 */
	private function is_same_site_url( string $url ): bool {
		$url_parts  = wp_parse_url( $url );
		$home_parts = wp_parse_url( home_url( '/' ) );

		if ( ! is_array( $url_parts ) || empty( $url_parts['host'] ) || ! is_array( $home_parts ) || empty( $home_parts['host'] ) ) {
			return false;
		}

		return strtolower( (string) $url_parts['host'] ) === strtolower( (string) $home_parts['host'] );
	}

	/**
	 * Redirects back to the originating page with a status code.
	 *
	 * @param string $status One of the STATUS_* constants.
	 */
	private function redirect_with_status( string $status ): void {
		wp_safe_redirect( add_query_arg( self::STATUS_QUERY_ARG, $status, $this->return_url() ) );
		exit;
	}
}
