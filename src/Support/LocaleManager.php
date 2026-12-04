<?php
/**
 * Multilingual locale resolution, regional fallback loader and REST locale switching.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the active visitor/admin locale across WordPress Core, WPML, Polylang and TranslatePress,
 * and maps regional WordPress locales (e.g. fr_CA, es_MX, de_CH, pt_AO, nl_BE, ary) to bundled
 * translation catalogs without calling the discouraged load_plugin_textdomain() function.
 */
final class LocaleManager {

	public const TEXT_DOMAIN = 'xalantis';

	/**
	 * Bundled non-English translation catalogs shipped inside /languages.
	 *
	 * @var array<int, string>
	 */
	public const BUNDLED_LOCALES = array(
		'fr_FR',
		'es_ES',
		'de_DE',
		'pt_PT',
		'pt_BR',
		'it_IT',
		'nl_NL',
		'ar',
	);

	/**
	 * Two-letter ISO 639-1 language codes supported across Xalantis embeds and Live Chat.
	 *
	 * @var array<int, string>
	 */
	public const SUPPORTED_TWO_LETTER_CODES = array(
		'fr',
		'en',
		'es',
		'de',
		'pt',
		'it',
		'nl',
		'ar',
	);

	/**
	 * Maps 2-letter language prefixes to their canonical bundled WordPress locale.
	 *
	 * @var array<string, string>
	 */
	private const LANGUAGE_FAMILY_FALLBACKS = array(
		'fr' => 'fr_FR',
		'es' => 'es_ES',
		'de' => 'de_DE',
		'pt' => 'pt_PT',
		'it' => 'it_IT',
		'nl' => 'nl_NL',
		'ar' => 'ar',
	);

	/**
	 * Absolute path to the plugin /languages directory, without trailing slash.
	 *
	 * @var string
	 */
	private string $languages_dir;

	/**
	 * Builds the locale manager.
	 *
	 * @param string $plugin_file Main plugin file path.
	 */
	public function __construct( string $plugin_file ) {
		$this->languages_dir = rtrim( dirname( $plugin_file ), '/\\' ) . '/languages';
	}

