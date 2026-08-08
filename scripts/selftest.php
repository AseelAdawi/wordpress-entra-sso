<?php
/**
 * Smoke test for the data and sync layers.
 *
 *   docker compose run --rm wpcli wp eval-file scripts/selftest.php
 *
 * Exercises the repositories against the real database with synthetic records,
 * then removes them. It does not call Microsoft Graph, so it is safe to run
 * before the tenant is configured -- and one of the things it checks is that a
 * sync against an unreachable API leaves existing data alone.
 *
 * Test object IDs are prefixed so cleanup can never touch real synced people.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Run this through WP-CLI.\n" );
	exit( 1 );
}

use EntraSSO\Directory_Repository;
use EntraSSO\Schema;
use EntraSSO\Sync_Log_Repository;
use EntraSSO\Sync_Service;

const TEST_PREFIX = 'selftest-';

/*
 * Counters live in $GLOBALS explicitly. WP-CLI executes eval-file inside a
 * function scope, so file-level variables here are NOT globals -- a plain
 * `global $passed` in check() would bind to a different, permanently-zero
 * variable and the run would report success even when assertions failed.
 */
$GLOBALS['entra_selftest'] = array(
	'passed' => 0,
	'failed' => 0,
);

/**
 * @param string $label
 * @param bool   $condition
 * @param string $detail
 */
function check( $label, $condition, $detail = '' ) {
	if ( $condition ) {
		++$GLOBALS['entra_selftest']['passed'];
		WP_CLI::log( sprintf( '  PASS  %s', $label ) );
		return;
	}

	++$GLOBALS['entra_selftest']['failed'];
	WP_CLI::log( sprintf( '  FAIL  %s%s', $label, $detail ? ' -- ' . $detail : '' ) );
}

WP_CLI::log( '' );
WP_CLI::log( '== Schema ==' );

check( 'All three tables exist', Schema::tables_exist() );
check( 'DB version recorded', version_compare( get_option( Schema::OPTION_DB_VERSION, '0' ), '1.1.0', '>=' ) );

// dbDelta is idempotent: re-running must not error or duplicate anything.
Schema::install();
check( 'install() is idempotent', Schema::tables_exist() );

WP_CLI::log( '' );
WP_CLI::log( '== Directory repository ==' );

global $wpdb;

$repo     = new Directory_Repository();
$baseline = $repo->total();

/*
 * Everything below runs inside a transaction that is rolled back at the end.
 *
 * The reconciliation test calls remove_not_in_run(), which deletes every row
 * not stamped with the given run ID -- table-wide, by design, because that is
 * how a real sync retires departed staff. An earlier version of this script ran
 * it directly and wiped the live directory: 57 genuinely synced people deleted
 * by running the test suite. Cleanup by prefix did not save them, because the
 * deletion was never scoped to the prefix in the first place.
 *
 * InnoDB gives us the scoping the API deliberately does not have.
 */
$wpdb->query( 'SET autocommit = 0' );
$wpdb->query( 'START TRANSACTION' );

$run_a = 4001;

/*
 * Fixture values are deliberately unlike anything a real directory contains.
 *
 * An earlier version used "Engineering", "Hopper" and "Analyst" and asserted
 * exact counts of 1 and 2. Those passed against an empty table and started
 * failing the moment the table held genuinely synced people -- who also work in
 * Engineering, and among whom there is more than one Hopper. Assertions that
 * only hold on an empty database are not assertions.
 */
$people = array(
	array(
		'object_id'       => TEST_PREFIX . 'a',
		'display_name'    => 'Zzselftest Alpha',
		'mail'            => 'alpha@selftest.invalid',
		'job_title'       => 'Zzselftest Principal',
		'department'      => 'Zzselftest Engineering',
		'account_enabled' => true,
	),
	array(
		'object_id'       => TEST_PREFIX . 'b',
		'display_name'    => 'Zzselftest Beta',
		'mail'            => 'beta@selftest.invalid',
		'job_title'       => 'Zzselftest Lead',
		'department'      => 'Zzselftest Engineering',
		'account_enabled' => true,
	),
	array(
		'object_id'       => TEST_PREFIX . 'c',
		'display_name'    => 'Zzselftest Gamma',
		'mail'            => 'gamma@selftest.invalid',
		'job_title'       => 'Zzselftest Analyst',
		'department'      => 'Zzselftest Finance',
		'account_enabled' => true,
	),
);

$created = 0;
foreach ( $people as $person ) {
	if ( 'created' === $repo->upsert( $person, $run_a ) ) {
		++$created;
	}
}

