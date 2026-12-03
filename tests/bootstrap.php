<?php
/**
 * Bootstrap of the unit test suite.
 *
 * @package Xalantis
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'XALANTIS_PLUGIN_VERSION', '0.0.0-test' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Doubles/WP_Error.php';
require_once __DIR__ . '/Doubles/WP_REST.php';
