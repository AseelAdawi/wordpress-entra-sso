<?php
/**
 * Validate a compiled .mo against WordPress's own reader.
 *
 *   docker compose run --rm wpcli wp eval-file scripts/check-mo.php
 *
 * A malformed .mo fails silently: WordPress simply serves the original strings,
 * so "translations not appearing" gives no clue whether the file is bad, in the
 * wrong place, or loaded too late. This answers the first question directly.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Run this through WP-CLI.\n" );
	exit( 1 );
}

require_once ABSPATH . WPINC . '/pomo/mo.php';

$path = dirname( __DIR__ ) . '/wp-content/plugins/entra-id-sso/languages/entra-id-sso-ar.mo';

WP_CLI::log( 'File   : ' . $path );
WP_CLI::log( 'Exists : ' . var_export( is_file( $path ), true ) );
WP_CLI::log( 'Size   : ' . ( is_file( $path ) ? filesize( $path ) : 0 ) . ' bytes' );
WP_CLI::log( 'Readable: ' . var_export( is_readable( $path ), true ) );

$mo     = new MO();
$parsed = $mo->import_from_file( $path );

WP_CLI::log( '' );
WP_CLI::log( 'Parsed by WP MO reader: ' . var_export( $parsed, true ) );

if ( ! $parsed ) {
	WP_CLI::error( 'WordPress could not parse the .mo file.' );
}

WP_CLI::log( 'Entries: ' . count( $mo->entries ) );
WP_CLI::log( 'Headers: ' . count( $mo->headers ) );

if ( ! empty( $mo->headers['Plural-Forms'] ) ) {
	WP_CLI::log( 'Plural-Forms: ' . $mo->headers['Plural-Forms'] );
}

WP_CLI::log( '' );
WP_CLI::log( 'Sample lookups:' );

foreach ( array( 'All departments', 'Filter by department', 'Search' ) as $needle ) {
	$found = isset( $mo->entries[ $needle ] ) ? $mo->entries[ $needle ]->translations[0] : '(not in file)';
	WP_CLI::log( sprintf( '  %-24s -> %s', $needle, $found ) );
}

WP_CLI::log( '' );
WP_CLI::log( 'Runtime check (is the textdomain actually loaded?):' );
WP_CLI::log( '  is_textdomain_loaded : ' . var_export( is_textdomain_loaded( 'entra-id-sso' ), true ) );
WP_CLI::log( '  get_locale           : ' . get_locale() );
WP_CLI::log( '  determine_locale     : ' . determine_locale() );

// Force a load the way the plugin does, then translate.
$loaded = load_plugin_textdomain( 'entra-id-sso', false, 'entra-id-sso/languages' );
WP_CLI::log( '  load_plugin_textdomain returned: ' . var_export( $loaded, true ) );
WP_CLI::log( '  is_textdomain_loaded (after)   : ' . var_export( is_textdomain_loaded( 'entra-id-sso' ), true ) );
WP_CLI::log( '  __( "All departments" ) = ' . __( 'All departments', 'entra-id-sso' ) );

WP_CLI::log( '' );
WP_CLI::log( 'Where WordPress looks, and what is there:' );

$candidates = array(
	WP_LANG_DIR . '/plugins/entra-id-sso-ar.mo',
	WP_LANG_DIR . '/plugins/entra-id-sso-ar.l10n.php',
	WP_PLUGIN_DIR . '/entra-id-sso/languages/entra-id-sso-ar.mo',
	WP_PLUGIN_DIR . '/entra-id-sso/languages/entra-id-sso-ar.l10n.php',
);

foreach ( $candidates as $candidate ) {
	WP_CLI::log(
		sprintf(
			'  %-70s %s',
			str_replace( ABSPATH, '', $candidate ),
			is_file( $candidate ) ? filesize( $candidate ) . ' bytes' : 'absent'
		)
	);
}

// The Domain Path header is what points the just-in-time loader at a bundled
// languages directory. Without it a valid .mo translates nothing.
WP_CLI::log( '' );

$plugin_data = get_file_data(
	WP_PLUGIN_DIR . '/entra-id-sso/entra-id-sso.php',
	array(
		'TextDomain' => 'Text Domain',
		'DomainPath' => 'Domain Path',
	)
);

WP_CLI::log( 'Plugin headers:' );
WP_CLI::log( '  Text Domain : ' . ( $plugin_data['TextDomain'] ? $plugin_data['TextDomain'] : '(not set)' ) );
WP_CLI::log( '  Domain Path : ' . ( $plugin_data['DomainPath'] ? $plugin_data['DomainPath'] : '(NOT SET -- bundled translations will not load)' ) );

global $l10n;
WP_CLI::log( '' );
WP_CLI::log( 'Legacy $l10n domains: ' . implode( ', ', array_keys( (array) $l10n ) ) );
