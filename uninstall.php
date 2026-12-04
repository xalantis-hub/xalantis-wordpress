<?php
/**
 * Removes the plugin data when the plugin is deleted from the admin.
 *
 * Deactivation keeps the data; only deletion removes it.
 *
 * @package Xalantis
 */

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Integrations\WooCommerceFinanceSyncService;
use Xalantis\WordPress\Logging\SyncLogger;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\CredentialStore;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\TransientCacheCleaner;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

$xalantis_option_names = array(
	CredentialStore::OPTION_NAME,
	CredentialStore::LIVECHAT_HMAC_OPTION_NAME,
	CredentialStore::WEBHOOK_SECRET_OPTION_NAME,
	ConnectionProbe::OPTION_NAME,
	SiteSettings::OPTION_NAME,
	RetryQueue::OPTION_NAME,
	SyncLogger::OPTION_NAME,
);

$xalantis_cron_hooks = array(
	ConnectionProbe::CRON_HOOK,
	RetryQueue::CRON_HOOK,
	WooCommerceFinanceSyncService::RETRY_ORDER_CRON_HOOK,
);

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
			$xalantis_blog_id = (int) $xalantis_site_id;

			foreach ( $xalantis_option_names as $xalantis_option_name ) {
				delete_blog_option( $xalantis_blog_id, $xalantis_option_name );
			}

			if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
				switch_to_blog( $xalantis_blog_id );

				if ( function_exists( 'wp_unschedule_hook' ) ) {
					foreach ( $xalantis_cron_hooks as $xalantis_cron_hook ) {
						wp_unschedule_hook( $xalantis_cron_hook );
					}
				} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
					foreach ( $xalantis_cron_hooks as $xalantis_cron_hook ) {
						wp_clear_scheduled_hook( $xalantis_cron_hook );
					}
				}

				TransientCacheCleaner::flush_all( true );
				restore_current_blog();
			}
		}

		$xalantis_batch_count = count( $xalantis_site_ids );
		$xalantis_offset     += $xalantis_batch_size;
	} while ( $xalantis_batch_count === $xalantis_batch_size );
} else {
	foreach ( $xalantis_option_names as $xalantis_option_name ) {
		delete_option( $xalantis_option_name );
	}

	if ( function_exists( 'wp_unschedule_hook' ) ) {
		foreach ( $xalantis_cron_hooks as $xalantis_cron_hook ) {
			wp_unschedule_hook( $xalantis_cron_hook );
		}
	} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		foreach ( $xalantis_cron_hooks as $xalantis_cron_hook ) {
			wp_clear_scheduled_hook( $xalantis_cron_hook );
		}
	}

	TransientCacheCleaner::flush_all( true );
}
