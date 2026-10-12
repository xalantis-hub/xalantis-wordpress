<?php
/**
 * Removes the plugin data when the plugin is deleted from the admin.
 *
 * Deactivation keeps the data; only deletion removes it.
 *
 * @package Xalantis
 */

use Xalantis\WordPress\Settings\CredentialStore;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $xalantis_site_id ) {
		switch_to_blog( (int) $xalantis_site_id );
		delete_option( CredentialStore::OPTION_NAME );
		restore_current_blog();
	}
} else {
	delete_option( CredentialStore::OPTION_NAME );
}
