<?php
/**
 * Removes plugin data on uninstall.
 *
 * User accounts are deliberately left alone -- deleting them would take their
 * posts with them. Only the SSO linkage metadata is cleared.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'entra_sso_settings' );
delete_option( 'entra_sso_log' );

global $wpdb;

// Cached discovery/JWKS documents and any in-flight login state.
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_entra\_sso\_%'
	    OR option_name LIKE '\_transient\_timeout\_entra\_sso\_%'"
);

foreach ( array( 'entra_sso_oid', 'entra_sso_tid', 'entra_sso_upn', 'entra_sso_last_login', 'entra_sso_last_claims', 'entra_sso_role_reason' ) as $meta_key ) {
	delete_metadata( 'user', 0, $meta_key, '', true );
}
