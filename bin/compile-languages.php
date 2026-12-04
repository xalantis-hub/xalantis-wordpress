#!/usr/bin/env php
<?php
/**
 * Extracts translatable strings into languages/xalantis.pot and compiles all
 * languages/xalantis-{locale}.po catalogs into .mo, .l10n.php and Gutenberg JED .json files.
 *
 * Usage: php bin/compile-languages.php
 *
 * @package Xalantis
 */

declare(strict_types=1);

$root_dir = dirname( __DIR__ );
$lang_dir = $root_dir . '/languages';

$decode_php_string = static function ( string $raw ): string {
	$quote = $raw[0];
	$inner = substr( $raw, 1, -1 );

	return "'" === $quote
		? str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner )
		: stripcslashes( $inner );
};

$all_strings = array();
$js_strings  = array();

$php_files = array( $root_dir . '/xalantis.php' );
$iterator  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root_dir . '/src' ) );
foreach ( $iterator as $file_info ) {
	if ( $file_info instanceof SplFileInfo && 'php' === $file_info->getExtension() ) {
		$php_files[] = $file_info->getPathname();
	}
}
sort( $php_files );

$gettext_functions = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );

foreach ( $php_files as $php_file ) {
	$tokens = token_get_all( (string) file_get_contents( $php_file ) );
	$count  = count( $tokens );

	for ( $i = 0; $i < $count; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] ) {
			continue;
		}
		if ( ! in_array( $tokens[ $i ][1], $gettext_functions, true ) ) {
			continue;
		}

		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( $j >= $count || '(' !== $tokens[ $j ] ) {
			continue;
		}
		++$j;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( $j < $count && is_array( $tokens[ $j ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
			$str                 = $decode_php_string( $tokens[ $j ][1] );
			$all_strings[ $str ] = true;
		}
	}
}

$main_header = (string) file_get_contents( $root_dir . '/xalantis.php' );
if ( 1 === preg_match( '/^\s*\*\s*Description:\s*(.+)$/m', $main_header, $header_match ) ) {
	$all_strings[ trim( $header_match[1] ) ] = true;
}

foreach ( glob( $root_dir . '/assets/js/*.js' ) ?: array() as $js_file ) {
	$js_code = (string) file_get_contents( $js_file );
	if ( preg_match_all( "/__\(\s*'((?:\\\\.|[^'])*)'\s*,\s*'xalantis'\s*\)/", $js_code, $js_matches ) ) {
		foreach ( $js_matches[1] as $raw_js ) {
			$str                 = str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $raw_js );
			$all_strings[ $str ] = true;
			$js_strings[ $str ]  = true;
		}
	}
}

foreach ( glob( $root_dir . '/blocks/*/block.json' ) ?: array() as $block_json ) {
	$meta = json_decode( (string) file_get_contents( $block_json ), true );
	if ( is_array( $meta ) ) {
		foreach ( array( 'title', 'description' ) as $field ) {
			if ( ! empty( $meta[ $field ] ) && is_string( $meta[ $field ] ) ) {
				$all_strings[ $meta[ $field ] ] = true;
				$js_strings[ $meta[ $field ] ]  = true;
			}
		}
	}
}

ksort( $all_strings );
ksort( $js_strings );

$escape_po = static function ( string $text ): string {
	return str_replace(
		array( '\\', '"', "\n", "\r", "\t" ),
		array( '\\\\', '\\"', '\\n', '', '\\t' ),
		$text
	);
};

// Write languages/xalantis.pot.
$pot_lines = array(
	'msgid ""',
	'msgstr ""',
	'"Project-Id-Version: Xalantis 0.2.0\n"',
	'"Report-Msgid-Bugs-To: https://xalantis.com\n"',
	'"POT-Creation-Date: 2026-12-04 12:00+0000\n"',
	'"MIME-Version: 1.0\n"',
	'"Content-Type: text/plain; charset=UTF-8\n"',
	'"Content-Transfer-Encoding: 8bit\n"',
	'"X-Domain: xalantis\n"',
	'',
);

