# Xalantis for WordPress

Official WordPress plugin for [Xalantis](https://xalantis.com). It connects a WordPress site to a Xalantis organisation so that the support widget, newsletter sign-ups and contact forms land directly in the Service Desk and the CRM.

The user-facing description, installation steps and data disclosure live in [`readme.txt`](readme.txt), the file published on WordPress.org.

## Status

`0.1.0` delivers the foundation: secure API key storage and the HTTP client. Product features (support widget, newsletter, contact forms) come next.

## Requirements

| Runtime | Minimum |
| --- | --- |
| WordPress | 6.4 |
| PHP | 7.4 |

The plugin ships **without runtime dependencies** and without a `vendor` directory, so it never conflicts with the Composer packages bundled by other plugins. Composer is only used for development tools.

## Architecture

```
xalantis.php                  Plugin header and bootstrap
uninstall.php                 Data removal when the plugin is deleted
assets/images/                Xalantis logo shown in the admin
src/
  autoload.php                PSR-4 autoloader (Xalantis\WordPress\)
  Plugin.php                  Composition root: services and hooks
  Admin/SettingsPage.php      Xalantis admin screen
  Admin/MenuIcon.php          Xalantis mark used as menu icon
  Http/ApiClient.php          Thin client over wp_remote_request()
  Http/ApiResult.php          Mapping of the Xalantis response envelope
  Security/SecretBox.php      libsodium encryption keyed by the site salts
  Settings/ApiBaseUrlResolver.php
  Settings/ApiKeyFormat.php
  Settings/CredentialStore.php
tests/                        PHPUnit + Brain Monkey, no WordPress install needed
```

### Security principles

- The API key is encrypted at rest, never echoed back, and the option is not autoloaded. A `XALANTIS_API_KEY` constant in `wp-config.php` takes precedence and keeps the key out of the database.
- HTTP redirects are never followed, so the key is never forwarded to another host.
- Every write sends an `Idempotency-Key`, as required by the Xalantis API.
- The API base URL cannot be changed from the admin. Developers override it with `XALANTIS_API_BASE_URL`; plain HTTP is accepted for local hosts only.
- Nothing secret belongs in this public repository.

## Development

```bash
composer install
composer check        # lint + static analysis + tests
composer lint:fix     # auto-fix coding standard issues
```

| Command | Tool |
| --- | --- |
| `composer lint` | PHP_CodeSniffer with WordPress Coding Standards and PHPCompatibilityWP (PHP 7.4+) |
| `composer analyse` | PHPStan level 8 with WordPress stubs |
| `composer test` | PHPUnit 9 + Brain Monkey |

To target a local Xalantis instance, add to `wp-config.php`:

```php
define( 'XALANTIS_API_BASE_URL', 'http://xalantis-application.test' );
```

## Release

1. Bump the version in `xalantis.php` (header and `XALANTIS_PLUGIN_VERSION`), `readme.txt` (`Stable tag` and changelog) and `CHANGELOG.md`.
2. Tag `vX.Y.Z` and push the tag.
3. The release workflow attaches `xalantis.zip` to the GitHub release (direct distribution) and, once the repository variable `WPORG_DEPLOY_ENABLED` is `true`, deploys to WordPress.org.

The distributed archive excludes everything listed in [`.distignore`](.distignore).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
