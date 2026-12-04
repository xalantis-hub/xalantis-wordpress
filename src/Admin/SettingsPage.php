<?php
/**
 * Settings screen of the plugin.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Closure;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Connection\ConnectionReport;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\ApiKeyFormat;
use Xalantis\WordPress\Settings\CredentialStore;

defined( 'ABSPATH' ) || exit;

/**
 * "Xalantis" admin screen: connects the site with an API key and probes GET /api/v1/connection.
 *
 * Saving goes through admin-post.php rather than the Settings API because the
 * key is encrypted before storage and must never be echoed back in the form.
 */
final class SettingsPage {

	public const PAGE_SLUG = 'xalantis';

	public const WEBSITE_URL = 'https://xalantis.com';

	public const DOCS_URL = 'https://xalantis.com/products/integrations/wordpress';

	public const PRICING_URL = 'https://xalantis.com/pricing';

	public const HELP_URL = 'https://xalantis.com/help';

	public const DEVELOPERS_URL = 'https://xalantis.com/developers';

	public const CONTACT_URL = 'https://xalantis.com/contact';

	public const STARTUPS_URL = 'https://xalantis.com/startups';

	private const REQUIRED_CAPABILITY = 'manage_options';

	private const SAVE_ACTION = 'xalantis_save_api_key';

	private const DELETE_ACTION = 'xalantis_delete_api_key';

	private const TEST_CONNECTION_ACTION = 'xalantis_test_connection';

	private const API_KEY_FIELD = 'xalantis_api_key';

	private const NOTICE_QUERY_ARG = 'xalantis_notice';

	private const NOTICE_KEY_SAVED = 'key_saved';

	private const NOTICE_KEY_DELETED = 'key_deleted';

	private const NOTICE_INVALID_KEY = 'invalid_key';

	private const NOTICE_CONNECTION_VERIFIED = 'connection_verified';

	private const NOTICE_CONNECTION_REJECTED = 'connection_rejected';

	private const NOTICE_CONNECTION_UNREACHABLE = 'connection_unreachable';

	/**
	 * Rendered size of the logo, matching the 1500x402.62 viewBox of the SVG.
	 */
	private const LOGO_WIDTH = 120;

	private const LOGO_HEIGHT = 32;

	/**
	 * Source of truth for the API key.
	 *
	 * @var CredentialStore
	 */
	private CredentialStore $credential_store;

	/**
	 * Plugin basename, for example "xalantis/xalantis.php".
	 *
	 * @var string
	 */
	private string $plugin_basename;

	/**
	 * URL of the Xalantis logo.
	 *
	 * @var string
	 */
	private string $logo_url;

	/**
	 * Xalantis instance the plugin talks to.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Probe used to verify the connection against GET /api/v1/connection.
	 *
	 * @var ConnectionProbe|null
	 */
	private ?ConnectionProbe $connection_probe;

	/**
	 * Callback returning an ApiClient for the current key, or null.
	 *
	 * @var Closure|null
	 */
	private ?Closure $api_client_provider;

	/**
	 * Optional tabbed UI renderer for secondary module panels.
	 *
	 * @var AdminTabsRenderer|null
	 */
	private ?AdminTabsRenderer $tabs_renderer;

	/**
	 * Builds the screen.
	 *
	 * @param CredentialStore        $credential_store    Source of truth for the API key.
	 * @param string                 $plugin_basename     Plugin basename, for the plugins list link.
	 * @param string                 $logo_url            URL of the Xalantis logo.
	 * @param string                 $api_base_url        Xalantis instance the plugin talks to.
	 * @param ConnectionProbe|null   $connection_probe    Probe for GET /api/v1/connection.
	 * @param Closure|null           $api_client_provider Returns an ApiClient for the active key.
	 * @param AdminTabsRenderer|null $tabs_renderer       Tabbed admin panel renderer.
	 */
	public function __construct(
		CredentialStore $credential_store,
		string $plugin_basename,
		string $logo_url,
		string $api_base_url,
		?ConnectionProbe $connection_probe = null,
		?Closure $api_client_provider = null,
		?AdminTabsRenderer $tabs_renderer = null
	) {
		$this->credential_store    = $credential_store;
		$this->plugin_basename     = $plugin_basename;
		$this->logo_url            = $logo_url;
		$this->api_base_url        = $api_base_url;
		$this->connection_probe    = $connection_probe;
		$this->api_client_provider = $api_client_provider;
		$this->tabs_renderer       = $tabs_renderer;
	}

