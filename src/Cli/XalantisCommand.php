<?php
/**
 * WP-CLI commands for Xalantis (wp xalantis status | probe | retry | flush-cache).
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Cli;

use WP_CLI;
use Xalantis\WordPress\Plugin;
use Xalantis\WordPress\Support\TransientCacheCleaner;

defined( 'ABSPATH' ) || exit;

/**
 * Provides administrative WP-CLI subcommands for DevOps and automated deployments.
 */
final class XalantisCommand {

	/**
	 * Registers the wp xalantis command family when running under WP-CLI.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) || ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		WP_CLI::add_command( 'xalantis', self::class );
	}

	/**
	 * Displays the current Xalantis connection status, Public Hub slug and pending retry queue size.
	 */
	public function status(): void {
		$plugin = Plugin::instance();

		if ( null === $plugin ) {
			WP_CLI::error( 'Xalantis plugin is not booted.' );
			return;
		}

		$store  = $plugin->credential_store();
		$report = $plugin->connection_probe()->stored_report();

		WP_CLI::line( 'API base URL: ' . $plugin->api_base_url() );
		WP_CLI::line( 'API key status: ' . $store->status() );
		WP_CLI::line( 'Live Chat active: ' . ( $plugin->site_settings()->is_livechat_active() ? 'yes' : 'no' ) );
		WP_CLI::line( 'Pending retries: ' . (string) $plugin->retry_queue()->pending_count() );

		if ( null !== $report ) {
			WP_CLI::line( 'Organisation: ' . $report->tenant_name() . ' (' . $report->tenant_uuid() . ')' );
			WP_CLI::line( 'Granted scopes: ' . implode( ', ', $report->api_key_scopes() ) );
			WP_CLI::line( 'Active modules: ' . implode( ', ', $report->active_modules() ) );
		}

		WP_CLI::success( 'Status check complete.' );
	}

	/**
	 * Probes GET /api/v1/connection immediately using the configured API key.
	 */
	public function probe(): void {
		$plugin = Plugin::instance();
		$client = null !== $plugin ? $plugin->api_client() : null;

		if ( null === $plugin || null === $client ) {
			WP_CLI::error( 'No valid Xalantis API key is configured.' );
			return;
		}

		$result = $plugin->connection_probe()->probe( $client );

		if ( ! $result->is_successful() ) {
			WP_CLI::error( sprintf( 'Connection probe failed (HTTP %d — %s).', $result->status_code(), (string) $result->error_code() ) );
			return;
		}

		$report = $plugin->connection_probe()->stored_report();
		WP_CLI::success( 'Connected to Xalantis' . ( null !== $report ? ': ' . $report->tenant_name() : '.' ) );
	}

	/**
	 * Replays all pending items in the retry queue immediately.
	 */
	public function retry(): void {
		$plugin = Plugin::instance();

		if ( null === $plugin ) {
			WP_CLI::error( 'Xalantis plugin is not booted.' );
			return;
		}

		$processed = $plugin->retry_queue()->process_due_items( true );
		WP_CLI::success( sprintf( 'Processed %d queued submission(s). Remaining: %d.', $processed, $plugin->retry_queue()->pending_count() ) );
	}

	/**
	 * Purges all cached Xalantis transients (status badge, job offers, Knowledge Base).
	 *
	 * @subcommand flush-cache
	 */
	public function flush_cache(): void {
		TransientCacheCleaner::flush_all();
		WP_CLI::success( 'Cleared all Xalantis cached transients.' );
	}
}