foreach ( array_keys( $all_strings ) as $msgid ) {
	$pot_lines[] = 'msgid "' . $escape_po( $msgid ) . '"';
	$pot_lines[] = 'msgstr ""';
	$pot_lines[] = '';
}

file_put_contents( $lang_dir . '/xalantis.pot', implode( "\n", $pot_lines ) );

$extract_placeholders = static function ( string $text ): array {
	preg_match_all( '/%(?:\d+\$)?[sd]/', $text, $matches );
	$list = $matches[0];
	sort( $list );
	return $list;
};

$parse_po = static function ( string $po_path ): array {
	$lines   = file( $po_path, FILE_IGNORE_NEW_LINES ) ?: array();
	$entries = array();
	$headers = array();
	$mode    = null;
	$msgid   = '';
	$msgstr  = '';

	$commit = static function () use ( &$entries, &$headers, &$msgid, &$msgstr ): void {
		if ( '' === $msgid && '' !== $msgstr ) {
			foreach ( explode( "\n", $msgstr ) as $hline ) {
				$parts = explode( ':', $hline, 2 );
				if ( 2 === count( $parts ) ) {
					$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
				}
			}
		} elseif ( '' !== $msgid ) {
			$entries[ $msgid ] = $msgstr;
		}
		$msgid  = '';
		$msgstr = '';
	};

	$unescape = static function ( string $quoted ): string {
		$inner = substr( trim( $quoted ), 1, -1 );
		return str_replace(
			array( '\\n', '\\t', '\\"', '\\\\' ),
			array( "\n", "\t", '"', '\\' ),
			$inner
		);
	};

	foreach ( $lines as $line ) {
		$trimmed = trim( $line );
		if ( '' === $trimmed || '#' === $trimmed[0] ) {
			continue;
		}
		if ( 0 === strpos( $trimmed, 'msgid "' ) ) {
			if ( null !== $mode ) {
				$commit();
			}
			$mode  = 'id';
			$msgid = $unescape( substr( $trimmed, 6 ) );
		} elseif ( 0 === strpos( $trimmed, 'msgstr "' ) ) {
			$mode   = 'str';
			$msgstr = $unescape( substr( $trimmed, 7 ) );
		} elseif ( '"' === $trimmed[0] ) {
			if ( 'id' === $mode ) {
				$msgid .= $unescape( $trimmed );
			} elseif ( 'str' === $mode ) {
				$msgstr .= $unescape( $trimmed );
			}
		}
	}
	if ( null !== $mode ) {
		$commit();
	}

	return array(
		'headers' => $headers,
		'entries' => $entries,
	);
};

$build_mo = static function ( string $header_block, array $messages ): string {
	$pairs            = array( '' => $header_block );
	foreach ( $messages as $orig => $trans ) {
		if ( '' !== $trans ) {
			$pairs[ $orig ] = $trans;
		}
	}
	ksort( $pairs, SORT_STRING );

	$count       = count( $pairs );
	$ids_table   = '';
	$strs_table  = '';
	$ids_blob    = '';
	$strs_blob   = '';
	$ids_offset  = 28;
	$strs_offset = 28 + ( $count * 8 );
	$blob_start  = 28 + ( $count * 16 );

	$id_Offsets  = array();
	$str_Offsets = array();

	foreach ( $pairs as $orig => $trans ) {
		$id_Offsets[] = array( strlen( (string) $orig ), $blob_start + strlen( $ids_blob ) );
		$ids_blob    .= $orig . "\0";
	}

	$strs_blob_start = $blob_start + strlen( $ids_blob );
	foreach ( $pairs as $trans ) {
		$str_Offsets[] = array( strlen( (string) $trans ), $strs_blob_start + strlen( $strs_blob ) );
		$strs_blob    .= $trans . "\0";
	}

	foreach ( $id_Offsets as $pair ) {
		$ids_table .= pack( 'VV', $pair[0], $pair[1] );
	}
	foreach ( $str_Offsets as $pair ) {
		$strs_table .= pack( 'VV', $pair[0], $pair[1] );
	}

	$header = pack( 'V7', 0x950412de, 0, $count, $ids_offset, $strs_offset, 0, 0 );

	return $header . $ids_table . $strs_table . $ids_blob . $strs_blob;
};

