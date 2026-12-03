<?php
/**
 * Clears cached Public Hub & Knowledge Base transients stored by Xalantis shortcodes/blocks.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Purges cached transients (status badge, job feed, Knowledge Base articles) when webhooks or admin actions run.
 */
final class TransientCacheCleaner {

	private const TRANSIENT_PREFIXES = array(
		'_transient_xalantis_status_',
		'_transient_timeout_xalantis_status_',
		'_transient_xalantis_jobs_',
		'_transient_timeout_xalantis_jobs_',
		'_transient_xalantis_kb_',
		'_transient_timeout_xalantis_kb_',
	);

	/**
	 * Deletes all cached Xalantis content transients on the current site.
	 *
	 * @param bool $include_webhook_idempotency Whether to also remove webhook idempotency keys (used on uninstall).
	 */
	public static function flush_all( bool $include_webhook_idempotency = false ): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) ) {
			return;
		}

		$prefixes = self::TRANSIENT_PREFIXES;
		if ( $include_webhook_idempotency ) {
			$prefixes[] = '_transient_xalantis_wh_';
			$prefixes[] = '_transient_timeout_xalantis_wh_';
		}

		foreach ( $prefixes as $prefix ) {
			$like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $prefix ) . '%' : $prefix . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk transient invalidation by prefix; WordPress core has no prefix-based delete_transient API.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		}

		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}
	}
}
