<?php
/**
 * Newsletter double opt-in sign-up form and submission handler.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Closure;
use Xalantis\WordPress\Http\ApiClient;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the [xalantis_newsletter] form and forwards sign-ups to POST /api/v1/marketing/subscription-requests.
 */
final class NewsletterForm {

	public const SHORTCODE_TAG = 'xalantis_newsletter';

	public const BLOCK_NAME = 'xalantis/newsletter';

	public const SUBMIT_ACTION = 'xalantis_newsletter_subscribe';

	private const NONCE_NAME = 'xalantis_newsletter_nonce';

	private const HONEYPOT_FIELD = 'xalantis_website';

	private const STATUS_QUERY_ARG = 'xalantis_newsletter';

	private const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

	private const STATUS_INVALID_INPUT = 'invalid_input';

	private const STATUS_UNAVAILABLE = 'unavailable';

	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

	/**
	 * Callback returning an ApiClient for the active API key, or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Builds the newsletter handler.
	 *
	 * @param Closure $api_client_provider Returns an ApiClient when the site is connected.
	 */
	public function __construct( Closure $api_client_provider ) {
		$this->api_client_provider = $api_client_provider;
	}

	/**
	 * Registers the shortcode, dynamic block and form submission hooks.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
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

		register_block_type(
			self::BLOCK_NAME,
			array(
				'render_callback' => array( $this, 'render' ),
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
	 * Renders the newsletter sign-up form when the site is connected to Xalantis.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return '';
		}

		$atts         = is_array( $attributes ) ? $attributes : array();
		$consent_text = $this->default_consent_text();
		$button_label = isset( $atts['button_label'] ) && is_string( $atts['button_label'] ) && '' !== trim( $atts['button_label'] )
			? trim( $atts['button_label'] )
			: __( 'Subscribe', 'xalantis' );
		$topic_uuid   = isset( $atts['topic_uuid'] ) && is_string( $atts['topic_uuid'] ) && 1 === preg_match( self::UUID_PATTERN, $atts['topic_uuid'] )
			? $atts['topic_uuid']
			: '';

		ob_start();
		$this->render_feedback();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="xalantis-newsletter-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SUBMIT_ACTION ); ?>" />
			<?php wp_nonce_field( self::SUBMIT_ACTION, self::NONCE_NAME ); ?>
			<?php if ( '' !== $topic_uuid ) : ?>
				<input type="hidden" name="xalantis_topic_uuid" value="<?php echo esc_attr( $topic_uuid ); ?>" />
			<?php endif; ?>
			<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">
				<label for="xalantis-newsletter-website"><?php esc_html_e( 'Website', 'xalantis' ); ?></label>
				<input type="text" id="xalantis-newsletter-website" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" tabindex="-1" autocomplete="off" />
			</div>
			<p>
				<label for="xalantis-newsletter-email"><?php esc_html_e( 'Email address', 'xalantis' ); ?></label><br />
				<input type="email" id="xalantis-newsletter-email" name="xalantis_email" required autocomplete="email" />
			</p>
			<p>
				<label for="xalantis-newsletter-consent">
					<input type="checkbox" id="xalantis-newsletter-consent" name="xalantis_consent" value="1" required />
					<?php echo esc_html( $consent_text ); ?>
				</label>
			</p>
			<p>
				<button type="submit"><?php echo esc_html( $button_label ); ?></button>
			</p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handles a POST submission to admin-post.php.
	 */
	public function handle_submission(): void {
		$nonce = $this->posted_string( self::NONCE_NAME );

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::SUBMIT_ACTION ) ) {
			$this->redirect_with_status( self::STATUS_INVALID_INPUT );
			return;
		}

		if ( '' !== $this->posted_string( self::HONEYPOT_FIELD ) ) {
			$this->redirect_with_status( self::STATUS_PENDING_CONFIRMATION );
			return;
		}

		$email   = sanitize_email( $this->posted_string( 'xalantis_email' ) );
		$consent = $this->posted_string( 'xalantis_consent' );

		if ( '' === $email || ! is_email( $email ) || '1' !== $consent ) {
			$this->redirect_with_status( self::STATUS_INVALID_INPUT );
			return;
		}

		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			$this->redirect_with_status( self::STATUS_UNAVAILABLE );
			return;
		}

		$topic_uuid = $this->posted_string( 'xalantis_topic_uuid' );
		$payload    = array(
			'email'   => strtolower( $email ),
			'source'  => 'wordpress',
			'locale'  => substr( get_locale(), 0, 16 ),
			'consent' => array(
				'accepted'    => true,
				'text'        => $this->default_consent_text(),
				'occurred_at' => gmdate( 'c' ),
				'source_url'  => $this->return_url(),
			),
		);

		if ( 1 === preg_match( self::UUID_PATTERN, $topic_uuid ) ) {
			$payload['topic_uuid'] = $topic_uuid;
		}

		$idempotency_key = hash_hmac(
			'sha256',
			strtolower( $email ) . '|' . $topic_uuid . '|' . (string) floor( time() / 600 ),
			wp_salt( 'auth' )
		);

		$result = $api_client->post( 'marketing/subscription-requests', $payload, $idempotency_key );

		if ( $result->is_successful() ) {
			$this->redirect_with_status( self::STATUS_PENDING_CONFIRMATION );
			return;
		}

		$this->redirect_with_status(
			422 === $result->status_code() ? self::STATUS_INVALID_INPUT : self::STATUS_UNAVAILABLE
		);
	}

	/**
	 * Renders feedback above the form after a submission redirect.
	 */
	private function render_feedback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only display of a message chosen from a fixed list; sanitized with sanitize_key() on the next line.
		$raw_status = isset( $_GET[ self::STATUS_QUERY_ARG ] ) && is_string( $_GET[ self::STATUS_QUERY_ARG ] ) ? wp_unslash( $_GET[ self::STATUS_QUERY_ARG ] ) : '';
		$status     = sanitize_key( $raw_status );

		$messages = array(
			self::STATUS_PENDING_CONFIRMATION => __( 'If this address can be subscribed, a confirmation email is on its way.', 'xalantis' ),
			self::STATUS_INVALID_INPUT        => __( 'Please enter a valid email address and accept the consent checkbox.', 'xalantis' ),
			self::STATUS_UNAVAILABLE          => __( 'The subscription service is temporarily unavailable. Please try again in a moment.', 'xalantis' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		printf(
			'<p class="xalantis-newsletter-feedback" role="status">%s</p>',
			esc_html( $messages[ $status ] )
		);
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
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is checked in handle_submission(); value is sanitized by caller or sanitize_text_field().
		$raw_value = isset( $_POST[ $field_name ] ) && is_string( $_POST[ $field_name ] ) ? wp_unslash( $_POST[ $field_name ] ) : '';

		return trim( sanitize_text_field( $raw_value ) );
	}

	/**
	 * Safe local URL to return the visitor to after submission.
	 */
	private function return_url(): string {
		$referer = wp_get_referer();

		return is_string( $referer ) && '' !== $referer ? $referer : home_url( '/' );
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