check( 'Inserted three records', 3 === $created, sprintf( 'created %d', $created ) );
check( 'Total reflects the inserts', $repo->total() === $baseline + 3 );

// Upserting the same object ID must update, never duplicate.
$people[0]['job_title'] = 'Zzselftest Distinguished';
$result                 = $repo->upsert( $people[0], $run_a );

check( 'Re-upsert updates rather than inserts', 'updated' === $result, 'got ' . $result );
check( 'No duplicate row created', $repo->total() === $baseline + 3 );

$fetched = $repo->get_by_object_id( TEST_PREFIX . 'a' );
check( 'Updated value persisted', $fetched && 'Zzselftest Distinguished' === $fetched['job_title'] );

// Filtering.
check( 'Department filter', 2 === $repo->count( array( 'department' => 'Zzselftest Engineering' ) ) );
check( 'Search by name', 1 === $repo->count( array( 'search' => 'Zzselftest Beta' ) ) );
check( 'Search by job title', 1 === $repo->count( array( 'search' => 'Zzselftest Analyst' ) ) );
check( 'Search matches nothing', 0 === $repo->count( array( 'search' => 'Nobody At All Zzz' ) ) );

// A LIKE wildcard in user input must be escaped, not treated as a wildcard.
check( 'LIKE wildcards are escaped', 0 === $repo->count( array( 'search' => '%' ) ) );

// An invalid orderby must fall back to the allow-list default, not inject SQL.
$sorted = $repo->query( array( 'orderby' => 'id; DROP TABLE wp_users', 'search' => 'selftest.invalid' ) );
check( 'Invalid orderby falls back safely', is_array( $sorted ) );

$page1 = $repo->query( array( 'search' => 'selftest.invalid', 'per_page' => 2, 'page' => 1 ) );
$page2 = $repo->query( array( 'search' => 'selftest.invalid', 'per_page' => 2, 'page' => 2 ) );
check( 'Pagination splits results', 2 === count( $page1 ) && 1 === count( $page2 ) );

check(
	'Departments list is populated',
	count( array_intersect( array( 'Zzselftest Engineering', 'Zzselftest Finance' ), $repo->departments() ) ) === 2
);

WP_CLI::log( '' );
WP_CLI::log( '== Reconciliation ==' );

// Stamp only one record with a newer run, then reconcile: the other two should
// be treated as departed.
$run_b = 4002;
$repo->upsert( $people[0], $run_b );

$removed = $repo->remove_not_in_run( $run_b );
check( 'Records absent from the run are removed', $removed >= 2, sprintf( 'removed %d', $removed ) );
check( 'The record in the run survives', null !== $repo->get_by_object_id( TEST_PREFIX . 'a' ) );

WP_CLI::log( '' );
WP_CLI::log( '== Sync log ==' );

$log    = new Sync_Log_Repository();
$run_id = $log->start( 'manual', 0 );

check( 'Run opens', $run_id > 0 );
check( 'Open run is detected as running', $log->is_running() );

$log->finish(
	$run_id,
	array(
		'status'            => Sync_Log_Repository::STATUS_SUCCESS,
		'records_processed' => 3,
		'records_created'   => 3,
		'api_requests'      => 2,
	)
);

$latest = $log->latest();
check( 'Run closes with the right status', $latest && Sync_Log_Repository::STATUS_SUCCESS === $latest['status'] );
check( 'Counts persisted', $latest && 3 === $latest['records_processed'] );
check( 'No run reported as active', ! $log->is_running() );

WP_CLI::log( '' );
WP_CLI::log( '== Outage safety ==' );

// The critical guarantee: a sync that cannot reach the API must not delete
// anything.
//
// The endpoints are forced to a closed port rather than relying on the ambient
// configuration being broken. An earlier version assumed placeholder
// credentials would make this fail, which quietly stopped being true the moment
// a working mock API was introduced -- the assertions then failed for the
// "wrong" reason and the outage guarantee went untested. Port 9 (discard)
// refuses connections immediately, so this is both deterministic and fast.
$before  = $repo->total();
$service = new Sync_Service(
	array_merge(
		\EntraSSO\Settings::all(),
		array(
			'sync_enabled'   => 1,
			'tenant_id'      => 'selftest-tenant',
			'client_id'      => 'selftest-client',
			'client_secret'  => 'selftest-secret',
			'graph_base_url' => 'http://127.0.0.1:9/v1.0',
			'login_base_url' => 'http://127.0.0.1:9',
		)
	)
);
$outcome = $service->run( 'manual', 0 );

