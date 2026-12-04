<?php
/**
 * Registration and lazy enqueueing of frontend and block editor assets.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers CSS/JS handles once so shortcodes and blocks enqueue them on demand,
 * and registers the custom "Xalantis" category + editor script for Gutenberg.
 */
final class FrontendAssets {

	public const STYLE_HANDLE = 'xalantis-frontend';

	public const SCRIPT_HANDLE = 'xalantis-frontend';

	public const BLOCKS_EDITOR_HANDLE = 'xalantis-blocks-editor';

	/**
	 * Absolute path of the main plugin file.
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Builds the asset registrar.
	 *
	 * @param string       $plugin_file   Main plugin file path.
	 * @param SiteSettings $site_settings Site settings store.
	 */
	public function __construct( string $plugin_file, SiteSettings $site_settings ) {
		$this->plugin_file   = $plugin_file;
		$this->site_settings = $site_settings;
	}

	/**
	 * Hooks asset and block-category registration into WordPress.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_shared_handles' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_public_assets' ), 5 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
		add_filter( 'block_categories_all', array( $this, 'register_block_category' ), 10, 1 );
	}

	/**
	 * Registers style and script handles early on init so block.json manifests resolve them in both front-end and iframe editor.
	 */
	public function register_shared_handles(): void {
		if ( function_exists( 'wp_register_style' ) ) {
			wp_register_style(
				self::STYLE_HANDLE,
				plugins_url( 'assets/css/frontend.css', $this->plugin_file ),
				array(),
				XALANTIS_PLUGIN_VERSION
			);
		}

		if ( function_exists( 'wp_register_script' ) ) {
			wp_register_script(
				self::SCRIPT_HANDLE,
				plugins_url( 'assets/js/frontend.js', $this->plugin_file ),
				array(),
				XALANTIS_PLUGIN_VERSION,
				true
			);

			wp_register_script(
				self::BLOCKS_EDITOR_HANDLE,
				plugins_url( 'assets/js/blocks-editor.js', $this->plugin_file ),
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
				XALANTIS_PLUGIN_VERSION,
				true
			);

			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations(
					self::BLOCKS_EDITOR_HANDLE,
					'xalantis',
					dirname( $this->plugin_file ) . '/languages'
				);
			}
		}
	}

	/**
	 * Registers frontend CSS/JS and conditionally enqueues the lightweight UTM tracker.
	 */
	public function register_public_assets(): void {
		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/css/frontend.css', $this->plugin_file ),
			array(),
			XALANTIS_PLUGIN_VERSION
		);

		wp_register_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/frontend.js', $this->plugin_file ),
			array(),
			XALANTIS_PLUGIN_VERSION,
			true
		);

		$settings = $this->site_settings->all();

		if ( ! empty( $settings['utm_tracking_enabled'] ) ) {
			wp_enqueue_script( self::SCRIPT_HANDLE );
		}
	}

	/**
	 * Enqueues the Gutenberg block registration & inspector script in the block editor.
	 */
	public function enqueue_block_editor_assets(): void {
		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/css/frontend.css', $this->plugin_file ),
			array(),
			XALANTIS_PLUGIN_VERSION
		);

		wp_enqueue_script(
			self::BLOCKS_EDITOR_HANDLE,
			plugins_url( 'assets/js/blocks-editor.js', $this->plugin_file ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			XALANTIS_PLUGIN_VERSION,
			true
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations(
				self::BLOCKS_EDITOR_HANDLE,
				'xalantis',
				dirname( $this->plugin_file ) . '/languages'
			);
		}
	}

	/**
	 * Adds the dedicated "Xalantis" category to the Gutenberg block inserter.
	 *
	 * @param array<int, array<string, mixed>> $categories Existing block categories.
	 * @return array<int, array<string, mixed>>
	 */
	public function register_block_category( array $categories ): array {
		foreach ( $categories as $category ) {
			if ( isset( $category['slug'] ) && 'xalantis' === $category['slug'] ) {
				return $categories;
			}
		}

		array_unshift(
			$categories,
			array(
				'slug'  => 'xalantis',
				'title' => __( 'Xalantis', 'xalantis' ),
			)
		);

		return $categories;
	}
}
