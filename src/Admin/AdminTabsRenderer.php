<?php
/**
 * Renders the tabbed panels of the Xalantis WordPress administration screen.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Presentation layer for the Live Chat, Forms & CRM, WooCommerce, Blocks Reference and Diagnostics tabs.
 */
final class AdminTabsRenderer {

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Credential store.
	 *
	 * @var CredentialStore
	 */
	private CredentialStore $credential_store;

	/**
	 * Retry queue.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Sync logger.
	 *
	 * @var SyncLogger
	 */
	private SyncLogger $sync_logger;

	/**
	 * Builds the tab renderer.
	 *
	 * @param SiteSettings    $site_settings    Site settings.
	 * @param CredentialStore $credential_store Credential store.
	 * @param RetryQueue      $retry_queue      Retry queue.
	 * @param SyncLogger      $sync_logger      Sync logger.
	 */
	public function __construct(
		SiteSettings $site_settings,
		CredentialStore $credential_store,
		RetryQueue $retry_queue,
		SyncLogger $sync_logger
	) {
		$this->site_settings    = $site_settings;
		$this->credential_store = $credential_store;
		$this->retry_queue      = $retry_queue;
		$this->sync_logger      = $sync_logger;
	}

	/**
	 * Renders the Startup Public Hub Slug form inside the Connection tab.
	 */
	public function render_public_slug_card(): void {
		$settings = $this->site_settings->all();
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Public Hub Slug (Startup Plan & Public Surfaces)', 'xalantis' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'On the free Startup plan (without API keys), enter your Public Hub slug (from /o/{slug}) to enable the Support Widget, Status Badge, Job Openings, Calendar Bookings and Events.', 'xalantis' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>" />
				<input type="hidden" name="xalantis_tab" value="connection" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="xalantis-public-slug"><?php esc_html_e( 'Public Hub slug', 'xalantis' ); ?></label></th>
						<td>
							<input type="text" id="xalantis-public-slug" name="public_slug" class="regular-text code" value="<?php echo esc_attr( (string) $settings['public_slug'] ); ?>" placeholder="mon-entreprise" />
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Public Hub slug', 'xalantis' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders a requested secondary tab.
	 *
	 * @param string $tab Active tab slug.
	 */
	public function render_tab( string $tab ): void {
		switch ( $tab ) {
			case 'livechat':
				$this->render_livechat_tab();
				break;
			case 'forms':
				$this->render_forms_tab();
				break;
			case 'woocommerce':
				$this->render_woocommerce_tab();
				break;
			case 'blocks':
				$this->render_blocks_tab();
				break;
			case 'diagnostics':
				$this->render_diagnostics_tab();
				break;
		}
	}

	/**
	 * Renders the Live Chat ($xalantisChat) settings tab.
	 */
	private function render_livechat_tab(): void {
		$s           = $this->site_settings->all();
		$hmac_status = $this->credential_store->livechat_hmac_status();
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Live Chat Launcher (window.$xalantisChat)', 'xalantis' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Embeds your real-time Xalantis Service Desk & Esli AI chat launcher across your WordPress site. Works on all plans, including Startup.', 'xalantis' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>" />
				<input type="hidden" name="xalantis_tab" value="livechat" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable Live Chat', 'xalantis' ); ?></th>
						<td>
							<label><input type="checkbox" name="livechat_enabled" value="1" <?php checked( ! empty( $s['livechat_enabled'] ) ); ?> /> <?php esc_html_e( 'Display the floating Live Chat launcher on public pages', 'xalantis' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-lc-token"><?php esc_html_e( 'Website Token', 'xalantis' ); ?></label></th>
						<td>
							<input type="text" id="xalantis-lc-token" name="livechat_website_token" class="regular-text code" value="<?php echo esc_attr( (string) $s['livechat_website_token'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Found in Xalantis > Service Desk > Live Chat Widgets.', 'xalantis' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-lc-style"><?php esc_html_e( 'Launcher style & position', 'xalantis' ); ?></label></th>
						<td>
							<select id="xalantis-lc-style" name="livechat_style">
								<option value="bubble" <?php selected( 'bubble', $s['livechat_style'] ); ?>><?php esc_html_e( 'Round bubble', 'xalantis' ); ?></option>
								<option value="pill" <?php selected( 'pill', $s['livechat_style'] ); ?>><?php esc_html_e( 'Pill with label', 'xalantis' ); ?></option>
							</select>
							<select name="livechat_position" aria-label="<?php esc_attr_e( 'Position', 'xalantis' ); ?>">
								<option value="right" <?php selected( 'right', $s['livechat_position'] ); ?>><?php esc_html_e( 'Bottom right', 'xalantis' ); ?></option>
								<option value="left" <?php selected( 'left', $s['livechat_position'] ); ?>><?php esc_html_e( 'Bottom left', 'xalantis' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-lc-label"><?php esc_html_e( 'Pill label (optional)', 'xalantis' ); ?></label></th>
						<td><input type="text" id="xalantis-lc-label" name="livechat_label" class="regular-text" value="<?php echo esc_attr( (string) $s['livechat_label'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Authenticated visitors (HMAC)', 'xalantis' ); ?></th>
						<td>
							<label><input type="checkbox" name="livechat_identify_users" value="1" <?php checked( ! empty( $s['livechat_identify_users'] ) ); ?> /> <?php esc_html_e( 'Automatically identify logged-in WordPress & WooCommerce users', 'xalantis' ); ?></label>
							<p style="margin-top:8px">
								<input type="password" name="livechat_hmac_secret" class="regular-text code" autocomplete="off" placeholder="<?php echo CredentialStore::STATUS_STORED === $hmac_status ? '••••••••••••••••' : ''; ?>" aria-label="<?php esc_attr_e( 'Live Chat HMAC secret', 'xalantis' ); ?>" />
							</p>
							<?php if ( CredentialStore::STATUS_STORED === $hmac_status ) : ?>
								<label><input type="checkbox" name="clear_livechat_hmac_secret" value="1" /> <?php esc_html_e( 'Remove saved HMAC secret', 'xalantis' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cookie consent (GDPR)', 'xalantis' ); ?></th>
						<td>
							<label><input type="checkbox" name="livechat_respect_consent" value="1" <?php checked( ! empty( $s['livechat_respect_consent'] ) ); ?> /> <?php esc_html_e( 'Pause live visitor presence signal until WP Consent API statistics consent is granted', 'xalantis' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-lc-exclude"><?php esc_html_e( 'Excluded URL paths', 'xalantis' ); ?></label></th>
						<td>
							<textarea id="xalantis-lc-exclude" name="livechat_excluded_paths" rows="3" class="large-text code" placeholder="/checkout&#10;/mon-compte"><?php echo esc_textarea( (string) $s['livechat_excluded_paths'] ); ?></textarea>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Live Chat settings', 'xalantis' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the Forms, UTM Attribution & Third-Party Builders tab.
	 */
	private function render_forms_tab(): void {
		$s       = $this->site_settings->all();
		$enabled = is_array( $s['form_bridges_enabled'] ) ? $s['form_bridges_enabled'] : array();
		$labels  = array(
			'cf7'          => 'Contact Form 7',
			'wpforms'      => 'WPForms',
			'elementor'    => 'Elementor Pro Forms',
			'gravityforms' => 'Gravity Forms',
			'fluentforms'  => 'Fluent Forms',
		);
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Form Builders & Marketing Attribution', 'xalantis' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>" />
				<input type="hidden" name="xalantis_tab" value="forms" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'UTM & click-ID tracking', 'xalantis' ); ?></th>
						<td>
							<label><input type="checkbox" name="utm_tracking_enabled" value="1" <?php checked( ! empty( $s['utm_tracking_enabled'] ) ); ?> /> <?php esc_html_e( 'Capture utm_source, utm_medium, utm_campaign, gclid and fbclid in a cache-safe first-party cookie', 'xalantis' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connected form plugins', 'xalantis' ); ?></th>
						<td>
							<?php foreach ( $labels as $slug => $label ) : ?>
								<label style="display:block;margin-bottom:6px">
									<input type="checkbox" name="form_bridges_enabled[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $enabled, true ) ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-fb-dest"><?php esc_html_e( 'Submission destination', 'xalantis' ); ?></label></th>
						<td>
							<select id="xalantis-fb-dest" name="form_bridges_destination">
								<option value="crm" <?php selected( 'crm', $s['form_bridges_destination'] ); ?>><?php esc_html_e( 'CRM Contact / Lead', 'xalantis' ); ?></option>
								<option value="ticket" <?php selected( 'ticket', $s['form_bridges_destination'] ); ?>><?php esc_html_e( 'Service Desk Ticket', 'xalantis' ); ?></option>
								<option value="both" <?php selected( 'both', $s['form_bridges_destination'] ); ?>><?php esc_html_e( 'CRM Contact + Service Desk Ticket', 'xalantis' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-fb-pipe"><?php esc_html_e( 'CRM Pipeline & Stage UUIDs (optional)', 'xalantis' ); ?></label></th>
						<td>
							<input type="text" id="xalantis-fb-pipe" name="form_bridges_pipeline_uuid" class="regular-text code" placeholder="Pipeline UUID" value="<?php echo esc_attr( (string) $s['form_bridges_pipeline_uuid'] ); ?>" />
							<input type="text" name="form_bridges_stage_uuid" class="regular-text code" placeholder="Stage UUID" value="<?php echo esc_attr( (string) $s['form_bridges_stage_uuid'] ); ?>" aria-label="<?php esc_attr_e( 'Stage UUID', 'xalantis' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-fb-cat"><?php esc_html_e( 'Ticket Category UUID (optional)', 'xalantis' ); ?></label></th>
						<td><input type="text" id="xalantis-fb-cat" name="form_bridges_ticket_category_uuid" class="regular-text code" value="<?php echo esc_attr( (string) $s['form_bridges_ticket_category_uuid'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-fb-topic"><?php esc_html_e( 'Newsletter Topic UUID (optional)', 'xalantis' ); ?></label></th>
						<td><input type="text" id="xalantis-fb-topic" name="form_bridges_newsletter_topic_uuid" class="regular-text code" value="<?php echo esc_attr( (string) $s['form_bridges_newsletter_topic_uuid'] ); ?>" /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save form settings', 'xalantis' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the WooCommerce integration tab.
	 */
	private function render_woocommerce_tab(): void {
		$s = $this->site_settings->all();
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'WooCommerce Integration (CRM, SAV & Automations)', 'xalantis' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>" />
				<input type="hidden" name="xalantis_tab" value="woocommerce" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Customer & Order sync', 'xalantis' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:6px"><input type="checkbox" name="woocommerce_sync_customers" value="1" <?php checked( ! empty( $s['woocommerce_sync_customers'] ) ); ?> /> <?php esc_html_e( 'Sync WooCommerce customers and companies to Xalantis CRM', 'xalantis' ); ?></label>
							<label style="display:block"><input type="checkbox" name="woocommerce_sync_orders" value="1" <?php checked( ! empty( $s['woocommerce_sync_orders'] ) ); ?> /> <?php esc_html_e( 'Create CRM Deals on paid orders (specify Pipeline & Stage UUIDs below)', 'xalantis' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-wc-pipe"><?php esc_html_e( 'Order Deal Pipeline & Stage UUIDs', 'xalantis' ); ?></label></th>
						<td>
							<input type="text" id="xalantis-wc-pipe" name="woocommerce_pipeline_uuid" class="regular-text code" placeholder="Pipeline UUID" value="<?php echo esc_attr( (string) $s['woocommerce_pipeline_uuid'] ); ?>" />
							<input type="text" name="woocommerce_stage_uuid" class="regular-text code" placeholder="Stage UUID" value="<?php echo esc_attr( (string) $s['woocommerce_stage_uuid'] ); ?>" aria-label="<?php esc_attr_e( 'Stage UUID', 'xalantis' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout newsletter opt-in', 'xalantis' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:6px"><input type="checkbox" name="woocommerce_checkout_optin" value="1" <?php checked( ! empty( $s['woocommerce_checkout_optin'] ) ); ?> /> <?php esc_html_e( 'Display a double opt-in newsletter checkbox on checkout', 'xalantis' ); ?></label>
							<input type="text" name="woocommerce_checkout_topic_uuid" class="regular-text code" placeholder="Topic UUID (optional)" value="<?php echo esc_attr( (string) $s['woocommerce_checkout_topic_uuid'] ); ?>" aria-label="<?php esc_attr_e( 'Checkout Newsletter Topic UUID', 'xalantis' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'My Account SAV tickets', 'xalantis' ); ?></th>
						<td>
							<label><input type="checkbox" name="woocommerce_order_tickets" value="1" <?php checked( ! empty( $s['woocommerce_order_tickets'] ) ); ?> /> <?php esc_html_e( 'Allow customers to open a contextual Service Desk ticket from My Account > Orders', 'xalantis' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-wc-auto"><?php esc_html_e( 'Xalantis Automation Webhook URL', 'xalantis' ); ?></label></th>
						<td>
							<input type="url" id="xalantis-wc-auto" name="woocommerce_automation_webhook_url" class="large-text code" placeholder="https://xalantis.com/webhooks/automations/..." value="<?php echo esc_attr( (string) $s['woocommerce_automation_webhook_url'] ); ?>" />
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save WooCommerce settings', 'xalantis' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the catalog of all 9 Gutenberg blocks & 10 shortcodes.
	 */
	private function render_blocks_tab(): void {
		$items = array(
			array( __( 'Support Widget', 'xalantis' ), '[xalantis_support_widget locale="fr"]' ),
			array( __( 'Live Chat CTA Button', 'xalantis' ), '[xalantis_livechat_button label="Discuter avec nous"]' ),
			array( __( 'Newsletter (Double Opt-in)', 'xalantis' ), '[xalantis_newsletter show_name="1"]' ),
			array( __( 'Contact & Ticket Form', 'xalantis' ), '[xalantis_contact_form mode="both" newsletter_optin="1"]' ),
			array( __( 'Xalantis Form Embed', 'xalantis' ), '[xalantis_form slug="votre-formulaire"]' ),
			array( __( 'Calendar Booking / CRM Meeting', 'xalantis' ), '[xalantis_booking display="modal" meeting_slug="demo-30min"]' ),
			array( __( 'Job Openings (Schema.org)', 'xalantis' ), '[xalantis_jobs limit="10" schema="1"]' ),
			array( __( 'Knowledge Base & FAQ', 'xalantis' ), '[xalantis_kb show_search="1" schema="1"]' ),
			array( __( 'Service Status Badge', 'xalantis' ), '[xalantis_status_badge]' ),
			array( __( 'Prospect Events', 'xalantis' ), '[xalantis_events event_slug="salon-pme"]' ),
		);
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Gutenberg Blocks & Shortcodes', 'xalantis' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Search "Xalantis" in the Gutenberg Block Inserter (+) or paste any shortcode below.', 'xalantis' ); ?></p>
			<div class="xalantis-code-grid">
				<?php foreach ( $items as $item ) : ?>
					<div class="xalantis-code-box">
						<h3><?php echo esc_html( $item[0] ); ?></h3>
						<code><?php echo esc_html( $item[1] ); ?></code>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders Inbound Webhooks, Retry Queue actions and the 50-entry Sync Activity Log.
	 */
	private function render_diagnostics_tab(): void {
		$webhook_url = function_exists( 'rest_url' ) ? rest_url( 'xalantis/v1/webhooks' ) : home_url( '/wp-json/xalantis/v1/webhooks' );
		$wh_status   = $this->credential_store->webhook_secret_status();
		$pending     = $this->retry_queue->pending_count();
		$entries     = $this->sync_logger->entries();
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Inbound Webhooks (Real-Time Cache Invalidation)', 'xalantis' ); ?></h2>
			<p><?php esc_html_e( 'Endpoint URL to register in Xalantis > Settings > Developers > Webhooks:', 'xalantis' ); ?> <code><?php echo esc_html( $webhook_url ); ?></code></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SECRETS_ACTION ); ?>" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SECRETS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="xalantis-wh-secret"><?php esc_html_e( 'Webhook signing secret', 'xalantis' ); ?></label></th>
						<td>
							<input type="password" id="xalantis-wh-secret" name="webhook_secret" class="regular-text code" autocomplete="off" placeholder="<?php echo CredentialStore::STATUS_STORED === $wh_status ? '••••••••••••••••' : ''; ?>" />
						</td>
					</tr>
				</table>
				<div class="xalantis-admin-actions-row">
					<?php submit_button( __( 'Save webhook secret', 'xalantis' ), 'primary', 'submit', false ); ?>
					<?php if ( CredentialStore::STATUS_STORED === $wh_status ) : ?>
						<button type="submit" name="delete_webhook_secret" value="1" class="button"><?php esc_html_e( 'Remove secret', 'xalantis' ); ?></button>
					<?php endif; ?>
				</div>
			</form>
		</div>

		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Retry Queue & Cache Maintenance', 'xalantis' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: %d: number of pending retry items. */
					esc_html__( 'Pending items in retry queue: %d', 'xalantis' ),
					(int) $pending
				);
				?>
			</p>
			<div class="xalantis-admin-actions-row">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::FLUSH_QUEUE_ACTION ); ?>" />
					<?php wp_nonce_field( AdminActionsController::FLUSH_QUEUE_ACTION ); ?>
					<?php submit_button( __( 'Retry queued items now', 'xalantis' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::FLUSH_CACHE_ACTION ); ?>" />
					<?php wp_nonce_field( AdminActionsController::FLUSH_CACHE_ACTION ); ?>
					<?php submit_button( __( 'Purge cached transients', 'xalantis' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( array() !== $entries ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::CLEAR_LOGS_ACTION ); ?>" />
						<?php wp_nonce_field( AdminActionsController::CLEAR_LOGS_ACTION ); ?>
						<?php submit_button( __( 'Clear log', 'xalantis' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			</div>
		</div>

		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Recent Synchronisation Log', 'xalantis' ); ?></h2>
			<?php if ( array() === $entries ) : ?>
				<p class="description"><?php esc_html_e( 'No API or webhook events recorded yet.', 'xalantis' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Date (UTC)', 'xalantis' ); ?></th>
							<th><?php esc_html_e( 'Feature', 'xalantis' ); ?></th>
							<th><?php esc_html_e( 'Target', 'xalantis' ); ?></th>
							<th><?php esc_html_e( 'Status', 'xalantis' ); ?></th>
							<th><?php esc_html_e( 'HTTP', 'xalantis' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'xalantis' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<tr>
								<td><code><?php echo esc_html( $entry['occurred_at'] ); ?></code></td>
								<td><?php echo esc_html( $entry['feature'] ); ?></td>
								<td><code><?php echo esc_html( $entry['endpoint'] ); ?></code></td>
								<td><?php echo esc_html( $entry['outcome'] . ( null !== $entry['error_code'] ? ' (' . $entry['error_code'] . ')' : '' ) ); ?></td>
								<td><?php echo esc_html( (string) $entry['status_code'] ); ?></td>
								<td><?php echo esc_html( (string) $entry['attempts'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