check( 'Sync against an unreachable API fails', is_wp_error( $outcome ), 'expected WP_Error' );
check( 'Existing records survive the failure', $repo->total() === $before, sprintf( '%d before, %d after', $before, $repo->total() ) );

$failed_run = $log->latest();
check( 'Failure is recorded in the log', $failed_run && Sync_Log_Repository::STATUS_FAILED === $failed_run['status'] );
check( 'Failure carries an error message', $failed_run && ! empty( $failed_run['error_message'] ) );

WP_CLI::log( '' );
WP_CLI::log( '== Registration ==' );

global $shortcode_tags;
foreach ( array( 'entra_sso_directory', 'entra_sso_login_button', 'entra_sso_logout_button', 'entra_sso_userinfo' ) as $tag ) {
	check( sprintf( 'Shortcode [%s] registered', $tag ), isset( $shortcode_tags[ $tag ] ) );
}

if ( class_exists( 'WP_Block_Type_Registry' ) ) {
	check(
		'Employee Directory block registered',
		WP_Block_Type_Registry::get_instance()->is_registered( 'entra-sso/employee-directory' )
	);
}

check( 'Sync cron hook has a callback', has_action( \EntraSSO\Scheduler::HOOK ) !== false );
check( 'Custom cron intervals added', array_key_exists( \EntraSSO\Scheduler::INTERVAL_15MIN, wp_get_schedules() ) );

// The block renders through the same PHP path as the shortcode; make sure it
// produces markup rather than fatalling on an empty directory.
$rendered = do_shortcode( '[entra_sso_directory]' );
check( 'Directory shortcode renders', is_string( $rendered ) && '' !== $rendered );

WP_CLI::log( '' );
WP_CLI::log( '== Admin screens ==' );

/*
 * Render both admin pages as an administrator and assert they produce their key
 * markers. This catches fatals and missing-method errors in the view layer,
 * which a syntax check cannot see because those paths are never executed.
 */
$admin_users = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);

if ( empty( $admin_users ) ) {
	check( 'An administrator exists to render as', false, 'no administrator found' );
} else {
	wp_set_current_user( (int) $admin_users[0] );

	// wp eval-file boots the front end, so admin view helpers are absent.
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	require_once ABSPATH . 'wp-admin/includes/user.php';

	$screens = array(
		'Entra ID SSO settings' => array( new \EntraSSO\Admin(), 'Redirect URI' ),
		'Directory Sync'        => array( new \EntraSSO\Sync_Admin(), 'Run Sync Now' ),
	);

	foreach ( $screens as $label => $spec ) {
		list( $object, $marker ) = $spec;

		ob_start();
		try {
			$object->render();
			$html  = (string) ob_get_clean();
			$error = '';
		} catch ( \Throwable $e ) {
			ob_end_clean();
			$html  = '';
			$error = $e->getMessage();
		}

		check(
			sprintf( '%s screen renders', $label ),
			'' === $error && '' !== $html,
			$error ? $error : 'produced no output'
		);

		check(
			sprintf( '%s screen shows "%s"', $label, $marker ),
			false !== strpos( $html, $marker )
		);
	}

	wp_set_current_user( 0 );
}

WP_CLI::log( '' );
WP_CLI::log( '== Cleanup ==' );

// Undo every write made above, including the reconciliation deletes.
$wpdb->query( 'ROLLBACK' );
$wpdb->query( 'SET autocommit = 1' );

// Flush the repository's view and confirm the rollback actually took. If the
// tables were ever MyISAM this would silently do nothing, so it is asserted
// rather than assumed -- the cost of getting it wrong is real data loss.
$after = $repo->total();

check(
	'Rollback restored the directory exactly',
	$after === $baseline,
	sprintf( '%d before, %d after -- transaction did not roll back', $baseline, $after )
);

check(
	'No test records leaked into the table',
	null === $repo->get_by_object_id( TEST_PREFIX . 'a' )
);

WP_CLI::log( '' );
WP_CLI::log( str_repeat( '-', 55 ) );
WP_CLI::log(
	sprintf(
		'%d passed, %d failed',
		$GLOBALS['entra_selftest']['passed'],
		$GLOBALS['entra_selftest']['failed']
	)
);

if ( $GLOBALS['entra_selftest']['failed'] > 0 ) {
	WP_CLI::error( 'Self-test failed.' );
}

WP_CLI::success( 'All checks passed.' );
