<?php
/**
 * Removes plugin data on uninstall.
 *
 * WordPress user accounts are deliberately left alone -- deleting them would
 * take their authored content with them. Only the SSO linkage metadata, the
 * plugin's own tables, its options and its scheduled job are removed.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-schema.php';

// Stop the scheduled sync before the tables it writes to disappear.
wp_clear_scheduled_hook( 'entra_sso_run_directory_sync' );

\EntraSSO\Schema::drop_tables();

delete_option( 'entra_sso_settings' );
delete_option( 'entra_sso_db_version' );
delete_option( 'entra_sso_log' ); // Pre-1.1.0 option-backed log.

global $wpdb;

// Cached discovery/JWKS documents, Graph tokens, and any in-flight login state.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_entra\_sso\_%'
	    OR option_name LIKE '\_transient\_timeout\_entra\_sso\_%'"
);

foreach ( array( 'entra_sso_oid', 'entra_sso_tid', 'entra_sso_upn', 'entra_sso_last_login', 'entra_sso_last_claims', 'entra_sso_role_reason' ) as $meta_key ) {
	delete_metadata( 'user', 0, $meta_key, '', true );
}
