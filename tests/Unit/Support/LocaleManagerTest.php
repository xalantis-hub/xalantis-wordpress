<?php

namespace Xalantis\WordPress\Tests\Unit\Support;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use RuntimeException;
use Xalantis\WordPress\Support\LocaleManager;
use Xalantis\WordPress\Tests\TestCase;

final class LocaleManagerTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['TRP_LANGUAGE'] );
		parent::tearDown();
	}

	public function test_register_hooks_translation_filters(): void {
		$manager = new LocaleManager( dirname( __DIR__, 3 ) . '/xalantis.php' );

		Filters\expectAdded( 'load_translation_file' )->once();
		Filters\expectAdded( 'load_textdomain_mofile' )->once();
		Filters\expectAdded( 'load_script_translation_file' )->once();

		$manager->register();
	}

	public function test_it_resolves_exact_and_regional_bundled_locales(): void {
		self::assertSame( 'fr_FR', LocaleManager::resolve_bundled_locale( 'fr_FR' ) );
		self::assertSame( 'fr_FR', LocaleManager::resolve_bundled_locale( 'fr_CA' ) );
		self::assertSame( 'fr_FR', LocaleManager::resolve_bundled_locale( 'fr_CI' ) );
		self::assertSame( 'es_ES', LocaleManager::resolve_bundled_locale( 'es_MX' ) );
		self::assertSame( 'es_ES', LocaleManager::resolve_bundled_locale( 'es-CO' ) );
		self::assertSame( 'de_DE', LocaleManager::resolve_bundled_locale( 'de_DE_formal' ) );
		self::assertSame( 'de_DE', LocaleManager::resolve_bundled_locale( 'de_CH' ) );
		self::assertSame( 'pt_BR', LocaleManager::resolve_bundled_locale( 'pt-BR' ) );
		self::assertSame( 'pt_PT', LocaleManager::resolve_bundled_locale( 'pt_PT' ) );
		self::assertSame( 'pt_PT', LocaleManager::resolve_bundled_locale( 'pt_AO' ) );
		self::assertSame( 'it_IT', LocaleManager::resolve_bundled_locale( 'it_IT' ) );
		self::assertSame( 'nl_NL', LocaleManager::resolve_bundled_locale( 'nl_BE' ) );
		self::assertSame( 'ar', LocaleManager::resolve_bundled_locale( 'ar' ) );
		self::assertSame( 'ar', LocaleManager::resolve_bundled_locale( 'ary' ) );
		self::assertSame( 'ar', LocaleManager::resolve_bundled_locale( 'ar_SA' ) );
		self::assertNull( LocaleManager::resolve_bundled_locale( 'en_US' ) );
		self::assertNull( LocaleManager::resolve_bundled_locale( 'ja' ) );
		self::assertNull( LocaleManager::resolve_bundled_locale( '../../etc/passwd' ) );
	}

	public function test_current_locale_and_two_letter_code_prioritise_explicit_and_multilingual_plugins(): void {
		Functions\when( 'determine_locale' )->justReturn( 'de_DE' );
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );

		self::assertSame( 'de_DE', LocaleManager::current_locale() );
		self::assertSame( 'de', LocaleManager::two_letter_code() );
		self::assertSame( 'pt_BR', LocaleManager::current_locale( 'pt-BR' ) );
		self::assertSame( 'pt', LocaleManager::two_letter_code( 'pt-BR' ) );
		self::assertSame( 'ar', LocaleManager::two_letter_code( 'ary' ) );

		$GLOBALS['TRP_LANGUAGE'] = 'es_MX';
		self::assertSame( 'es_MX', LocaleManager::current_locale() );
		self::assertSame( 'es', LocaleManager::two_letter_code() );
	}

	public function test_with_locale_switches_and_always_restores_previous_locale(): void {
		$switched_to = null;
		$restored    = false;

		Functions\when( 'switch_to_locale' )->alias(
			static function ( string $locale ) use ( &$switched_to ): bool {
				$switched_to = $locale;
				return true;
			}
		);
		Functions\when( 'restore_previous_locale' )->alias(
			static function () use ( &$restored ): bool {
				$restored = true;
				return true;
			}
		);

		$result = LocaleManager::with_locale(
			'es',
			static function (): string {
				return 'ok';
			}
		);

		self::assertSame( 'ok', $result );
		self::assertSame( 'es_ES', $switched_to );
		self::assertTrue( $restored );

		$restored = false;
		try {
			LocaleManager::with_locale(
				'de_CH',
				static function (): void {
					throw new RuntimeException( 'boom' );
				}
			);
		} catch ( RuntimeException $e ) {
			self::assertSame( 'boom', $e->getMessage() );
		}

		self::assertTrue( $restored );
	}

	public function test_translation_file_filters_resolve_bundled_regional_fallbacks(): void {
		$plugin_file = dirname( __DIR__, 3 ) . '/xalantis.php';
		$manager     = new LocaleManager( $plugin_file );

		$resolved_php = $manager->filter_translation_file( '/nonexistent/wp-content/languages/plugins/xalantis-fr_CA.l10n.php', 'xalantis', 'fr_CA' );
		self::assertIsString( $resolved_php );
		self::assertStringEndsWith( '/languages/xalantis-fr_FR.l10n.php', $resolved_php );
		self::assertFileExists( $resolved_php );

		$resolved_mo = $manager->filter_mofile( '/nonexistent/wp-content/languages/plugins/xalantis-fr_BE.mo', 'xalantis' );
		self::assertStringEndsWith( '/languages/xalantis-fr_FR.mo', $resolved_mo );
		self::assertFileExists( $resolved_mo );

		// Unrelated text domains are never touched.
		self::assertSame( '/tmp/other.mo', $manager->filter_mofile( '/tmp/other.mo', 'woocommerce' ) );
	}
}
