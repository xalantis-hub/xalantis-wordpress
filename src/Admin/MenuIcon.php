<?php
/**
 * Xalantis mark used as the admin menu icon.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Provides the Xalantis mark in the format expected by add_menu_page().
 *
 * The mark is filled in black on purpose: WordPress repaints SVG menu icons
 * with the colours of the admin colour scheme chosen by the user.
 */
final class MenuIcon {

	/**
	 * Xalantis mark from the brand kit, cropped to a square around the drawing.
	 */
	private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="90 91 820 820">'
		. '<path fill="black" d="M440.26,231.72c32.99,0,59.74,26.74,59.74,59.74s-26.74,59.74-59.74,59.74-59.74-26.74-59.74-59.73,26.73-59.74,59.72-59.76h.01"/>'
		. '<path fill="black" d="M532.69,373.18c-49.58,18.88-97.03,42.94-141.54,71.81l-88.95-131.26-73.33,18.18,104.68,153.86c-15.48,12.01-30.6,24.42-45.12,37.4-75.95,69.3-137.92,152.49-182.58,245.1h96.34s27.12-87.11,137.07-185.46c11.91-10.63,24.55-21.62,38.02-32.71l148.42,218.18h84.51l-176.7-260.78c100.28-69.27,241.91-130.9,460.43-125.42l.22-67.91c-141.04-3.53-247.01,15.73-361.49,59.02h.02Z"/>'
		. '</svg>';

	/**
	 * Data URI accepted by the $icon_url parameter of add_menu_page().
	 */
	public static function data_uri(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( self::SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format required by add_menu_page() for SVG icons.
	}
}
