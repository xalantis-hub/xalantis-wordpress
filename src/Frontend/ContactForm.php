<?php
/**
 * Native Contact & Support Ticket form shortcode, block and REST endpoint.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Closure;
use WP_REST_Request;
use WP_REST_Response;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Integrations\LeadTicketIntakeService;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\ClientIpRateLimiter;
use Xalantis\WordPress\Support\LocaleManager;
use Xalantis\WordPress\Support\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders [xalantis_contact_form] (CRM lead, Service Desk ticket, both, or Public Hub Lead Form embed).
 */
final class ContactForm {

	public const SHORTCODE_TAG = 'xalantis_contact_form';

	public const BLOCK_NAME = 'xalantis/contact-form';

	public const SUBMIT_ACTION = 'xalantis_contact_submit';

	public const REST_NAMESPACE = 'xalantis/v1';

	public const REST_ROUTE = '/contact';

	private const NONCE_NAME = 'xalantis_contact_nonce';

	private const HONEYPOT_FIELD = 'xalantis_company_url';

	private const STATUS_QUERY_ARG = 'xalantis_contact';

	private const STATUS_SENT = 'sent';

	private const STATUS_INVALID = 'invalid';

	private const STATUS_UNAVAILABLE = 'unavailable';

	/**
	 * Monotonic instance counter for unique DOM IDs.
	 *
	 * @var int
	 */
	private static int $instance_counter = 0;

	/**
	 * Provider returning an ApiClient or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Shared intake service.
	 *
	 * @var LeadTicketIntakeService
	 */
	private LeadTicketIntakeService $intake_service;

	/**
	 * Connection probe.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Site settings.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Rate limiter.
	 *
	 * @var ClientIpRateLimiter
	 */
	private ClientIpRateLimiter $rate_limiter;

	/**
	 * Builds the contact form handler.
	 *
	 * @param Closure                  $api_client_provider Returns an ApiClient when connected.
	 * @param LeadTicketIntakeService  $intake_service      Shared CRM/Ticket intake service.
	 * @param ConnectionProbe          $connection_probe    Connection probe.
	 * @param SiteSettings             $site_settings       Site settings.
	 * @param string                   $api_base_url        Active Xalantis base URL.
	 * @param ClientIpRateLimiter|null $rate_limiter        Optional IP rate limiter.
	 */
	public function __construct(
		Closure $api_client_provider,
		LeadTicketIntakeService $intake_service,
		ConnectionProbe $connection_probe,
		SiteSettings $site_settings,
		string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL,
		?ClientIpRateLimiter $rate_limiter = null
	) {
		$this->api_client_provider = $api_client_provider;
		$this->intake_service      = $intake_service;
		$this->connection_probe    = $connection_probe;
		$this->site_settings       = $site_settings;
		$this->api_base_url        = rtrim( $api_base_url, '/' );
		$this->rate_limiter        = $rate_limiter ?? new ClientIpRateLimiter();
	}

	/**
	 * Registers shortcode, Gutenberg block, REST route and fallback POST handler.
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
	 * Registers the dynamic Gutenberg block.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/contact-form';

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
	 * Registers POST /wp-json/xalantis/v1/contact.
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
	 * Adds the contact status query parameter to removable query args.
	 *
	 * @param array<int, string> $args Existing removable query args.
	 * @return array<int, string>
	 */
	public function add_removable_query_arg( array $args ): array {
		$args[] = self::STATUS_QUERY_ARG;
		return $args;
	}

