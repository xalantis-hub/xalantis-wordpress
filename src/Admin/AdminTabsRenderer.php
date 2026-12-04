<?php
/**
 * Renders the tabbed panels of the Xalantis WordPress administration screen.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

use Xalantis\WordPress\Connection\ConnectionProbe;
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
	 * Optional connection probe for scope readiness hints.
	 *
	 * @var ConnectionProbe|null
	 */
	private ?ConnectionProbe $connection_probe;

	/**
	 * Builds the tab renderer.
	 *
	 * @param SiteSettings         $site_settings    Site settings.
	 * @param CredentialStore      $credential_store Credential store.
	 * @param RetryQueue           $retry_queue      Retry queue.
	 * @param SyncLogger           $sync_logger      Sync logger.
	 * @param ConnectionProbe|null $connection_probe Optional connection probe.
	 */
	public function __construct(
		SiteSettings $site_settings,
		CredentialStore $credential_store,
		RetryQueue $retry_queue,
		SyncLogger $sync_logger,
		?ConnectionProbe $connection_probe = null
	) {
		$this->site_settings    = $site_settings;
		$this->credential_store = $credential_store;
		$this->retry_queue      = $retry_queue;
		$this->sync_logger      = $sync_logger;
		$this->connection_probe = $connection_probe;
	}

	/**
	 * Renders a welcoming overview banner on the Connection tab when the site is not connected yet.
	 *
	 * @param string $about_url Admin URL of the About & Contact tab.
	 */
	public function render_welcome_banner( string $about_url ): void {
		?>
		<div class="xalantis-admin-card xalantis-welcome-card">
			<h2><?php esc_html_e( 'What is Xalantis?', 'xalantis' ); ?></h2>
			<p>
				<?php esc_html_e( 'Xalantis is the all-in-one business platform for SMEs and growing teams: CRM & Sales, Finance (Invoicing, Treasury & Credit Notes), Omnichannel Service Desk & Esli AI Live Chat, Forms, Calendar Bookings, HR & Recruitment and Automations on unified data.', 'xalantis' ); ?>
			</p>
			<div class="xalantis-admin-actions-row">
				<a href="<?php echo esc_url( SettingsPage::WEBSITE_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Discover Xalantis (xalantis.com)', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( SettingsPage::PRICING_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Plans & free Startup tier', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( SettingsPage::CONTACT_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Contact our team', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( $about_url ); ?>" class="button button-link"><?php esc_html_e( 'Learn more about this plugin →', 'xalantis' ); ?></a>
			</div>
		</div>
		<?php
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
			case 'about':
				$this->render_about_tab();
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
							<p class="description"><?php esc_html_e( 'Found in Xalantis > Service Desk > Live Chat Widgets. Appearance (bubble or pill, colours, position, welcome message and business hours) is configured directly in Xalantis.', 'xalantis' ); ?></p>
						</td>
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
		$s      = $this->site_settings->all();
		$report = null !== $this->connection_probe ? $this->connection_probe->stored_report() : null;
		?>
		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'WooCommerce Integration (CRM, Finance, SAV & Automations)', 'xalantis' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>" />
				<input type="hidden" name="xalantis_tab" value="woocommerce" />
				<?php wp_nonce_field( AdminActionsController::SAVE_SETTINGS_ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Customer & Order sync (CRM)', 'xalantis' ); ?></th>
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
						<th scope="row"><?php esc_html_e( 'Xalantis Finance (Invoices, Payments & Refunds)', 'xalantis' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:6px">
								<input type="checkbox" name="woocommerce_sync_finance" value="1" <?php checked( ! empty( $s['woocommerce_sync_finance'] ) ); ?> />
								<?php esc_html_e( 'Automatically issue invoices, record payments and generate credit notes on WooCommerce refunds', 'xalantis' ); ?>
							</label>
							<?php if ( null !== $report ) : ?>
								<p class="description">
									<?php if ( $report->is_finance_sync_ready() ) : ?>
										<span class="xalantis-badge xalantis-badge-ok"><?php esc_html_e( 'Ready', 'xalantis' ); ?></span>
										<?php esc_html_e( 'Finance module and scopes (finance:invoices:write, finance:payments:write) are active.', 'xalantis' ); ?>
									<?php else : ?>
										<span class="xalantis-badge xalantis-badge-warn"><?php esc_html_e( 'Scopes required', 'xalantis' ); ?></span>
										<?php esc_html_e( 'Enable the Finance module and grant finance:invoices:write + finance:payments:write on your API key in Xalantis.', 'xalantis' ); ?>
									<?php endif; ?>
								</p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Requires an API key with the finance:invoices:write and finance:payments:write scopes.', 'xalantis' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-wc-fin-method"><?php esc_html_e( 'Fallback Finance payment method', 'xalantis' ); ?></label></th>
						<td>
							<select id="xalantis-wc-fin-method" name="woocommerce_finance_payment_method">
								<option value="card" <?php selected( 'card', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Bank card (Stripe, PayPal, Paystack…)', 'xalantis' ); ?></option>
								<option value="mobile_money" <?php selected( 'mobile_money', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Mobile Money (Wave, Orange, MTN, Moov…)', 'xalantis' ); ?></option>
								<option value="bank_transfer" <?php selected( 'bank_transfer', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Bank transfer (SEPA / Wire)', 'xalantis' ); ?></option>
								<option value="cash" <?php selected( 'cash', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Cash / Cash on delivery', 'xalantis' ); ?></option>
								<option value="cheque" <?php selected( 'cheque', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Cheque', 'xalantis' ); ?></option>
								<option value="other" <?php selected( 'other', $s['woocommerce_finance_payment_method'] ); ?>><?php esc_html_e( 'Other', 'xalantis' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Standard gateways (Stripe, PayPal, Wave, Orange Money, COD, BACS, Cheque) are mapped automatically; this fallback applies to custom gateways.', 'xalantis' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-wc-fin-tax"><?php esc_html_e( 'Tax regime / FNE tax code (optional)', 'xalantis' ); ?></label></th>
						<td>
							<select id="xalantis-wc-fin-tax" name="woocommerce_finance_tax_code">
								<option value="" <?php selected( '', $s['woocommerce_finance_tax_code'] ); ?>><?php esc_html_e( 'Automatic (use WooCommerce tax rates without FNE code)', 'xalantis' ); ?></option>
								<option value="TVA" <?php selected( 'TVA', $s['woocommerce_finance_tax_code'] ); ?>><?php esc_html_e( 'TVA — Standard rate', 'xalantis' ); ?></option>
								<option value="TVAB" <?php selected( 'TVAB', $s['woocommerce_finance_tax_code'] ); ?>><?php esc_html_e( 'TVAB — Reduced rate', 'xalantis' ); ?></option>
								<option value="TVAC" <?php selected( 'TVAC', $s['woocommerce_finance_tax_code'] ); ?>><?php esc_html_e( 'TVAC — Conventional exemption (0%)', 'xalantis' ); ?></option>
								<option value="TVAD" <?php selected( 'TVAD', $s['woocommerce_finance_tax_code'] ); ?>><?php esc_html_e( 'TVAD — Statutory exemption (0%, TEE / RME)', 'xalantis' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="xalantis-wc-fin-wallet"><?php esc_html_e( 'Treasury Wallet Sub-Account UUID (optional)', 'xalantis' ); ?></label></th>
						<td>
							<input type="text" id="xalantis-wc-fin-wallet" name="woocommerce_finance_wallet_uuid" class="regular-text code" placeholder="Wallet sub-account UUID" value="<?php echo esc_attr( (string) $s['woocommerce_finance_wallet_uuid'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave blank to use your organisation’s default treasury account in Xalantis Finance.', 'xalantis' ); ?></p>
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

	/**
	 * Renders the About Xalantis, Getting Started & Official Contact / Support tab.
	 */
	private function render_about_tab(): void {
		$pillars = array(
			array(
				__( 'Real-Time Live Chat & Esli AI', 'xalantis' ),
				__( 'Embed your Service Desk chat launcher across WordPress, automatically authenticate logged-in members and WooCommerce buyers via HMAC, and answer visitors 24/7 with Esli AI.', 'xalantis' ),
			),
			array(
				__( 'CRM, Forms & UTM Attribution', 'xalantis' ),
				__( 'Capture contacts, companies, deals and double opt-in newsletter sign-ups from native blocks or Contact Form 7, WPForms, Elementor, Gravity Forms and Fluent Forms.', 'xalantis' ),
			),
			array(
				__( 'Xalantis Finance for WooCommerce', 'xalantis' ),
				__( 'Automatically issue compliant invoices, record card / Mobile Money / SEPA / cash payments and generate credit notes on partial or full WooCommerce refunds with zero centime drift.', 'xalantis' ),
			),
			array(
				__( 'Service Desk, SAV & SEO FAQ', 'xalantis' ),
				__( 'Let customers open order-linked SAV tickets from My Account > Orders and publish a searchable Knowledge Base enriched with Schema.org/FAQPage structured data.', 'xalantis' ),
			),
			array(
				__( 'Bookings, Careers & Events', 'xalantis' ),
				__( 'Publish your Calendar meeting links (inline or modal), job openings (Schema.org/JobPosting), dynamic Xalantis Forms and prospect events with 9 Gutenberg blocks.', 'xalantis' ),
			),
			array(
				__( 'Startup Free Tier & Pro API', 'xalantis' ),
				__( 'Start for free on the Startup plan using your Public Hub slug and Live Chat token without an API key, or connect a scoped API key on Pro & Enterprise plans.', 'xalantis' ),
			),
		);

		$resources = array(
			array(
				__( 'Official Xalantis Website', 'xalantis' ),
				__( 'Explore all Xalantis modules (CRM, Finance, Service Desk, HR, Projects, Contracts, Automations) and create your organisation.', 'xalantis' ),
				SettingsPage::WEBSITE_URL,
				'xalantis.com',
			),
			array(
				__( 'WordPress & WooCommerce Guide', 'xalantis' ),
				__( 'Step-by-step setup documentation for Gutenberg blocks, Live Chat HMAC, form bridges, WooCommerce Finance and webhooks.', 'xalantis' ),
				SettingsPage::DOCS_URL,
				'xalantis.com/products/integrations/wordpress',
			),
			array(
				__( 'Contact Sales & Customer Support', 'xalantis' ),
				__( 'Need a personalised walkthrough, migration assistance or technical help? Reach out directly to the Xalantis team.', 'xalantis' ),
				SettingsPage::CONTACT_URL,
				'xalantis.com/contact',
			),
			array(
				__( 'Help Center & Knowledge Base', 'xalantis' ),
				__( 'Browse guides, tutorials and answers to common questions across every Xalantis workspace module.', 'xalantis' ),
				SettingsPage::HELP_URL,
				'xalantis.com/help',
			),
			array(
				__( 'Plans, Pricing & Startup Program', 'xalantis' ),
				__( 'Compare the free Startup plan with Pro and Enterprise tiers, or apply to the Xalantis Startups & Incubators program.', 'xalantis' ),
				SettingsPage::PRICING_URL,
				'xalantis.com/pricing',
			),
			array(
				__( 'REST API & Developer Portal', 'xalantis' ),
				__( 'Inspect API v1 scopes, idempotency guarantees, HMAC webhook signatures and SDK resources.', 'xalantis' ),
				SettingsPage::DEVELOPERS_URL,
				'xalantis.com/developers',
			),
		);
		?>
		<div class="xalantis-admin-card xalantis-about-hero">
			<h2><?php esc_html_e( 'Xalantis — The All-in-One Operating System for Modern Businesses', 'xalantis' ); ?></h2>
			<p class="xalantis-about-lead">
				<?php esc_html_e( 'Developed by Wazmine, Xalantis unifies your CRM, Invoicing & Treasury (Finance), Omnichannel Service Desk, Esli AI Copilot, Forms, Bookings, HR & Recruitment, Projects and Automations in one sovereign workspace — seamlessly connected to your WordPress site and WooCommerce store.', 'xalantis' ); ?>
			</p>
			<div class="xalantis-admin-actions-row">
				<a href="<?php echo esc_url( SettingsPage::WEBSITE_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Visit xalantis.com', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( SettingsPage::CONTACT_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Contact us / Request a demo', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( SettingsPage::DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Read the WordPress guide', 'xalantis' ); ?> ↗</a>
				<a href="<?php echo esc_url( SettingsPage::PRICING_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Compare plans', 'xalantis' ); ?> ↗</a>
			</div>
		</div>

		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'What Xalantis brings to WordPress & WooCommerce', 'xalantis' ); ?></h2>
			<div class="xalantis-code-grid">
				<?php foreach ( $pillars as $pillar ) : ?>
					<div class="xalantis-code-box">
						<h3><?php echo esc_html( $pillar[0] ); ?></h3>
						<p class="description"><?php echo esc_html( $pillar[1] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="xalantis-admin-card">
			<h2><?php esc_html_e( 'Official Links, Documentation & Contact', 'xalantis' ); ?></h2>
			<div class="xalantis-code-grid">
				<?php foreach ( $resources as $res ) : ?>
					<div class="xalantis-code-box xalantis-resource-box">
						<h3>
							<a href="<?php echo esc_url( $res[2] ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( $res[0] ); ?> ↗
							</a>
						</h3>
						<p class="description"><?php echo esc_html( $res[1] ); ?></p>
						<code><?php echo esc_html( $res[3] ); ?></code>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
