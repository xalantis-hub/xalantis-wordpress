# Changelog

All notable changes to this plugin are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 0.1.0 — Unreleased

### Added

- Plugin bootstrap with a PSR-4 autoloader and no runtime dependencies.
- Top-level Xalantis admin screen, branded with the Xalantis logo, to save or remove an API key, protected by capability checks and nonces.
- API key encryption at rest with libsodium, keyed by the site salts; `XALANTIS_API_KEY` constant support.
- HTTP client over the WordPress HTTP API, mapping the Xalantis response envelope (`204 No Content`, `3xx` redirect protection, validation `details`) and typed error codes.
- Live connection probe (`GET /api/v1/connection?origin=...`) with admin readiness overview for organisation details, API key scopes, active modules and support widget origin allowlist.
- Public support widget integration via the `[xalantis_support_widget]` shortcode and `xalantis/support-widget` dynamic block.
- Double opt-in newsletter sign-up integration (`POST /api/v1/marketing/subscription-requests`) via the `[xalantis_newsletter]` shortcode and `xalantis/newsletter` dynamic block with nonce, honeypot and idempotency key support.
- Developer override of the API base URL with `XALANTIS_API_BASE_URL`, plain HTTP limited to local hosts.
- Data removal on plugin deletion, multisite pagination included.
- Tooling: WordPress Coding Standards, PHPCompatibilityWP, PHPStan level 8, PHPUnit with Brain Monkey, CI and release workflows.
