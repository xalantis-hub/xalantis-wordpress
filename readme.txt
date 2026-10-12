=== Xalantis ===
Contributors: wazmine
Tags: helpdesk, crm, support widget, newsletter, contact form
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WordPress site to Xalantis: support widget, newsletter sign-ups and contact forms delivered to your Service Desk and CRM.

== Description ==

[Xalantis](https://xalantis.com) is a business platform for small and medium companies: CRM, Service Desk, contracts, projects, HR and more, on the same data.

This plugin connects your WordPress site to your Xalantis organisation.

This first version provides the secure connection to Xalantis:

* Paste an API key once in Settings > Xalantis.
* The key is encrypted in the database with the security keys of your site, never displayed again, and can be removed at any time.
* For stronger security, the key can instead be defined in wp-config.php.

Upcoming versions add the support widget, newsletter sign-ups with double opt-in, and contact forms delivered to your Service Desk or CRM.

== Installation ==

1. Install and activate the plugin.
2. In Xalantis, open Settings, Developers, API keys and create a key that only has the permissions this site needs.
3. In WordPress, open Settings > Xalantis and paste the key.

To keep the key out of the database, add this line to wp-config.php instead:

`define( 'XALANTIS_API_KEY', 'sk_live_...' );`

== Frequently Asked Questions ==

= Do I need a Xalantis account? =

Yes. The Startup plan is free. Create your organisation on [xalantis.com](https://xalantis.com).

= What happens if I change the security keys of my site? =

The saved API key can no longer be decrypted. The settings screen tells you so: paste the key again.

= What is removed when I delete the plugin? =

Deleting the plugin from the Plugins screen removes the saved API key. Deactivating it keeps the key.

== External services ==

This plugin connects to the Xalantis API, operated by Wazmine SARL, to deliver the information collected on your site to your Xalantis organisation.

* Service: Xalantis API, `https://xalantis.com/api/v1/`.
* When: only after a site administrator has saved an API key, and only when a plugin feature needs it.
* Data sent with every request: the API key of your organisation, and the address of your site and the plugin version in the User-Agent header.
* Data sent by each feature: in version 0.1.0, no feature sends visitor data yet. Each feature added later will be listed here with the data it sends.

Terms of use: https://xalantis.com/legal/cgu
Privacy policy: https://xalantis.com/legal/confidentialite

== Changelog ==

= 0.1.0 =
* Secure connection to Xalantis with an encrypted API key or a wp-config.php constant.
