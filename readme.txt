=== Xalantis ===
Contributors: wazmine
Tags: helpdesk, crm, live chat, woocommerce, newsletter
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WordPress & WooCommerce site to Xalantis: Live Chat, support widget, CRM forms, newsletter, bookings, jobs, FAQ and webhooks.

== Description ==

[Xalantis](https://xalantis.com) is an all-in-one business platform for SMEs: CRM, Service Desk & Esli AI, Knowledge Base, Calendar, HR & Recruitment, Marketing, Automations and more on unified data.

This official plugin connects your WordPress and WooCommerce site to your Xalantis organisation — both on the **free Startup plan** (public surfaces & Live Chat without an API key) and on **Pro / Enterprise plans** (authenticated REST API, CRM, Service Desk, WooCommerce & third-party form bridges).

= Key capabilities =

* **Live Chat & Esli AI (`window.$xalantisChat`)**: floating bubble or pill launcher (`/sdk/livechat.js`), server-side HMAC authentication for logged-in WordPress & WooCommerce users, WP Consent API (GDPR) integration, URL path exclusions and `[xalantis_livechat_button]` CTA shortcode.
* **9 Gutenberg dynamic blocks & 10 shortcodes** with visual InspectorControls:
  * Support Widget (`[xalantis_support_widget]` / `xalantis/support-widget`)
  * Live Chat CTA Button (`[xalantis_livechat_button]`)
  * Double Opt-in Newsletter (`[xalantis_newsletter]` / `xalantis/newsletter`)
  * Native Contact, CRM Lead & Support Ticket Form (`[xalantis_contact_form]` / `xalantis/contact-form`)
  * Xalantis Forms Embed + native Gutenberg URL paste oEmbed (`[xalantis_form]` / `xalantis/form`)
  * Calendar Booking & CRM Meeting Embed (`[xalantis_booking]` / `xalantis/booking`, inline or `<dialog>` modal)
  * Job Openings with `Schema.org/JobPosting` JSON-LD (`[xalantis_jobs]` / `xalantis/jobs`)
  * Knowledge Base & Live-Search FAQ with `Schema.org/FAQPage` JSON-LD (`[xalantis_kb]` / `xalantis/knowledge-base`)
  * Service Status Badge (`[xalantis_status_badge]` / `xalantis/status-badge`)
  * Prospect Events (`[xalantis_events]` / `xalantis/events`)
* **Third-party form bridges & UTM attribution**: zero-code sync from **Contact Form 7**, **WPForms**, **Elementor Pro Forms**, **Gravity Forms** and **Fluent Forms** to Xalantis CRM & Service Desk, enriched with first-party `utm_*` / `gclid` / `fbclid` attribution.
* **WooCommerce (HPOS-compatible)**: customer/company & paid order Deal sync to CRM, Xalantis Finance invoicing, payment recording (card, Mobile Money, SEPA wire, cash, cheque) & refund credit notes, checkout double opt-in newsletter checkbox, contextual SAV ticket form & accounting summary inside *My Account > Orders*, Live Chat customer attributes and Xalantis Automation webhook triggers.
* **Resilient architecture**: libsodium encryption at rest, async WP-Cron retry queue with exponential backoff (`429`/`5xx`/network errors), signed inbound webhooks (`POST /wp-json/xalantis/v1/webhooks` supporting HMAC v2 & v1), Site Health checks, GDPR personal data exporter/eraser, WP-CLI commands (`wp xalantis status|probe|retry|flush-cache`) and full French (`fr_FR`) localisation.

== Installation ==

1. Install and activate the plugin.
2. **Startup plan (no API key needed)**: open the **Xalantis** menu in WordPress, enter your Public Hub slug (from `/o/{slug}`) on the *Connection* tab, or paste your Live Chat *Website Token* on the *Live Chat* tab.
3. **Pro / Enterprise plans**: in Xalantis, open *Settings > Developers > API keys*, create a scoped key (`crm:collect`, `crm:write`, `tickets:write`, `knowledge:read`, `forms:read`) and paste it in the *Xalantis > Connection* tab (or define `XALANTIS_API_KEY` in `wp-config.php`).
4. Search **Xalantis** in the Gutenberg Block Inserter (`+`) or paste any shortcode from *Xalantis > Blocks & Shortcodes*.

To keep secrets in `wp-config.php`:

`define( 'XALANTIS_API_KEY', 'sk_live_...' );`
`define( 'XALANTIS_LIVECHAT_HMAC_SECRET', '...' );`
`define( 'XALANTIS_WEBHOOK_SECRET', '...' );`

== Frequently Asked Questions ==

= Can I use the plugin on the free Startup plan without API keys? =

Yes. Enter your Public Hub slug on the Connection tab and/or your Live Chat Website Token on the Live Chat tab to use Live Chat, the Support Widget, Status Badge, Job Openings, Calendar Bookings, Prospect Events and Xalantis Forms embeds without an API key. API-backed features (Newsletter API, native CRM/Ticket intake, third-party form bridges, Knowledge Base API and WooCommerce CRM sync) require an API key on a Pro or Enterprise plan.

= Does it work with full-page caching (WP Rocket, Cloudflare, LiteSpeed, Nginx)? =

Yes. Public forms submit via cache-immune REST endpoints (`/wp-json/xalantis/v1/newsletter` and `/wp-json/xalantis/v1/contact`) with Progressive Enhancement fallback, and UTM parameters are captured client-side without `Set-Cookie` headers on cached GET responses.

= What is removed when I delete the plugin? =

Deleting the plugin from the Plugins screen removes all saved encrypted secrets, plugin settings, queued retries, sync logs, scheduled cron hooks and cached transients across single-site and multisite installs.

== External services ==

This plugin connects to Xalantis (`https://xalantis.com`), operated by Wazmine SARL, only after an administrator configures a Public Hub slug, Live Chat Website Token, Automation webhook URL or API key:

* **REST API (`https://xalantis.com/api/v1/`)**: verifies your organisation (`GET /api/v1/connection`), delivers newsletter double opt-in requests (`POST /api/v1/marketing/subscription-requests`), creates CRM contacts/companies/deals (`POST /api/v1/crm/...`), creates support tickets (`POST /api/v1/tickets`) and fetches published Knowledge Base articles (`GET /api/v1/knowledge`).
* **Live Chat SDK (`https://xalantis.com/sdk/livechat.js`)**: loaded on public pages only when an administrator enables Live Chat and enters a Website Token. When enabled, logged-in user identifiers may be signed server-side via HMAC.
* **Public Hub & Forms embeds (`https://xalantis.com/o/{slug}/...` and `https://xalantis.com/f/{slug}/embed`)**: loads public status JSON (`/status/widget`), job feeds (`/careers/feed.json`) or iframes (`/support/widget`, `/book`, `/events`, `/f/{slug}/embed`) on pages where you place the corresponding block or shortcode.

Terms of use: https://xalantis.com/legal/cgu
Privacy policy: https://xalantis.com/legal/confidentialite

== Changelog ==

= 0.2.0 =
* Added Startup plan mode (Public Hub slug & Live Chat without API key).
* Added Live Chat (`window.$xalantisChat`) injector with server-side HMAC user authentication, WP Consent API integration and `[xalantis_livechat_button]`.
* Added 9 Gutenberg dynamic blocks with InspectorControls and 10 shortcodes: Support Widget, Newsletter, Contact/Ticket Form, Xalantis Forms (+ oEmbed), Bookings, Job Openings (`Schema.org/JobPosting`), Knowledge Base FAQ (`Schema.org/FAQPage` + live REST search), Status Badge and Events.
* Added cache-safe REST submission endpoints (`/wp-json/xalantis/v1/newsletter`, `/wp-json/xalantis/v1/contact`, `/wp-json/xalantis/v1/kb/search`) and first-party UTM / click-ID attribution.
* Added third-party form bridges for Contact Form 7, WPForms, Elementor Pro Forms, Gravity Forms and Fluent Forms.
* Added HPOS-compatible WooCommerce integration (CRM customer/company/deal sync, checkout double opt-in, My Account order support tickets, Live Chat attributes, Automation webhooks).
* Added async WP-Cron retry queue with exponential backoff, 50-entry sync log, signed inbound webhook receiver (`POST /wp-json/xalantis/v1/webhooks` supporting HMAC v2 & v1), tabbed Admin UI, Site Health checks, GDPR exporter/eraser, WP-CLI commands and complete `fr_FR` translations.
* Fixed API key validation flow so rejected (`401`/`403`) keys are never persisted and stale connection reports are cleared when switching keys.
* Fixed relative `_wp_http_referer` handling on newsletter submissions and enforced unique HTML IDs when rendering multiple forms per page.

= 0.1.0 =
* Initial foundation: encrypted API key storage, `GET /api/v1/connection` probe, `[xalantis_support_widget]` and `[xalantis_newsletter]`.
