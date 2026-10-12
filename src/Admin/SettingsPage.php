<?php
/**
 * Settings screen of the plugin.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Xalantis\WordPress\Settings\ApiKeyFormat;
use Xalantis\WordPress\Settings\CredentialStore;

defined( 'ABSPATH' ) || exit;

/**
 * "Settings > Xalantis" screen: connects the site with an API key.
 *
 * Saving goes through admin-post.php rather than the Settings API because the
 * key is encrypted before storage and must never be echoed back in the form.
 */
final class SettingsPage {

	public const PAGE_SLUG = 'xalantis';

	private const REQUIRED_CAPABILITY = 'manage_options';

	private const SAVE_ACTION = 'xalantis_save_api_key';

	private const DELETE_ACTION = 'xalantis_delete_api_key';

	private const API_KEY_FIELD = 'xalantis_api_key';

	private const NOTICE_QUERY_ARG = 'xalantis_notice';

	private const NOTICE_KEY_SAVED = 'key_saved';

	private const NOTICE_KEY_DELETED = 'key_deleted';

	private const NOTICE_INVALID_KEY = 'invalid_key';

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
	 * Builds the screen.
	 *
	 * @param CredentialStore $credential_store Source of truth for the API key.
	 * @param string          $plugin_basename  Plugin basename, for the plugins list link.
	 */
	public function __construct( CredentialStore $credential_store, string $plugin_basename ) {
		$this->credential_store = $credential_store;
		$this->plugin_basename  = $plugin_basename;
	}

	/**
	 * Hooks the screen into the WordPress admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::DELETE_ACTION, array( $this, 'handle_delete' ) );
		add_filter( 'plugin_action_links_' . $this->plugin_basename, array( $this, 'add_settings_link' ) );
	}

	/**
	 * Adds "Settings > Xalantis".
	 */
	public function add_menu_page(): void {
		add_options_page(
			__( 'Xalantis', 'xalantis' ),
			__( 'Xalantis', 'xalantis' ),
			self::REQUIRED_CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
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
			sprintf( '<a href="%s">%s</a>', esc_url( $this->page_url() ), esc_html__( 'Settings', 'xalantis' ) )
		);

		return $action_links;
	}

	/**
	 * Saves the submitted API key.
	 */
	public function handle_save(): void {
		$this->ensure_current_user_can_manage();
		check_admin_referer( self::SAVE_ACTION );

		$submitted_api_key = isset( $_POST[ self::API_KEY_FIELD ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ self::API_KEY_FIELD ] ) ) ) : '';

		if ( ! ApiKeyFormat::is_well_formed( $submitted_api_key ) ) {
			$this->redirect_with_notice( self::NOTICE_INVALID_KEY );
		}

		$this->credential_store->save_api_key( $submitted_api_key );
		$this->redirect_with_notice( self::NOTICE_KEY_SAVED );
	}

	/**
	 * Removes the API key saved in the database.
	 */
	public function handle_delete(): void {
		$this->ensure_current_user_can_manage();
		check_admin_referer( self::DELETE_ACTION );

		$this->credential_store->delete_api_key();
		$this->redirect_with_notice( self::NOTICE_KEY_DELETED );
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		$status = $this->credential_store->status();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Xalantis', 'xalantis' ); ?></h1>
			<?php $this->render_notice(); ?>

			<h2><?php esc_html_e( 'Connection', 'xalantis' ); ?></h2>
			<p><?php echo esc_html( $this->status_message( $status ) ); ?></p>

			<?php
			if ( CredentialStore::STATUS_CONSTANT !== $status ) {
				$this->render_save_form();
			}

			if ( CredentialStore::STATUS_STORED === $status || CredentialStore::STATUS_UNREADABLE === $status ) {
				$this->render_delete_form();
			}
			?>
		</div>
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
	 * Renders the feedback of the last action, from a fixed list of messages.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of a message chosen from a fixed list.
		$notice_code = isset( $_GET[ self::NOTICE_QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_QUERY_ARG ] ) ) : '';

		$notices = array(
			self::NOTICE_KEY_SAVED   => array( 'success', __( 'The API key has been saved.', 'xalantis' ) ),
			self::NOTICE_KEY_DELETED => array( 'success', __( 'The API key has been removed. This site no longer sends data to Xalantis.', 'xalantis' ) ),
			self::NOTICE_INVALID_KEY => array( 'error', __( 'This is not a valid Xalantis API key. Copy the whole key, which starts with sk_live_.', 'xalantis' ) ),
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
		return admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
	}
}