	/**
	 * Registers WordPress translation file filters for PHP (.l10n.php / .mo) and Gutenberg JS (.json).
	 */
	public function register(): void {
		add_filter( 'load_translation_file', array( $this, 'filter_translation_file' ), 10, 3 );
		add_filter( 'load_textdomain_mofile', array( $this, 'filter_mofile' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( $this, 'filter_script_translation_file' ), 10, 3 );
	}

	/**
	 * Resolves PHP .l10n.php or .mo translation files in WordPress 6.5+ when WP_LANG_DIR has no pack yet
	 * or when the site uses a regional variant (fr_CA, es_MX, de_AT, de_DE_formal, ary, etc.).
	 *
	 * @param string|false $file   Candidate translation file path.
	 * @param string       $domain Text domain.
	 * @param string       $locale Requested WordPress locale.
	 * @return string|false
	 */
	public function filter_translation_file( $file, string $domain, string $locale = '' ) {
		if ( self::TEXT_DOMAIN !== $domain ) {
			return $file;
		}

		if ( is_string( $file ) && '' !== $file && is_readable( $file ) ) {
			return $file;
		}

		$resolved_locale = self::resolve_bundled_locale( '' !== $locale ? $locale : self::current_locale() );
		if ( null === $resolved_locale ) {
			return $file;
		}

		$prefers_php = is_string( $file ) && '.php' === substr( $file, -4 );
		$php_file    = $this->languages_dir . '/' . self::TEXT_DOMAIN . '-' . $resolved_locale . '.l10n.php';
		$mo_file     = $this->languages_dir . '/' . self::TEXT_DOMAIN . '-' . $resolved_locale . '.mo';

		if ( $prefers_php && is_readable( $php_file ) ) {
			return $php_file;
		}

		if ( is_readable( $mo_file ) ) {
			return $mo_file;
		}

		if ( is_readable( $php_file ) ) {
			return $php_file;
		}

		return $file;
	}

	/**
	 * Resolves .mo files on WordPress 6.4 or direct load_textdomain() calls.
	 *
	 * @param string $mofile Candidate .mo file path.
	 * @param string $domain Text domain.
	 */
	public function filter_mofile( string $mofile, string $domain ): string {
		if ( self::TEXT_DOMAIN !== $domain || ( '' !== $mofile && is_readable( $mofile ) ) ) {
			return $mofile;
		}

		$extracted_locale = '';
		if ( 1 === preg_match( '/' . self::TEXT_DOMAIN . '-([A-Za-z0-9_]+)\.mo\z/', basename( $mofile ), $matches ) ) {
			$extracted_locale = $matches[1];
		}

		$resolved_locale = self::resolve_bundled_locale( '' !== $extracted_locale ? $extracted_locale : self::current_locale() );
		if ( null === $resolved_locale ) {
			return $mofile;
		}

		$candidate = $this->languages_dir . '/' . self::TEXT_DOMAIN . '-' . $resolved_locale . '.mo';

		return is_readable( $candidate ) ? $candidate : $mofile;
	}

	/**
	 * Resolves JED .json script translations for Gutenberg blocks across exact and regional locales.
	 *
	 * @param string|false $file   Candidate JSON translation file path.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public function filter_script_translation_file( $file, string $handle, string $domain ) {
		if ( self::TEXT_DOMAIN !== $domain ) {
			return $file;
		}

		if ( is_string( $file ) && '' !== $file && is_readable( $file ) ) {
			return $file;
		}

		$extracted_locale = '';
		$hash             = '';

		if ( is_string( $file ) && 1 === preg_match( '/' . self::TEXT_DOMAIN . '-([A-Za-z0-9_]+)-([a-f0-9]{32})\.json\z/', basename( $file ), $matches ) ) {
			$extracted_locale = $matches[1];
			$hash             = $matches[2];
		}

		if ( '' === $hash && 'xalantis-blocks-editor' === $handle ) {
			$hash = md5( 'assets/js/blocks-editor.js' );
		}

		if ( '' === $hash ) {
			return $file;
		}

		$resolved_locale = self::resolve_bundled_locale( '' !== $extracted_locale ? $extracted_locale : self::current_locale() );
		if ( null === $resolved_locale ) {
			return $file;
		}

		$candidate = $this->languages_dir . '/' . self::TEXT_DOMAIN . '-' . $resolved_locale . '-' . $hash . '.json';

		return is_readable( $candidate ) ? $candidate : $file;
	}

	/**
	 * Maps any WordPress or BCP-47 locale string to the closest bundled translation catalog, or null for English/unsupported.
	 *
	 * @param string $locale Raw locale identifier (e.g. "fr_CA", "pt-BR", "de_DE_formal", "ary").
	 */
	public static function resolve_bundled_locale( string $locale ): ?string {
		$normalized = self::sanitize_locale_tag( $locale );
		if ( '' === $normalized ) {
			return null;
		}

		if ( in_array( $normalized, self::BUNDLED_LOCALES, true ) ) {
			return $normalized;
		}

		$lower = strtolower( $normalized );
		foreach ( self::BUNDLED_LOCALES as $bundled ) {
			if ( strtolower( $bundled ) === $lower ) {
				return $bundled;
			}
		}

		if ( 'pt_br' === substr( $lower, 0, 5 ) ) {
			return 'pt_BR';
		}

		if ( 'ary' === $lower || 0 === strpos( $lower, 'ar_' ) ) {
			return 'ar';
		}

		$prefix = substr( $lower, 0, 2 );

		return self::LANGUAGE_FAMILY_FALLBACKS[ $prefix ] ?? null;
	}

	/**
	 * Returns the active request locale across explicit overrides, Polylang, TranslatePress, WPML and WordPress Core.
	 *
	 * @param string $explicit Optional explicit locale override.
	 */
	public static function current_locale( string $explicit = '' ): string {
		$sanitized_explicit = self::sanitize_locale_tag( $explicit );
		if ( '' !== $sanitized_explicit ) {
			return $sanitized_explicit;
		}

		if ( function_exists( 'pll_current_language' ) ) {
			$pll_locale = pll_current_language( 'locale' );
			if ( is_string( $pll_locale ) ) {
				$clean = self::sanitize_locale_tag( $pll_locale );
				if ( '' !== $clean ) {
					return $clean;
				}
			}
		}

		if ( isset( $GLOBALS['TRP_LANGUAGE'] ) && is_string( $GLOBALS['TRP_LANGUAGE'] ) ) {
			$trp = self::sanitize_locale_tag( $GLOBALS['TRP_LANGUAGE'] );
			if ( '' !== $trp ) {
				return $trp;
			}
		}

		if ( function_exists( 'has_filter' ) && function_exists( 'apply_filters' ) && has_filter( 'wpml_current_language' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public API filter.
			$wpml_lang = apply_filters( 'wpml_current_language', null );
			if ( is_string( $wpml_lang ) && 'all' !== $wpml_lang ) {
				$clean = self::sanitize_locale_tag( $wpml_lang );
				if ( '' !== $clean ) {
					return self::expand_short_locale( $clean );
				}
			}
		}

		if ( function_exists( 'determine_locale' ) ) {
			$determined = self::sanitize_locale_tag( (string) determine_locale() );
			if ( '' !== $determined ) {
				return $determined;
			}
		}

		if ( function_exists( 'get_locale' ) ) {
			$site_locale = self::sanitize_locale_tag( (string) get_locale() );
			if ( '' !== $site_locale ) {
				return $site_locale;
			}
		}

		return '';
	}

	/**
	 * Extracts a normalized 2-letter ISO 639-1 code (e.g. "fr", "en", "es", "de", "pt", "it", "nl", "ar").
	 *
	 * @param string $explicit Optional explicit locale override.
	 */
	public static function two_letter_code( string $explicit = '' ): string {
		$locale = strtolower( self::current_locale( $explicit ) );
		if ( '' === $locale ) {
			return '';
		}

		if ( 'ary' === $locale || 0 === strpos( $locale, 'ar_' ) ) {
			return 'ar';
		}

		$short = substr( $locale, 0, 2 );

		return 1 === preg_match( '/^[a-z]{2}\z/', $short ) ? $short : '';
	}

	/**
	 * Temporarily switches WordPress translations to a visitor's page locale during cache-safe REST handlers.
	 *
	 * @template T
	 * @param string        $requested_locale Raw locale from the form or query string.
	 * @param callable(): T $callback         Handler callback returning response.
	 * @return T
	 */
	public static function with_locale( string $requested_locale, callable $callback ) {
		$clean = self::sanitize_locale_tag( $requested_locale );
		if ( '' === $clean || ! function_exists( 'switch_to_locale' ) || ! function_exists( 'restore_previous_locale' ) ) {
			return $callback();
		}

		$target_locale = self::expand_short_locale( $clean );
		$switched      = switch_to_locale( $target_locale );

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Sanitizes and normalizes a locale tag (converting hyphens to underscores).
	 *
	 * @param string $raw Raw candidate string.
	 */
	public static function sanitize_locale_tag( string $raw ): string {
		$trimmed = str_replace( '-', '_', trim( $raw ) );
		if ( '' === $trimmed || strlen( $trimmed ) > 20 ) {
			return '';
		}

		if ( 1 !== preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,2}\z/', $trimmed ) ) {
			return '';
		}

		return $trimmed;
	}

	/**
	 * Expands a 2-letter code (such as WPML "es" or HTML lang="fr") to a full WordPress locale tag.
	 *
	 * @param string $locale Sanitized locale tag.
	 */
	private static function expand_short_locale( string $locale ): string {
		$lower = strtolower( $locale );
		if ( 'en' === $lower ) {
			return 'en_US';
		}

		if ( isset( self::LANGUAGE_FAMILY_FALLBACKS[ $lower ] ) ) {
			return self::LANGUAGE_FAMILY_FALLBACKS[ $lower ];
		}

		return $locale;
	}
}