	/**
	 * Renders either a Public Hub Web-to-Lead iframe or a native accessible contact/support form.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$atts = is_array( $attributes ) ? $attributes : array();
		$mode = isset( $atts['mode'] ) && is_string( $atts['mode'] ) && in_array( $atts['mode'], array( 'crm', 'ticket', 'both', 'lead_embed' ), true )
			? $atts['mode']
			: 'crm';

		if ( 'lead_embed' === $mode ) {
			return $this->render_lead_form_embed( $atts );
		}

		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( FrontendAssets::SCRIPT_HANDLE );
		}

		++self::$instance_counter;
		$suffix = '-' . self::$instance_counter;

		$button_label     = isset( $atts['button_label'] ) && is_string( $atts['button_label'] ) && '' !== trim( $atts['button_label'] )
			? trim( $atts['button_label'] )
			: __( 'Send message', 'xalantis' );
		$show_phone       = ! isset( $atts['show_phone'] ) || ( false !== $atts['show_phone'] && 'false' !== $atts['show_phone'] && '0' !== $atts['show_phone'] );
		$show_company     = ! isset( $atts['show_company'] ) || ( false !== $atts['show_company'] && 'false' !== $atts['show_company'] && '0' !== $atts['show_company'] );
		$newsletter_optin = ! empty( $atts['newsletter_optin'] ) && 'false' !== $atts['newsletter_optin'];
		$category_uuid    = $this->valid_uuid( $atts['category_uuid'] ?? '' );
		$pipeline_uuid    = $this->valid_uuid( $atts['pipeline_uuid'] ?? '' );
		$stage_uuid       = $this->valid_uuid( $atts['stage_uuid'] ?? '' );
		$topic_uuid       = $this->valid_uuid( $atts['topic_uuid'] ?? '' );
		$rest_endpoint    = function_exists( 'rest_url' ) ? rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) : '';

		ob_start();
		if ( 1 === self::$instance_counter ) {
			$this->render_feedback();
		}
		?>
		<form
			method="post"
			action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			class="xalantis-form xalantis-contact-form"
			<?php if ( '' !== $rest_endpoint ) : ?>
				data-xalantis-rest="<?php echo esc_url( $rest_endpoint ); ?>"
			<?php endif; ?>
		>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SUBMIT_ACTION ); ?>" />
			<?php wp_nonce_field( self::SUBMIT_ACTION, self::NONCE_NAME ); ?>
			<input type="hidden" name="xalantis_mode" value="<?php echo esc_attr( $mode ); ?>" />
			<?php if ( '' !== $category_uuid ) : ?>
				<input type="hidden" name="xalantis_category_uuid" value="<?php echo esc_attr( $category_uuid ); ?>" />
			<?php endif; ?>
			<?php if ( '' !== $pipeline_uuid ) : ?>
				<input type="hidden" name="xalantis_pipeline_uuid" value="<?php echo esc_attr( $pipeline_uuid ); ?>" />
			<?php endif; ?>
			<?php if ( '' !== $stage_uuid ) : ?>
				<input type="hidden" name="xalantis_stage_uuid" value="<?php echo esc_attr( $stage_uuid ); ?>" />
			<?php endif; ?>
			<?php if ( '' !== $topic_uuid ) : ?>
				<input type="hidden" name="xalantis_topic_uuid" value="<?php echo esc_attr( $topic_uuid ); ?>" />
			<?php endif; ?>
			<?php $active_locale = LocaleManager::current_locale(); ?>
			<?php if ( '' !== $active_locale ) : ?>
				<input type="hidden" name="xalantis_locale" value="<?php echo esc_attr( $active_locale ); ?>" />
			<?php endif; ?>
			<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">
				<label for="<?php echo esc_attr( 'xalantis-contact-hp' . $suffix ); ?>"><?php esc_html_e( 'Website', 'xalantis' ); ?></label>
				<input type="text" id="<?php echo esc_attr( 'xalantis-contact-hp' . $suffix ); ?>" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" tabindex="-1" autocomplete="off" />
			</div>
			<div class="xalantis-field-row">
				<p class="xalantis-field">
					<label for="<?php echo esc_attr( 'xalantis-contact-name' . $suffix ); ?>"><?php esc_html_e( 'Full name', 'xalantis' ); ?></label>
					<input type="text" id="<?php echo esc_attr( 'xalantis-contact-name' . $suffix ); ?>" name="xalantis_name" required autocomplete="name" maxlength="255" />
				</p>
				<p class="xalantis-field">
					<label for="<?php echo esc_attr( 'xalantis-contact-email' . $suffix ); ?>"><?php esc_html_e( 'Email address', 'xalantis' ); ?></label>
					<input type="email" id="<?php echo esc_attr( 'xalantis-contact-email' . $suffix ); ?>" name="xalantis_email" required autocomplete="email" maxlength="255" />
				</p>
			</div>
			<?php if ( $show_phone || $show_company ) : ?>
				<div class="xalantis-field-row">
					<?php if ( $show_phone ) : ?>
						<p class="xalantis-field">
							<label for="<?php echo esc_attr( 'xalantis-contact-phone' . $suffix ); ?>"><?php esc_html_e( 'Phone (optional)', 'xalantis' ); ?></label>
							<input type="tel" id="<?php echo esc_attr( 'xalantis-contact-phone' . $suffix ); ?>" name="xalantis_phone" autocomplete="tel" maxlength="50" />
						</p>
					<?php endif; ?>
					<?php if ( $show_company ) : ?>
						<p class="xalantis-field">
							<label for="<?php echo esc_attr( 'xalantis-contact-company' . $suffix ); ?>"><?php esc_html_e( 'Company (optional)', 'xalantis' ); ?></label>
							<input type="text" id="<?php echo esc_attr( 'xalantis-contact-company' . $suffix ); ?>" name="xalantis_company" autocomplete="organization" maxlength="255" />
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<p class="xalantis-field">
				<label for="<?php echo esc_attr( 'xalantis-contact-subject' . $suffix ); ?>"><?php esc_html_e( 'Subject', 'xalantis' ); ?></label>
				<input type="text" id="<?php echo esc_attr( 'xalantis-contact-subject' . $suffix ); ?>" name="xalantis_subject" required maxlength="255" />
			</p>
			<p class="xalantis-field">
				<label for="<?php echo esc_attr( 'xalantis-contact-message' . $suffix ); ?>"><?php esc_html_e( 'Message', 'xalantis' ); ?></label>
				<textarea id="<?php echo esc_attr( 'xalantis-contact-message' . $suffix ); ?>" name="xalantis_message" required maxlength="4500"></textarea>
			</p>
			<?php if ( $newsletter_optin ) : ?>
				<p class="xalantis-field xalantis-field-checkbox">
					<label for="<?php echo esc_attr( 'xalantis-contact-optin' . $suffix ); ?>">
						<input type="checkbox" id="<?php echo esc_attr( 'xalantis-contact-optin' . $suffix ); ?>" name="xalantis_newsletter_optin" value="1" />
						<span><?php esc_html_e( 'I also want to receive the newsletter (confirmation email sent).', 'xalantis' ); ?></span>
					</label>
				</p>
			<?php endif; ?>
			<p class="xalantis-actions">
				<button type="submit" class="xalantis-button"><?php echo esc_html( $button_label ); ?></button>
			</p>
			<div class="xalantis-inline-feedback" role="status" aria-live="polite" hidden></div>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handles REST submission to POST /wp-json/xalantis/v1/contact.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 */
	public function handle_rest_submission( WP_REST_Request $request ): WP_REST_Response {
		$json_params      = $request->get_json_params();
		$input            = array() !== $json_params ? $json_params : $request->get_body_params();
		$requested_locale = isset( $input['xalantis_locale'] ) && is_string( $input['xalantis_locale'] )
			? $input['xalantis_locale']
			: ( isset( $input['locale'] ) && is_string( $input['locale'] ) ? $input['locale'] : '' );

		return LocaleManager::with_locale(
			$requested_locale,
			function () use ( $input, $request ): WP_REST_Response {
				if ( ! empty( $input[ self::HONEYPOT_FIELD ] ) ) {
					return new WP_REST_Response(
						array(
							'success' => true,
							'status'  => self::STATUS_SENT,
							'message' => $this->feedback_message( self::STATUS_SENT ),
						),
						200
					);
				}

				if ( ! $this->rate_limiter->allow( 'contact', 6, 60 ) ) {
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

				$status    = $this->process_input( $input, $source_url );
				$http_code = self::STATUS_SENT === $status ? 200 : ( self::STATUS_INVALID === $status ? 422 : 503 );

				return new WP_REST_Response(
					array(
						'success' => self::STATUS_SENT === $status,
						'status'  => $status,
						'message' => $this->feedback_message( $status ),
					),
					$http_code
				);
			}
		);
	}

	/**
	 * Handles non-JS fallback submission to admin-post.php.
	 */
	public function handle_submission(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Honeypot checked before reading inputs; rate limiter + nonce/origin checked below.
		if ( ! empty( $_POST[ self::HONEYPOT_FIELD ] ) ) {
			$this->redirect_with_status( self::STATUS_SENT );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below.
		$nonce = isset( $_POST[ self::NONCE_NAME ] ) && is_string( $_POST[ self::NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ) : '';

		if ( ( '' === $nonce || false === wp_verify_nonce( $nonce, self::SUBMIT_ACTION ) ) && ! $this->rate_limiter->allow( 'contact_fallback', 4, 60 ) ) {
			$this->redirect_with_status( self::STATUS_INVALID );
			return;
		}

		$return_url = UrlNormalizer::absolute_local_url( wp_get_referer(), home_url( '/' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above; each field is sanitized in process_input().
		$status = $this->process_input( wp_unslash( $_POST ), $return_url );
		$this->redirect_with_status( $status );
	}

	/**
	 * Renders a Public Hub Web-to-Lead embedded iframe (/o/{publicSlug}/contact/{formSlug}?embed=1).
	 *
	 * @param array<string, mixed> $atts Shortcode/block attributes.
	 */
	private function render_lead_form_embed( array $atts ): string {
		$public_slug = isset( $atts['public_slug'] ) && is_string( $atts['public_slug'] ) && 1 === preg_match( SiteSettings::SLUG_PATTERN, $atts['public_slug'] )
			? $atts['public_slug']
			: $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );
		$form_slug   = isset( $atts['form_slug'] ) && is_string( $atts['form_slug'] ) && 1 === preg_match( SiteSettings::SLUG_PATTERN, $atts['form_slug'] )
			? $atts['form_slug']
			: '';

		if ( '' === $public_slug || '' === $form_slug ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$height          = isset( $atts['height'] ) && is_numeric( $atts['height'] ) && (int) $atts['height'] >= 320 ? (int) $atts['height'] : 640;
		$explicit_locale = isset( $atts['locale'] ) && is_string( $atts['locale'] ) ? $atts['locale'] : '';
		$lang            = LocaleManager::two_letter_code( $explicit_locale );
		$query_args      = array( 'embed' => '1' );
		if ( '' !== $lang && in_array( $lang, LocaleManager::SUPPORTED_TWO_LETTER_CODES, true ) ) {
			$query_args['lang'] = $lang;
		}
		$url = $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/contact/' . rawurlencode( $form_slug ) . '?' . http_build_query( $query_args, '', '&', PHP_QUERY_RFC3986 );

		return sprintf(
			'<iframe class="xalantis-embed-frame" title="%1$s" src="%2$s" height="%3$d" loading="lazy"></iframe>',
			esc_attr__( 'Contact us', 'xalantis' ),
			esc_url( $url ),
			$height
		);
	}

	/**
	 * Validates raw input and delegates to LeadTicketIntakeService.
	 *
	 * @param array<string, mixed> $input      Raw form payload.
	 * @param string               $source_url Validated absolute source URL.
	 */
	private function process_input( array $input, string $source_url ): string {
		$raw_name = $input['xalantis_name'] ?? ( $input['name'] ?? '' );
		$raw_mail = $input['xalantis_email'] ?? ( $input['email'] ?? '' );
		$raw_subj = $input['xalantis_subject'] ?? ( $input['subject'] ?? '' );
		$raw_msg  = $input['xalantis_message'] ?? ( $input['message'] ?? '' );
		$raw_mode = $input['xalantis_mode'] ?? ( $input['mode'] ?? 'crm' );

		$name    = is_string( $raw_name ) ? trim( sanitize_text_field( $raw_name ) ) : '';
		$email   = is_string( $raw_mail ) ? trim( sanitize_email( $raw_mail ) ) : '';
		$subject = is_string( $raw_subj ) ? trim( sanitize_text_field( $raw_subj ) ) : '';
		$message = is_string( $raw_msg ) ? trim( sanitize_textarea_field( $raw_msg ) ) : '';

		if ( '' === $name || '' === $email || ! is_email( $email ) || '' === $subject || '' === $message ) {
			return self::STATUS_INVALID;
		}

		$mode  = is_string( $raw_mode ) && in_array( $raw_mode, array( 'crm', 'ticket', 'both' ), true )
			? $raw_mode
			: 'crm';
		$phone = $input['xalantis_phone'] ?? ( $input['phone'] ?? '' );
		$comp  = $input['xalantis_company'] ?? ( $input['company'] ?? '' );
		$attr  = $input['attribution'] ?? ( $input['utm'] ?? array() );

		$ok = $this->intake_service->submit(
			array(
				'destination'        => $mode,
				'source'             => 'contact_form',
				'name'               => $name,
				'email'              => $email,
				'phone'              => is_string( $phone ) ? $phone : '',
				'company'            => is_string( $comp ) ? $comp : '',
				'subject'            => $subject,
				'message'            => $message,
				'category_uuid'      => $input['xalantis_category_uuid'] ?? ( $input['category_uuid'] ?? '' ),
				'pipeline_uuid'      => $input['xalantis_pipeline_uuid'] ?? ( $input['pipeline_uuid'] ?? '' ),
				'stage_uuid'         => $input['xalantis_stage_uuid'] ?? ( $input['stage_uuid'] ?? '' ),
				'topic_uuid'         => $input['xalantis_topic_uuid'] ?? ( $input['topic_uuid'] ?? '' ),
				'newsletter_consent' => ! empty( $input['xalantis_newsletter_optin'] ) || ! empty( $input['newsletter_optin'] ),
				'locale'             => isset( $input['xalantis_locale'] ) && is_string( $input['xalantis_locale'] ) ? $input['xalantis_locale'] : ( isset( $input['locale'] ) && is_string( $input['locale'] ) ? $input['locale'] : '' ),
				'source_url'         => $source_url,
				'attribution'        => is_array( $attr ) ? $attr : array(),
			)
		);

		return $ok ? self::STATUS_SENT : self::STATUS_UNAVAILABLE;
	}

	/**
	 * Renders redirect feedback message above the form.
	 */
	private function render_feedback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_key().
		$raw_status = isset( $_GET[ self::STATUS_QUERY_ARG ] ) && is_string( $_GET[ self::STATUS_QUERY_ARG ] ) ? wp_unslash( $_GET[ self::STATUS_QUERY_ARG ] ) : '';
		$status     = sanitize_key( $raw_status );
		$message    = $this->feedback_message( $status );

		if ( '' === $message ) {
			return;
		}

		$error_class = self::STATUS_SENT === $status ? '' : ' is-error';

		printf(
			'<p class="xalantis-contact-feedback%1$s" role="status">%2$s</p>',
			esc_attr( $error_class ),
			esc_html( $message )
		);
	}

	/**
	 * Maps status key to translated feedback message.
	 *
	 * @param string $status Status code.
	 */
	private function feedback_message( string $status ): string {
		$messages = array(
			self::STATUS_SENT        => __( 'Thank you! Your message has been received.', 'xalantis' ),
			self::STATUS_INVALID     => __( 'Please fill in all required fields with a valid email address.', 'xalantis' ),
			self::STATUS_UNAVAILABLE => __( 'Your message could not be sent right now. Please try again in a moment.', 'xalantis' ),
		);

		return $messages[ $status ] ?? '';
	}

	/**
	 * Validates a UUID string.
	 *
	 * @param mixed $candidate Candidate UUID.
	 */
	private function valid_uuid( $candidate ): string {
		return is_string( $candidate ) && 1 === preg_match( SiteSettings::UUID_PATTERN, trim( $candidate ) )
			? strtolower( trim( $candidate ) )
			: '';
	}

	/**
	 * Redirects back to the originating page with feedback status.
	 *
	 * @param string $status Status code.
	 */
	private function redirect_with_status( string $status ): void {
		$return_url = UrlNormalizer::absolute_local_url( wp_get_referer(), home_url( '/' ) );
		wp_safe_redirect( add_query_arg( self::STATUS_QUERY_ARG, $status, $return_url ) );
		exit;
	}
}
