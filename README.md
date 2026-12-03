# Xalantis for WordPress & WooCommerce

Official WordPress & WooCommerce plugin for [Xalantis](https://xalantis.com). Connects any WordPress site to a Xalantis organisation across both **Startup** (free public surfaces & Live Chat without API keys) and **Pro / Enterprise** plans (authenticated REST API, CRM, Service Desk, Knowledge Base, Forms & WooCommerce).

The WordPress.org user documentation and external service disclosures live in [`readme.txt`](readme.txt).

## Capabilities (`0.2.0`)

- **Connection & Security**: libsodium encryption at rest (`XALANTIS_API_KEY`, `XALANTIS_LIVECHAT_HMAC_SECRET`, `XALANTIS_WEBHOOK_SECRET` constant overrides supported), live `GET /api/v1/connection` probing before key persistence, daily background refresh, API key expiry warnings, and Startup Public Hub slug mode.
- **Live Chat & Esli AI (`window.$xalantisChat`)**: deferred `/sdk/livechat.js` loader, server-side HMAC visitor verification, WP Consent API (`statistics`) integration, path exclusions, and `[xalantis_livechat_button]`.
- **9 Gutenberg Dynamic Blocks & 10 Shortcodes**:
  - `xalantis/support-widget` / `[xalantis_support_widget]`
  - `xalantis/newsletter` / `[xalantis_newsletter]` (cache-safe REST + `admin-post.php` fallback)
  - `xalantis/contact-form` / `[xalantis_contact_form]` (CRM Lead, Service Desk Ticket, or both + optional double opt-in)
  - `xalantis/form` / `[xalantis_form]` + native `/f/{slug}` Gutenberg URL paste (`oEmbed`)
  - `xalantis/booking` / `[xalantis_booking]` (inline iframe or accessible `<dialog>` modal)
  - `xalantis/jobs` / `[xalantis_jobs]` (`/o/{slug}/careers/feed.json` + `Schema.org/JobPosting` JSON-LD)
  - `xalantis/knowledge-base` / `[xalantis_kb]` (`/api/v1/knowledge` + live REST search + `Schema.org/FAQPage` JSON-LD)
  - `xalantis/status-badge` / `[xalantis_status_badge]` (`/o/{slug}/status/widget` cached indicator)
  - `xalantis/events` / `[xalantis_events]`
- **Form Builders & UTM Attribution**: native bridges for **Contact Form 7**, **WPForms**, **Elementor Pro Forms**, **Gravity Forms**, and **Fluent Forms**, with cache-safe first-party `utm_*` / `gclid` / `fbclid` capture.
- **WooCommerce (HPOS)**: customer/company & paid order Deal sync, checkout double opt-in, contextual SAV ticket creation from *My Account > Orders*, Live Chat customer attributes, and Xalantis Automation inbound webhook dispatch.
- **Operations & Compliance**: exponential-backoff WP-Cron Retry Queue, 50-entry Sync Log, signed Inbound Webhooks (`POST /wp-json/xalantis/v1/webhooks`, HMAC v2 timestamped & v1), Site Health checks, GDPR exporter/eraser, WP-CLI (`wp xalantis status|probe|retry|flush-cache`), and complete `fr_FR` localisation (`.pot`, `.po`, `.mo`, `.l10n.php`).

## Requirements

| Runtime | Minimum |
| --- | --- |
| WordPress | 6.4 |
| PHP | 7.4 |

Ships **zero runtime Composer dependencies** (custom PSR-4 autoloader in `src/autoload.php`).

## Development & Quality Checks

```bash
composer install
composer check        # PHPCS (WPCS + PHPCompatibilityWP 7.4+) + PHPStan Level 8 + PHPUnit
composer lint:fix     # Auto-fix coding standard issues
bin/build-zip.sh      # Build distributable build/xalantis.zip
bin/dev-server.sh     # Launch disposable WordPress Playground on http://127.0.0.1:9400
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
