<?php
/**
 * Run a directory sync from the command line.
 *
 *   docker compose run --rm wpcli wp eval-file scripts/sync.php
 *
 * Equivalent to pressing "Run Sync Now" in wp-admin, but usable from a terminal,
 * a CI job, or a system cron entry. Exits non-zero on failure so a scheduler can
 * detect it.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Run this through WP-CLI.\n" );
	exit( 1 );
}

$settings = \EntraSSO\Settings::all();

WP_CLI::log( sprintf( 'Graph endpoint: %s', $settings['graph_base_url'] ) );

if ( \EntraSSO\Settings::uses_custom_endpoints() ) {
	WP_CLI::warning( 'Using non-Microsoft endpoints. This is the demo/mock configuration, not real Entra ID.' );
}

$service = new \EntraSSO\Sync_Service();
$started = microtime( true );
$result  = $service->run( 'manual', 0 );
$elapsed = round( ( microtime( true ) - $started ) * 1000 );

if ( is_wp_error( $result ) ) {
	WP_CLI::log( '' );
	WP_CLI::log( sprintf( 'Error code : %s', $result->get_error_code() ) );
	WP_CLI::log( sprintf( 'Message    : %s', $result->get_error_message() ) );
	WP_CLI::log( sprintf( 'Elapsed    : %d ms', $elapsed ) );

	// The point worth showing: a failed sync is a no-op, not a partial write.
	$repo = new \EntraSSO\Directory_Repository();
	WP_CLI::log( sprintf( 'Records still in the directory: %d', $repo->total() ) );

	WP_CLI::error( 'Sync failed. Previously synced data was left untouched.' );
}

WP_CLI::log( '' );
WP_CLI::log( sprintf( 'Status     : %s', $result['status'] ) );
WP_CLI::log( sprintf( 'Processed  : %d', $result['records_processed'] ) );
WP_CLI::log( sprintf( 'Created    : %d', $result['records_created'] ) );
WP_CLI::log( sprintf( 'Updated    : %d', $result['records_updated'] ) );
WP_CLI::log( sprintf( 'Removed    : %d', $result['records_removed'] ) );
WP_CLI::log( sprintf( 'API calls  : %d', $result['api_requests'] ) );
WP_CLI::log( sprintf( 'Retries    : %d', $result['retry_count'] ) );
WP_CLI::log( sprintf( 'Elapsed    : %d ms', $elapsed ) );

WP_CLI::success( 'Sync complete.' );