$editor_script_hash = md5( 'assets/js/blocks-editor.js' );
$po_files           = glob( $lang_dir . '/xalantis-*.po' ) ?: array();
sort( $po_files );

$has_errors = false;

foreach ( $po_files as $po_file ) {
	if ( 1 !== preg_match( '/xalantis-([A-Za-z0-9_]+)\.po\z/', basename( $po_file ), $m ) ) {
		continue;
	}
	$locale       = $m[1];
	$parsed       = $parse_po( $po_file );
	$entries      = $parsed['entries'];
	$plural_forms = $parsed['headers']['plural-forms'] ?? 'nplurals=2; plural=(n != 1);';

	$missing_count  = 0;
	$mismatch_count = 0;

	foreach ( array_keys( $all_strings ) as $required_key ) {
		if ( ! isset( $entries[ $required_key ] ) || '' === trim( $entries[ $required_key ] ) ) {
			++$missing_count;
			fwrite( STDERR, "[{$locale}] Missing translation: {$required_key}\n" );
			continue;
		}

		$expected_ph = $extract_placeholders( $required_key );
		$actual_ph   = $extract_placeholders( $entries[ $required_key ] );
		if ( $expected_ph !== $actual_ph ) {
			++$mismatch_count;
			fwrite( STDERR, "[{$locale}] Placeholder mismatch on: {$required_key} -> {$entries[ $required_key ]}\n" );
		}
	}

	if ( $missing_count > 0 || $mismatch_count > 0 ) {
		$has_errors = true;
	}

	ksort( $entries );

	$header_block = implode(
		"\n",
		array(
			'Project-Id-Version: Xalantis 0.2.0',
			'Language: ' . $locale,
			'MIME-Version: 1.0',
			'Content-Type: text/plain; charset=UTF-8',
			'Content-Transfer-Encoding: 8bit',
			'Plural-Forms: ' . $plural_forms,
			'X-Domain: xalantis',
			'',
		)
	);

	// 1. Write binary .mo file.
	file_put_contents( $lang_dir . '/xalantis-' . $locale . '.mo', $build_mo( $header_block, $entries ) );

	// 2. Write WordPress 6.5+ .l10n.php file.
	$l10n_payload = array(
		'project-id-version' => 'Xalantis 0.2.0',
		'language'           => $locale,
		'plural-forms'       => $plural_forms,
		'x-domain'           => 'xalantis',
		'messages'           => $entries,
	);
	$php_export = "<?php\nreturn " . var_export( $l10n_payload, true ) . ";\n";
	file_put_contents( $lang_dir . '/xalantis-' . $locale . '.l10n.php', $php_export );

	// 3. Write Gutenberg JED 1.x .json script translation file.
	$jed_messages = array(
		'' => array(
			'domain'       => 'messages',
			'lang'         => $locale,
			'plural-forms' => $plural_forms,
		),
	);
	foreach ( array_keys( $js_strings ) as $js_key ) {
		if ( isset( $entries[ $js_key ] ) && '' !== $entries[ $js_key ] ) {
			$jed_messages[ $js_key ] = array( $entries[ $js_key ] );
		}
	}
	$jed_payload = array(
		'translation-revision-date' => '2026-12-04 12:00+0000',
		'generator'                 => 'Xalantis i18n Compiler',
		'source'                    => 'assets/js/blocks-editor.js',
		'domain'                    => 'messages',
		'locale_data'               => array(
			'messages' => $jed_messages,
		),
	);
	file_put_contents(
		$lang_dir . '/xalantis-' . $locale . '-' . $editor_script_hash . '.json',
		json_encode( $jed_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n"
	);

	echo sprintf(
		"Compiled %-8s: %d PHP/all messages, %d JS/Block JED messages (missing=%d, mismatch=%d)\n",
		$locale,
		count( $entries ),
		count( $jed_messages ) - 1,
		$missing_count,
		$mismatch_count
	);
}

exit( $has_errors ? 1 : 0 );
