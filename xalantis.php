<?php
/**
 * Plugin Name:       Xalantis
 * Plugin URI:        https://xalantis.com/products/integrations/wordpress
 * Description:       Connect your WordPress & WooCommerce site to Xalantis: Live Chat, support widget, CRM forms, Finance invoicing, bookings, jobs & FAQ.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Wazmine
 * Author URI:        https://xalantis.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       xalantis
 * Domain Path:       /languages
 *
 * @package Xalantis
 */

defined( 'ABSPATH' ) || exit;

define( 'XALANTIS_PLUGIN_VERSION', '0.2.0' );
define( 'XALANTIS_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/src/autoload.php';

\Xalantis\WordPress\Plugin::boot( __FILE__ );
