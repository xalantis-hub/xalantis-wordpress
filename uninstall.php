<?php
/**
 * Removes the plugin data when the plugin is deleted from the admin.
 *
 * Deactivation keeps the data; only deletion removes it.
 *
 * @package Xalantis
 */

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Settings\CredentialStore;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

if ( is_multisite() ) {
	$xalantis_offset     = 0;
	$xalantis_batch_size = 100;

	do {
		$xalantis_site_ids = get_sites(
			array(
				'fields'        => 'ids',
				'number'        => $xalantis_batch_size,
				'offset'        => $xalantis_offset,
				'no_found_rows' => true,
			)
		);

		foreach ( $xalantis_site_ids as $xalantis_site_id ) {
			delete_blog_option( (int) $xalantis_site_id, CredentialStore::OPTION_NAME );
			delete_blog_option( (int) $xalantis_site_id, ConnectionProbe::OPTION_NAME );
		}

		$xalantis_batch_count = count( $xalantis_site_ids );
		$xalantis_offset     += $xalantis_batch_size;
	} while ( $xalantis_batch_count === $xalantis_batch_size );
} else {
	delete_option( CredentialStore::OPTION_NAME );
	delete_option( ConnectionProbe::OPTION_NAME );
}
