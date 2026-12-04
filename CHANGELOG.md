# Changelog

All notable changes to this plugin are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 0.2.0 — 2026-12-04

### Added

- **Startup plan mode**: configure a Public Hub slug (`/o/{slug}`) and/or Live Chat Website Token without requiring a Pro/Enterprise API key.
- **Live Chat & Esli AI (`window.$xalantisChat`)**: official `/sdk/livechat.js` loader respecting remote inbox `widget_enabled` activation, server-side HMAC authentication for logged-in WordPress/WooCommerce users, WP Consent API integration, URL path exclusions and `[xalantis_livechat_button]`.
- **9 Gutenberg dynamic blocks & 10 shortcodes** with visual `InspectorControls`: `xalantis/support-widget`, `xalantis/newsletter`, `xalantis/contact-form`, `xalantis/form` (+ oEmbed handler for `/f/{slug}` URLs), `xalantis/booking` (inline & `<dialog>` modal), `xalantis/jobs` (`Schema.org/JobPosting` JSON-LD), `xalantis/knowledge-base` (`Schema.org/FAQPage` JSON-LD + live search), `xalantis/status-badge` and `xalantis/events`.
- **Cache-safe REST endpoints & UTM attribution**: `POST /wp-json/xalantis/v1/newsletter`, `POST /wp-json/xalantis/v1/contact`, `GET /wp-json/xalantis/v1/kb/search` and client-side first-party UTM / click-ID capture compatible with full-page caches.
- **Third-party form bridges**: automatic CRM lead & Service Desk ticket intake from Contact Form 7, WPForms, Elementor Pro Forms, Gravity Forms and Fluent Forms.
- **WooCommerce integration (HPOS-compatible) & Xalantis Finance**: customer/company & order Deal sync to CRM, automatic **Xalantis Finance** invoice issuance (`on-hold` for SEPA wire / cheque, `processing` / `completed` for instant & COD orders), payment settlement recording (card, Mobile Money, SEPA wire, cash, cheque), partial/full refund credit notes (`AV-…`), order metabox & manual resync action, checkout double opt-in checkbox, accounting summary & contextual SAV ticket form in *My Account > Orders*, Live Chat customer attributes and Xalantis Automation webhook triggers.
- **About & Contact admin screen & Plugins screen metadata**: dedicated *About & Contact* tab, top header quick links (`xalantis.com`, integration guide, help center, contact) and `plugins.php` action/row meta links.
- **Resilience, Webhooks, Operations & Multilingual (9 Languages)**: WP-Cron exponential-backoff retry queue (`RetryQueue`), 50-entry diagnostic sync log (`SyncLogger`), signed inbound webhook endpoint (`POST /wp-json/xalantis/v1/webhooks` with HMAC v2 replay guard & v1), WordPress Site Health integration, GDPR personal data exporter/eraser, WP-CLI commands (`wp xalantis status|probe|retry|flush-cache`), `wpml-config.xml` + RTL CSS support, and complete PHP + Gutenberg block translations (`.pot`, `.po`, `.mo`, `.l10n.php`, JED `.json`) in **9 languages** (`en_US`, `fr_FR`, `es_ES`, `de_DE`, `pt_PT`, `pt_BR`, `it_IT`, `nl_NL`, `ar`) with regional locale fallbacks.

### Fixed

- Probed candidate API keys *before* persisting so rejected (`401`/`403`) keys never overwrite a working key, and cleared stale `ConnectionReport` snapshots when switching keys during upstream `5xx`/network errors.
- Normalized relative `_wp_http_referer` values into absolute URLs before calling `POST /api/v1/marketing/subscription-requests` (fixing `422` validation errors when `Referer` headers are stripped).
- Generated unique HTML `id` attributes per form instance when multiple Xalantis forms appear on the same page, and gated `[xalantis_newsletter]` rendering on `ConnectionReport::is_newsletter_ready()`.
- Defaulted `[xalantis_support_widget]` `locale` parameter to the active WordPress 2-letter language code when omitted.
- Resolved all WordPress.org Plugin Check 2.2.0 static analysis findings (`Tested up to: 7.1`, inline `wp_verify_nonce()` conditionals, inline `wp_json_encode()` JSON-LD escaping, `UrlNormalizer` fallback URL, and automatic WP 6.4+ textdomain loading).

## 0.1.0

### Added

- Initial plugin bootstrap with PSR-4 autoloader, libsodium secret encryption, `GET /api/v1/connection` probe, `[xalantis_support_widget]` and `[xalantis_newsletter]`.
