<?php
/**
 * Compile the plugin's .po files into .mo binaries.
 *
 *   docker compose run --rm wpcli wp eval-file scripts/make-mo.php
 *
 * Exists because neither the WordPress nor the WP-CLI image ships gettext, so
 * `msgfmt` is unavailable. The MO format is small and documented, so compiling
 * it here avoids adding a build dependency to a plugin that otherwise has none.
 *
 * Handles singular entries, plural entries with any number of forms (Arabic
 * needs six), multi-line strings and the header entry.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Run this through WP-CLI.\n" );
	exit( 1 );
}

/**
 * Turn PO escape sequences into their real characters.
 *
 * @param string $value
 * @return string
 */
function po_unescape( $value ) {
	return str_replace(
		array( '\\n', '\\t', '\\r', '\\"', '\\\\' ),
		array( "\n", "\t", "\r", '"', '\\' ),
		$value
	);
}

/**
 * Extract the quoted payload from a PO line.
 *
 * @param string $line
 * @return string
 */
function po_string( $line ) {
	if ( preg_match( '/"((?:[^"\\\\]|\\\\.)*)"\s*$/', $line, $m ) ) {
		return po_unescape( $m[1] );
	}
	return '';
}

/**
 * Parse a .po file into [ msgid => msgstr ] pairs, with NUL-joined plurals.
 *
 * @param string $path
 * @return array
 */
function parse_po( $path ) {
	$lines   = file( $path, FILE_IGNORE_NEW_LINES );
	$entries = array();

	$msgid  = null;
	$plural = null;
	$forms  = array();
	$target = null; // Which buffer a bare "..." continuation line appends to.

	$flush = function () use ( &$entries, &$msgid, &$plural, &$forms, &$target ) {
		if ( null === $msgid ) {
			return;
		}

		// A plural entry keys on "singular\0plural" and joins its forms with NUL.
		$key = ( null !== $plural ) ? $msgid . "\0" . $plural : $msgid;

		ksort( $forms );
		$value = implode( "\0", $forms );

		// Skip untranslated entries -- an empty msgstr means "fall back to the
		// original", and writing it would mask the English string as a
		// deliberate empty translation.
		if ( '' !== $value ) {
			$entries[ $key ] = $value;
		}

		$msgid  = null;
		$plural = null;
		$forms  = array();
		$target = null;
	};

	foreach ( $lines as $line ) {
		$trimmed = trim( $line );

		if ( '' === $trimmed || '#' === substr( $trimmed, 0, 1 ) ) {
			continue;
		}

		if ( 0 === strpos( $trimmed, 'msgid_plural' ) ) {
			$plural = po_string( $trimmed );
			$target = 'plural';
			continue;
		}

		if ( 0 === strpos( $trimmed, 'msgid' ) ) {
			$flush();
			$msgid  = po_string( $trimmed );
			$target = 'msgid';
			continue;
		}

		if ( preg_match( '/^msgstr\[(\d+)\]/', $trimmed, $m ) ) {
			$index           = (int) $m[1];
			$forms[ $index ] = po_string( $trimmed );
			$target          = 'form:' . $index;
			continue;
		}

		if ( 0 === strpos( $trimmed, 'msgstr' ) ) {
			$forms[0] = po_string( $trimmed );
			$target   = 'form:0';
			continue;
		}

		// Continuation line: append to whatever was last opened.
		if ( '"' === substr( $trimmed, 0, 1 ) && null !== $target ) {
			$chunk = po_string( $trimmed );

			if ( 'msgid' === $target ) {
				$msgid .= $chunk;
			} elseif ( 'plural' === $target ) {
				$plural .= $chunk;
			} elseif ( 0 === strpos( $target, 'form:' ) ) {
				$index           = (int) substr( $target, 5 );
				$forms[ $index ] = ( isset( $forms[ $index ] ) ? $forms[ $index ] : '' ) . $chunk;
			}
		}
	}

	$flush();

	return $entries;
}

/**
 * Write entries as a binary .mo file.
 *
 * @param array  $entries
 * @param string $path
 * @return int Bytes written.
 */
function write_mo( array $entries, $path ) {
	// gettext expects the tables sorted by original string so a reader can
	// binary-search them.
	ksort( $entries, SORT_STRING );

	$count      = count( $entries );
	$header_len = 7 * 4;
	$table_len  = $count * 8; // Two uint32 per entry, per table.

	$originals_offset    = $header_len;
	$translations_offset = $originals_offset + $table_len;
	$data_offset         = $translations_offset + $table_len;

	$originals    = '';
	$translations = '';
	$data         = '';

	foreach ( $entries as $original => $translation ) {
		$originals .= pack( 'VV', strlen( $original ), $data_offset + strlen( $data ) );
		$data      .= $original . "\0";

		$translations .= pack( 'VV', strlen( $translation ), $data_offset + strlen( $data ) );
		$data        .= $translation . "\0";
	}

	/*
	 * hash_addr must point at the end of the translations table, not at zero.
	 *
	 * WordPress's MO reader derives the translations table length as
	 * hash_addr - translations_addr and refuses the file unless that equals
	 * total * 8. With hash_addr = 0 the subtraction goes negative and
	 * import_from_file() returns false -- silently, so the site just serves
	 * untranslated strings with no error anywhere. The spec allows an absent
	 * hash table (length 0); it does not allow a meaningless offset.
	 */
	$mo = pack(
		'VVVVVVV',
		0x950412de,          // Magic, little-endian.
		0,                   // Revision.
		$count,
		$originals_offset,
		$translations_offset,
		0,                   // Hash table size: no hash table in this file.
		$data_offset         // Hash table offset: end of the translations table.
	);

	$mo .= $originals . $translations . $data;

	if ( false === file_put_contents( $path, $mo ) ) {
		return 0;
	}

	return strlen( $mo );
}

/* ---------------------------------------------------------------------- */

$dir = dirname( __DIR__ ) . '/wp-content/plugins/entra-id-sso/languages';

if ( ! is_dir( $dir ) ) {
	WP_CLI::error( 'Languages directory not found: ' . $dir );
}

$po_files = glob( $dir . '/*.po' );

if ( empty( $po_files ) ) {
	WP_CLI::error( 'No .po files found in ' . $dir );
}

foreach ( $po_files as $po ) {
	$entries = parse_po( $po );
	$mo      = preg_replace( '/\.po$/', '.mo', $po );

	$bytes = write_mo( $entries, $mo );

	if ( ! $bytes ) {
		WP_CLI::warning( 'Failed to write ' . basename( $mo ) );
		continue;
	}

	// The header entry has an empty msgid; everything else is a real string.
	$translated = isset( $entries[''] ) ? count( $entries ) - 1 : count( $entries );

	WP_CLI::log(
		sprintf(
			'%s -> %s  (%d translated string(s), %d bytes)',
			basename( $po ),
			basename( $mo ),
			$translated,
			$bytes
		)
	);
}

WP_CLI::success( 'Compiled.' );