	/**
	 * Hooks the screen into the WordPress admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::DELETE_ACTION, array( $this, 'handle_delete' ) );
		add_action( 'admin_post_' . self::TEST_CONNECTION_ACTION, array( $this, 'handle_test_connection' ) );
		add_filter( 'plugin_action_links_' . $this->plugin_basename, array( $this, 'add_settings_link' ) );
		add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta' ), 10, 2 );
		add_filter( 'removable_query_args', array( $this, 'add_removable_query_arg' ) );
	}

	/**
	 * Adds the top-level "Xalantis" menu, with the Xalantis mark as icon.
	 */
	public function add_admin_menu(): void {
		add_menu_page(
			__( 'Xalantis', 'xalantis' ),
			__( 'Xalantis', 'xalantis' ),
			self::REQUIRED_CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' ),
			MenuIcon::data_uri()
		);
	}

	/**
	 * Adds a "Settings" link next to "Deactivate" in the plugins list.
	 *
	 * @param array<int|string, string> $action_links Existing links.
	 * @return array<int|string, string>
	 */
	public function add_settings_link( array $action_links ): array {
		array_unshift(
			$action_links,
			sprintf( '<a href="%s">%s</a>', esc_url( $this->page_url() . '&tab=about' ), esc_html__( 'About', 'xalantis' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( $this->page_url() ), esc_html__( 'Settings', 'xalantis' ) )
		);

		return $action_links;
	}

	/**
	 * Adds official website, documentation and contact links in the WordPress Plugins row metadata.
	 *
	 * @param array<int, string> $plugin_meta Existing row meta links.
	 * @param string             $plugin_file Plugin basename being rendered.
	 * @return array<int, string>
	 */
	public function add_plugin_row_meta( array $plugin_meta, string $plugin_file ): array {
		if ( $this->plugin_basename !== $plugin_file ) {
			return $plugin_meta;
		}

		$plugin_meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::WEBSITE_URL ),
			esc_html__( 'Official website', 'xalantis' )
		);
		$plugin_meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::DOCS_URL ),
			esc_html__( 'Documentation', 'xalantis' )
		);
		$plugin_meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::CONTACT_URL ),
			esc_html__( 'Contact & Support', 'xalantis' )
		);

		return $plugin_meta;
	}

	/**
	 * Strips the single-use notice query argument from the browser URL bar.
	 *
	 * @param array<int, string> $removable_query_args Query variable names WordPress removes from the URL.
	 * @return array<int, string>
	 */
	public function add_removable_query_arg( array $removable_query_args ): array {
		$removable_query_args[] = self::NOTICE_QUERY_ARG;

		return $removable_query_args;
	}

	/**
	 * Saves the submitted API key and probes GET /api/v1/connection when available.
	 */
	public function handle_save(): void {
		$this->ensure_current_user_can_manage();
		check_admin_referer( self::SAVE_ACTION );

		$raw_api_key       = isset( $_POST[ self::API_KEY_FIELD ] ) && is_string( $_POST[ self::API_KEY_FIELD ] )
			? wp_unslash( $_POST[ self::API_KEY_FIELD ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_text_field() on the next line.
			: '';
		$submitted_api_key = trim( sanitize_text_field( $raw_api_key ) );

		if ( ! ApiKeyFormat::is_well_formed( $submitted_api_key ) ) {
			$this->redirect_with_notice( self::NOTICE_INVALID_KEY );
			return;
		}

		if ( null === $this->connection_probe ) {
			$this->credential_store->save_api_key( $submitted_api_key );
			$this->redirect_with_notice( self::NOTICE_KEY_SAVED );
			return;
		}

		$previous_key     = $this->credential_store->api_key();
		$previous_report  = $this->connection_probe->stored_report();
		$candidate_client = new ApiClient(
			$this->api_base_url,
			$submitted_api_key,
			sprintf( 'xalantis-wordpress/%s; %s', XALANTIS_PLUGIN_VERSION, home_url( '/' ) )
		);

		$result = $this->connection_probe->probe( $candidate_client );

		if ( 401 === $result->status_code() || 403 === $result->status_code() ) {
			if ( null !== $previous_key && null !== $previous_report ) {
				update_option( ConnectionProbe::OPTION_NAME, $previous_report->to_array(), false );
			}
			$this->redirect_with_notice( self::NOTICE_CONNECTION_REJECTED );
			return;
		}

		$this->credential_store->save_api_key( $submitted_api_key );

		if ( $result->is_successful() ) {
			$this->redirect_with_notice( self::NOTICE_KEY_SAVED );
			return;
		}

		if ( $previous_key !== $submitted_api_key ) {
			$this->connection_probe->clear();
		}

		$this->redirect_with_notice( self::NOTICE_CONNECTION_UNREACHABLE );
	}

	/**
	 * Removes the API key saved in the database and clears the connection report.
	 */
	public function handle_delete(): void {
		$this->ensure_current_user_can_manage();
		check_admin_referer( self::DELETE_ACTION );

		$this->credential_store->delete_api_key();

		if ( null !== $this->connection_probe ) {
			$this->connection_probe->clear();
		}

		$this->redirect_with_notice( self::NOTICE_KEY_DELETED );
	}

	/**
	 * Probes GET /api/v1/connection with the active API key.
	 */
	public function handle_test_connection(): void {
		$this->ensure_current_user_can_manage();
		check_admin_referer( self::TEST_CONNECTION_ACTION );

		$probe_notice = $this->probe_current_connection( self::NOTICE_CONNECTION_VERIFIED );
		$this->redirect_with_notice( $probe_notice );
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		$active_tab = $this->active_tab();
		$status     = $this->credential_store->status();
		$report     = null !== $this->connection_probe ? $this->connection_probe->stored_report() : null;
		?>
		<div class="wrap xalantis-admin-wrap">
			<div class="xalantis-admin-header">
				<h1 class="xalantis-admin-brand">
					<img
						src="<?php echo esc_url( $this->logo_url ); ?>"
						width="<?php echo esc_attr( (string) self::LOGO_WIDTH ); ?>"
						height="<?php echo esc_attr( (string) self::LOGO_HEIGHT ); ?>"
						alt="<?php esc_attr_e( 'Xalantis', 'xalantis' ); ?>"
					/>
					<span class="xalantis-version-pill"><?php echo esc_html( 'v' . XALANTIS_PLUGIN_VERSION ); ?></span>
				</h1>
				<nav class="xalantis-header-links" aria-label="<?php esc_attr_e( 'Official Xalantis links', 'xalantis' ); ?>">
					<a href="<?php echo esc_url( self::WEBSITE_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Official website', 'xalantis' ); ?> ↗</a>
					<a href="<?php echo esc_url( self::DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'xalantis' ); ?> ↗</a>
					<a href="<?php echo esc_url( self::HELP_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Help Center', 'xalantis' ); ?> ↗</a>
					<a href="<?php echo esc_url( self::CONTACT_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Contact Xalantis', 'xalantis' ); ?></a>
				</nav>
			</div>
			<?php
			$this->render_notice();

			if ( null !== $this->tabs_renderer ) {
				$this->render_tabs_nav( $active_tab );
			}

			if ( null !== $this->tabs_renderer && 'connection' !== $active_tab ) {
				$this->tabs_renderer->render_tab( $active_tab );
				echo '</div>';
				return;
			}

			if ( null !== $this->tabs_renderer && CredentialStore::STATUS_MISSING === $status ) {
				$this->tabs_renderer->render_welcome_banner( add_query_arg( 'tab', 'about', $this->page_url() ) );
			}
			?>

			<h2><?php esc_html_e( 'Connection', 'xalantis' ); ?></h2>
			<p><?php echo esc_html( $this->status_message( $status ) ); ?></p>
			<?php $this->render_api_base_url_override(); ?>

			<?php
			if ( null !== $report && ( CredentialStore::STATUS_STORED === $status || CredentialStore::STATUS_CONSTANT === $status ) ) {
				$this->render_connection_report( $report );
			}

			if ( CredentialStore::STATUS_STORED === $status || CredentialStore::STATUS_CONSTANT === $status ) {
				$this->render_test_connection_form();
			}

			if ( CredentialStore::STATUS_CONSTANT !== $status ) {
				$this->render_save_form();
			}

			if ( CredentialStore::STATUS_STORED === $status || CredentialStore::STATUS_UNREADABLE === $status ) {
				$this->render_delete_form();
			}

			if ( null !== $this->tabs_renderer ) {
				$this->tabs_renderer->render_public_slug_card();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders the horizontal navigation tabs.
	 *
	 * @param string $active_tab Currently selected tab slug.
	 */
	private function render_tabs_nav( string $active_tab ): void {
		$tabs = array(
			'connection'  => __( 'Connection', 'xalantis' ),
			'livechat'    => __( 'Live Chat', 'xalantis' ),
			'forms'       => __( 'Forms & CRM', 'xalantis' ),
			'woocommerce' => __( 'WooCommerce', 'xalantis' ),
			'blocks'      => __( 'Blocks & Shortcodes', 'xalantis' ),
			'diagnostics' => __( 'Webhooks & Logs', 'xalantis' ),
			'about'       => __( 'About & Contact', 'xalantis' ),
		);
		?>
		<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Xalantis sections', 'xalantis' ); ?>">
			<?php foreach ( $tabs as $slug => $label ) : ?>
				<?php
				$url     = add_query_arg( 'tab', $slug, $this->page_url() );
				$classes = 'nav-tab' . ( $slug === $active_tab ? ' nav-tab-active' : '' );
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( $classes ); ?>">
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Resolves the active navigation tab from the query string.
	 */
	private function active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only tab selector sanitized below.
		$raw     = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : 'connection';
		$cleaned = sanitize_key( $raw );
		$allowed = array( 'connection', 'livechat', 'forms', 'woocommerce', 'blocks', 'diagnostics', 'about' );

		return in_array( $cleaned, $allowed, true ) ? $cleaned : 'connection';
	}

	/**
	 * Renders the organisation, key metadata, active modules and feature readiness matrix.
	 *
	 * @param ConnectionReport $report Latest connection probe report.
	 */
	private function render_connection_report( ConnectionReport $report ): void {
		$scopes  = $report->api_key_scopes();
		$modules = $report->active_modules();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Organisation', 'xalantis' ); ?></th>
				<td><strong><?php echo esc_html( $report->tenant_name() ); ?></strong></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Key name', 'xalantis' ); ?></th>
				<td><?php echo esc_html( $report->api_key_name() ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Key expiration', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( null === $report->api_key_expires_at() ) {
						esc_html_e( 'Does not expire', 'xalantis' );
					} else {
						echo esc_html( $report->api_key_expires_at() );
						if ( $report->is_expired() ) {
							echo ' <span class="xalantis-badge xalantis-badge--error">' . esc_html__( 'Expired', 'xalantis' ) . '</span>';
						} elseif ( $report->expires_within_days( 14 ) ) {
							echo ' <span class="xalantis-badge xalantis-badge--warn">' . esc_html__( 'Expires soon', 'xalantis' ) . '</span>';
						}
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Granted scopes', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( array() === $scopes ) {
						esc_html_e( 'None', 'xalantis' );
					} else {
						echo esc_html( implode( ', ', $scopes ) );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Active modules', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( array() === $modules ) {
						esc_html_e( 'None', 'xalantis' );
					} else {
						echo esc_html( implode( ', ', $modules ) );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Support widget', 'xalantis' ); ?></th>
				<td><?php $this->render_support_widget_status( $report ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Newsletter sign-up', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_newsletter_ready() ) {
						printf(
							/* translators: %s: shortcode [xalantis_newsletter]. */
							esc_html__( 'Ready to collect double opt-in subscriptions with %s.', 'xalantis' ),
							'<code>[xalantis_newsletter]</code>'
						);
					} else {
						esc_html_e( 'Requires an active CRM module and the crm:collect scope on this API key.', 'xalantis' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Contact & CRM leads', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_crm_write_ready() ) {
						printf(
							/* translators: %s: shortcode [xalantis_contact_form]. */
							esc_html__( 'Ready with %s, form bridges and WooCommerce sync.', 'xalantis' ),
							'<code>[xalantis_contact_form]</code>'
						);
					} else {
						esc_html_e( 'Requires an active CRM module and the crm:write scope.', 'xalantis' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Service Desk tickets', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_tickets_write_ready() ) {
						printf(
							/* translators: %s: shortcode [xalantis_contact_form mode="ticket"]. */
							esc_html__( 'Ready with %s and WooCommerce SAV.', 'xalantis' ),
							'<code>[xalantis_contact_form mode="ticket"]</code>'
						);
					} else {
						esc_html_e( 'Requires an active Service Desk module and the tickets:write scope.', 'xalantis' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Knowledge Base & FAQ', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_knowledge_read_ready() ) {
						printf(
							/* translators: %s: shortcode [xalantis_kb]. */
							esc_html__( 'Ready to render searchable FAQ & articles with %s.', 'xalantis' ),
							'<code>[xalantis_kb]</code>'
						);
					} else {
						esc_html_e( 'Requires an active Service Desk module and the knowledge:read scope.', 'xalantis' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Xalantis Forms', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_forms_read_ready() ) {
						printf(
							/* translators: %s: shortcode [xalantis_form]. */
							esc_html__( 'Ready with %s or by pasting a /f/{slug} URL in Gutenberg.', 'xalantis' ),
							'<code>[xalantis_form]</code>'
						);
					} else {
						printf(
							/* translators: %s: shortcode [xalantis_form slug="..."]. */
							esc_html__( 'Public embed available via %s; add forms:read to unlock API metadata.', 'xalantis' ),
							'<code>[xalantis_form slug="..."]</code>'
						);
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Xalantis Finance (WooCommerce)', 'xalantis' ); ?></th>
				<td>
					<?php
					if ( $report->is_finance_sync_ready() ) {
						esc_html_e( 'Ready to sync WooCommerce invoices, payments and refund credit notes.', 'xalantis' );
					} else {
						esc_html_e( 'Requires an active Finance module and the finance:invoices:write + finance:payments:write scopes.', 'xalantis' );
					}
					?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Explains whether the support widget is ready or which origin must be authorised.
	 *
	 * @param ConnectionReport $report Latest connection probe report.
	 */
	private function render_support_widget_status( ConnectionReport $report ): void {
		if ( $report->is_support_widget_embeddable() ) {
			printf(
				/* translators: %s: shortcode [xalantis_support_widget]. */
				esc_html__( 'Ready to embed on this site with the %s shortcode.', 'xalantis' ),
				'<code>[xalantis_support_widget]</code>'
			);
			return;
		}

		$origin = '' !== $report->site_origin() ? $report->site_origin() : home_url();

		if ( $report->support_widget_available() && false === $report->support_widget_origin_allowed() ) {
			printf(
				/* translators: %s: site origin, for example https://www.example.com. */
				esc_html__( 'Enabled in Xalantis, but the origin %s is not in the allowed domains of your Public Hub Support surface yet.', 'xalantis' ),
				'<code>' . esc_html( $origin ) . '</code>'
			);
			return;
		}

		printf(
			/* translators: %s: site origin, for example https://www.example.com. */
			esc_html__( 'Not enabled yet. In Xalantis, publish your Public Hub Support surface and add %s to its allowed HTTPS origins.', 'xalantis' ),
			'<code>' . esc_html( $origin ) . '</code>'
		);
	}

	/**
	 * Renders the button that probes GET /api/v1/connection on demand.
	 */
	private function render_test_connection_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_CONNECTION_ACTION ); ?>" />
			<?php wp_nonce_field( self::TEST_CONNECTION_ACTION ); ?>
			<?php submit_button( __( 'Test the connection', 'xalantis' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the form used to paste a key.
	 */
	private function render_save_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<?php wp_nonce_field( self::SAVE_ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="xalantis-api-key"><?php esc_html_e( 'API key', 'xalantis' ); ?></label>
					</th>
					<td>
						<input
							type="password"
							id="xalantis-api-key"
							name="<?php echo esc_attr( self::API_KEY_FIELD ); ?>"
							class="regular-text code"
							autocomplete="off"
							spellcheck="false"
							required
							aria-describedby="xalantis-api-key-help"
						/>
						<p class="description" id="xalantis-api-key-help">
							<?php esc_html_e( 'In Xalantis, open Settings, Developers, API keys, then create a key that only has the permissions this site needs. For stronger security, define the XALANTIS_API_KEY constant in wp-config.php instead.', 'xalantis' ); ?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save the API key', 'xalantis' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the form used to disconnect the site.
	 */
	private function render_delete_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_ACTION ); ?>" />
			<?php wp_nonce_field( self::DELETE_ACTION ); ?>
			<?php submit_button( __( 'Remove the API key', 'xalantis' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Tells administrators when the plugin talks to another instance than production.
	 */
	private function render_api_base_url_override(): void {
		if ( ApiBaseUrlResolver::DEFAULT_API_BASE_URL === $this->api_base_url ) {
			return;
		}
		?>
		<p>
			<?php
			printf(
				/* translators: %s: URL of the Xalantis instance, for example http://xalantis-application.test. */
				esc_html__( 'This site talks to the Xalantis instance %s, set by the XALANTIS_API_BASE_URL constant.', 'xalantis' ),
				'<code>' . esc_html( $this->api_base_url ) . '</code>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Renders the feedback of the last action, from a fixed list of messages.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only display of a message chosen from a fixed list; sanitized with sanitize_key() on the next line.
		$raw_notice_code = isset( $_GET[ self::NOTICE_QUERY_ARG ] ) && is_string( $_GET[ self::NOTICE_QUERY_ARG ] ) ? wp_unslash( $_GET[ self::NOTICE_QUERY_ARG ] ) : '';
		$notice_code     = sanitize_key( $raw_notice_code );

		$notices = array(
			self::NOTICE_KEY_SAVED              => array( 'success', __( 'The API key has been saved.', 'xalantis' ) ),
			self::NOTICE_KEY_DELETED            => array( 'success', __( 'The API key has been removed. This site no longer sends data to Xalantis.', 'xalantis' ) ),
			self::NOTICE_INVALID_KEY            => array( 'error', __( 'This is not a valid Xalantis API key. Copy the whole key, which starts with sk_live_.', 'xalantis' ) ),
			self::NOTICE_CONNECTION_VERIFIED    => array( 'success', __( 'The connection to Xalantis is active.', 'xalantis' ) ),
			self::NOTICE_CONNECTION_REJECTED    => array( 'error', __( 'Xalantis rejected this API key (invalid, expired, or inactive organisation). Check the key in Xalantis.', 'xalantis' ) ),
			self::NOTICE_CONNECTION_UNREACHABLE => array( 'warning', __( 'Xalantis could not be reached right now. Try testing the connection again in a moment.', 'xalantis' ) ),
			'settings_saved'                    => array( 'success', __( 'Settings have been saved.', 'xalantis' ) ),
			'invalid_secret'                    => array( 'error', __( 'The signing secret must contain at least 16 characters.', 'xalantis' ) ),
			'queue_processed'                   => array( 'success', __( 'Queued submissions were processed.', 'xalantis' ) ),
			'cache_cleared'                     => array( 'success', __( 'Cached Xalantis content has been purged.', 'xalantis' ) ),
			'logs_cleared'                      => array( 'success', __( 'The synchronisation log has been cleared.', 'xalantis' ) ),
		);

		if ( ! isset( $notices[ $notice_code ] ) ) {
			return;
		}

		list( $notice_type, $notice_message ) = $notices[ $notice_code ];

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $notice_type ),
			esc_html( $notice_message )
		);
	}

	/**
	 * Explains the connection state.
	 *
	 * @param string $status One of the CredentialStore::STATUS_* constants.
	 */
	private function status_message( string $status ): string {
		$masked_api_key = (string) $this->credential_store->masked_api_key();

		switch ( $status ) {
			case CredentialStore::STATUS_CONSTANT:
				/* translators: %s: masked API key, for example sk_live_••••Ab12. */
				return sprintf( __( 'This site uses the API key defined in wp-config.php (%s).', 'xalantis' ), $masked_api_key );
			case CredentialStore::STATUS_STORED:
				/* translators: %s: masked API key, for example sk_live_••••Ab12. */
				return sprintf( __( 'This site uses the API key %s.', 'xalantis' ), $masked_api_key );
			case CredentialStore::STATUS_UNREADABLE:
				return __( 'The saved API key can no longer be read, probably because the security keys of this site changed. Paste the API key again.', 'xalantis' );
			default:
				return __( 'This site is not connected to Xalantis yet. Paste an API key to connect it.', 'xalantis' );
		}
	}

	/**
	 * Runs the connection probe when wired and returns the appropriate notice code.
	 *
	 * @param string $success_notice Notice code to return when the probe succeeds or is not wired.
	 */
	private function probe_current_connection( string $success_notice ): string {
		if ( null === $this->connection_probe || null === $this->api_client_provider ) {
			return $success_notice;
		}

		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return self::NOTICE_INVALID_KEY;
		}

		$result = $this->connection_probe->probe( $api_client );

		if ( $result->is_successful() ) {
			return $success_notice;
		}

		if ( 401 === $result->status_code() || 403 === $result->status_code() ) {
			return self::NOTICE_CONNECTION_REJECTED;
		}

		return self::NOTICE_CONNECTION_UNREACHABLE;
	}

	/**
	 * Stops an admin-post request made by a user who cannot manage the plugin.
	 */
	private function ensure_current_user_can_manage(): void {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You are not allowed to manage the Xalantis connection.', 'xalantis' ),
				'',
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Returns to the screen with a feedback message.
	 *
	 * @param string $notice_code One of the NOTICE_* constants.
	 */
	private function redirect_with_notice( string $notice_code ): void {
		wp_safe_redirect( add_query_arg( self::NOTICE_QUERY_ARG, $notice_code, $this->page_url() ) );
		exit;
	}

	/**
	 * URL of the screen.
	 */
	private function page_url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}
}
