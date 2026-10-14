=== Xalantis ===
Contributors: wazmine
Tags: helpdesk, crm, support widget, newsletter, contact form
Requires at least: 6.4
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WordPress site to Xalantis: support widget, newsletter sign-ups and contact forms delivered to your Service Desk and CRM.

== Description ==

[Xalantis](https://xalantis.com) is a business platform for small and medium companies: CRM, Service Desk, contracts, projects, HR and more, on the same data.

This plugin connects your WordPress site to your Xalantis organisation.

This version provides:

* **Verified connection to Xalantis**: paste an API key once in the Xalantis menu (or define `XALANTIS_API_KEY` in `wp-config.php`). The plugin verifies the key against your organisation, checks active modules, scopes and allowed origins, and encrypts the key in the database with your site security keys.
* **Support widget (`[xalantis_support_widget]` / `xalantis/support-widget`)**: embed the public support widget of your Xalantis Service Desk on any page or post once your WordPress site origin is authorised in Xalantis.
* **Newsletter sign-up with double opt-in (`[xalantis_newsletter]` / `xalantis/newsletter`)**: collect newsletter subscription requests delivered to your Xalantis CRM (`crm:collect` scope) with built-in honeypot protection and confirmation emails handled by Xalantis.

== Installation ==

1. Install and activate the plugin.
2. In Xalantis, open Settings, Developers, API keys and create a key that only has the permissions this site needs (for example `crm:collect` for newsletter sign-ups).
3. In WordPress, open the Xalantis menu and paste the key. The plugin automatically tests the connection and displays the readiness of each feature.
4. Add the `[xalantis_support_widget]` or `[xalantis_newsletter]` shortcodes (or the Xalantis blocks in the block editor) to your pages.

To keep the key out of the database, add this line to wp-config.php instead:

`define( 'XALANTIS_API_KEY', 'sk_live_...' );`

== Frequently Asked Questions ==

= Do I need a Xalantis account? =

Yes. The Startup plan is free. Create your organisation on [xalantis.com](https://xalantis.com).

= What happens if I change the security keys of my site? =

The saved API key can no longer be decrypted. The settings screen tells you so: paste the key again.

= What is removed when I delete the plugin? =

Deleting the plugin from the Plugins screen removes the saved API key and the cached connection report. Deactivating it keeps them.

== External services ==

This plugin connects to the Xalantis API, operated by Wazmine SARL, to verify your organisation connection and deliver the information collected on your site to your Xalantis organisation.

* Service: Xalantis API, `https://xalantis.com/api/v1/`.
* When: only after a site administrator has configured an API key, and only when an administrator tests the connection or a visitor uses a Xalantis feature on the site.
* Data sent with every API request: the API key of your organisation, and the address of your site and the plugin version in the User-Agent header.
* Connection verification (`GET /api/v1/connection`): sends the origin (`scheme://host[:port]`) of your WordPress site when an administrator saves or tests the API key in the WordPress admin.
* Support widget (`[xalantis_support_widget]`): embeds an `<iframe>` loaded from your Xalantis organisation widget URL (`https://xalantis.com/widget/support/...`) on pages where you place the shortcode or block. Visitors who interact with the iframe communicate directly with Xalantis.
* Newsletter sign-up (`[xalantis_newsletter]`): sends the email address entered by the visitor (`POST /api/v1/marketing/subscription-requests`) when they submit the newsletter form so Xalantis can send the double opt-in confirmation email.

Terms of use: https://xalantis.com/legal/cgu
Privacy policy: https://xalantis.com/legal/confidentialite

== Changelog ==

= 0.1.0 =
* Secure connection to Xalantis with an encrypted API key or a wp-config.php constant.
* Live connection probe (`GET /api/v1/connection`) displaying organisation details, active modules, scopes and origin allowlist readiness.
* Support widget shortcode (`[xalantis_support_widget]`) and block (`xalantis/support-widget`).
* Double opt-in newsletter sign-up shortcode (`[xalantis_newsletter]`) and block (`xalantis/newsletter`).
