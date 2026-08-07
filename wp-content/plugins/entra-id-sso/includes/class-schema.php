<?php
/**
 * Custom table definitions, installation and upgrades.
 *
 * All plugin data lives in dedicated tables rather than post meta. The synced
 * directory is relational, queried by department and name, and can run to tens
 * of thousands of rows -- storing that as post meta would force a JOIN per
 * attribute and make sorting and filtering impractical.
 *
 * Schema changes are applied by bumping DB_VERSION and adding a branch to
 * upgrade(). dbDelta() handles additive changes (new columns, new indexes) by
 * diffing the live table against the CREATE TABLE statement; anything
 * destructive (dropping or renaming a column, changing a key) must be written
 * explicitly, because dbDelta will not do it.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schema {

	/**
	 * Bump on every schema change and add a matching branch to upgrade().
	 */
	const DB_VERSION = '1.1.0';

	const OPTION_DB_VERSION = 'entra_sso_db_version';

	/**
	 * Synced Entra directory users.
	 *
	 * @return string
	 */
	public static function directory_table() {
		global $wpdb;
		return $wpdb->prefix . 'entra_sso_directory';
	}

	/**
	 * One row per sync run.
	 *
	 * @return string
	 */
	public static function sync_log_table() {
		global $wpdb;
		return $wpdb->prefix . 'entra_sso_sync_log';
	}

	/**
	 * Authentication and sync events.
	 *
	 * @return string
	 */
	public static function auth_log_table() {
		global $wpdb;
		return $wpdb->prefix . 'entra_sso_auth_log';
	}

	/**
	 * Create or update every table.
	 *
	 * Safe to call repeatedly -- dbDelta only issues the statements needed to
	 * bring the live schema in line with the definitions below.
	 *
	 * @return array Messages returned by dbDelta, useful for debugging.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$results         = array();

		/*
		 * dbDelta is fussy about formatting and will silently mis-parse anything
		 * that deviates: one column per line, two spaces after PRIMARY KEY, and
		 * every index must be given a name.
		 */

		$directory = self::directory_table();
		$results[] = dbDelta(
			"CREATE TABLE {$directory} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				object_id varchar(36) NOT NULL,
				user_principal_name varchar(255) NOT NULL DEFAULT '',
				display_name varchar(255) NOT NULL DEFAULT '',
				given_name varchar(100) NOT NULL DEFAULT '',
				surname varchar(100) NOT NULL DEFAULT '',
				mail varchar(255) NOT NULL DEFAULT '',
				job_title varchar(255) NOT NULL DEFAULT '',
				department varchar(255) NOT NULL DEFAULT '',
				office_location varchar(255) NOT NULL DEFAULT '',
				mobile_phone varchar(64) NOT NULL DEFAULT '',
				business_phones text NULL,
				manager_object_id varchar(36) NOT NULL DEFAULT '',
				account_enabled tinyint(1) NOT NULL DEFAULT 1,
				wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
				raw_payload longtext NULL,
				last_sync_run_id bigint(20) unsigned NULL DEFAULT NULL,
				synced_at datetime NULL DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				UNIQUE KEY object_id (object_id),
				KEY department (department(191)),
				KEY display_name (display_name(191)),
				KEY mail (mail(191)),
				KEY account_enabled (account_enabled),
				KEY wp_user_id (wp_user_id),
				KEY synced_at (synced_at)
			) {$charset_collate};"
		);

		$sync_log  = self::sync_log_table();
		$results[] = dbDelta(
			"CREATE TABLE {$sync_log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				status varchar(20) NOT NULL DEFAULT 'running',
				trigger_type varchar(20) NOT NULL DEFAULT 'cron',
				started_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				finished_at datetime NULL DEFAULT NULL,
				duration_ms int(10) unsigned NOT NULL DEFAULT 0,
				records_processed int(10) unsigned NOT NULL DEFAULT 0,
				records_created int(10) unsigned NOT NULL DEFAULT 0,
				records_updated int(10) unsigned NOT NULL DEFAULT 0,
				records_removed int(10) unsigned NOT NULL DEFAULT 0,
				api_requests int(10) unsigned NOT NULL DEFAULT 0,
				retry_count int(10) unsigned NOT NULL DEFAULT 0,
				error_code varchar(100) NOT NULL DEFAULT '',
				error_message text NULL,
				initiated_by bigint(20) unsigned NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY started_at (started_at),
				KEY trigger_type (trigger_type)
			) {$charset_collate};"
		);

		$auth_log  = self::auth_log_table();
		$results[] = dbDelta(
			"CREATE TABLE {$auth_log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				logged_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				level varchar(10) NOT NULL DEFAULT 'info',
				event varchar(100) NOT NULL DEFAULT '',
				message text NULL,
				context longtext NULL,
				wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
				object_id varchar(36) NOT NULL DEFAULT '',
				ip_address varchar(45) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY logged_at (logged_at),
				KEY level (level),
				KEY event (event),
				KEY wp_user_id (wp_user_id)
			) {$charset_collate};"
		);

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );

		return $results;
	}

	/**
	 * Run pending upgrades. Called on every load, and cheap when up to date.
	 */
	public static function maybe_upgrade() {
		$installed = get_option( self::OPTION_DB_VERSION, '0' );

		if ( version_compare( $installed, self::DB_VERSION, '>=' ) ) {
			return;
		}

		self::upgrade( $installed );
	}

	/**
	 * Apply schema migrations from $from up to DB_VERSION.
	 *
	 * install() is re-run first because dbDelta covers every additive change.
	 * Only destructive or data-transforming steps need explicit handling here.
	 *
	 * @param string $from Version currently installed.
	 */
	public static function upgrade( $from ) {
		self::install();

		// 1.0.0 kept the authentication log in an option-backed ring buffer.
		// Move anything still there into the table, then drop the option.
		if ( version_compare( $from, '1.1.0', '<' ) ) {
			self::migrate_log_option_to_table();
		}

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );

		Logger::log( 'info', sprintf( 'Database upgraded from %s to %s.', $from ? $from : 'none', self::DB_VERSION ), array(), 'schema.upgrade' );
	}

	/**
	 * One-time migration of the pre-1.1.0 option-based log.
	 */
	private static function migrate_log_option_to_table() {
		$legacy = get_option( 'entra_sso_log', array() );

		if ( ! is_array( $legacy ) || empty( $legacy ) ) {
			delete_option( 'entra_sso_log' );
			return;
		}

		global $wpdb;
		$table = self::auth_log_table();

		foreach ( $legacy as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$table,
				array(
					'logged_at' => gmdate( 'Y-m-d H:i:s', isset( $entry['time'] ) ? (int) $entry['time'] : time() ),
					'level'     => isset( $entry['level'] ) ? substr( (string) $entry['level'], 0, 10 ) : 'info',
					'event'     => 'legacy',
					'message'   => isset( $entry['message'] ) ? (string) $entry['message'] : '',
					'context'   => isset( $entry['context'] ) ? wp_json_encode( $entry['context'] ) : null,
				),
				array( '%s', '%s', '%s', '%s', '%s' )
			);
		}

		delete_option( 'entra_sso_log' );
	}

	/**
	 * @return bool True when every table is present.
	 */
	public static function tables_exist() {
		global $wpdb;

		foreach ( array( self::directory_table(), self::sync_log_table(), self::auth_log_table() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $found !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Drop every table. Used by uninstall.php only.
	 */
	public static function drop_tables() {
		global $wpdb;

		foreach ( array( self::directory_table(), self::sync_log_table(), self::auth_log_table() ) as $table ) {
			// Table names cannot be parameterised; these are built from
			// $wpdb->prefix and a literal, so there is no user input involved.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		delete_option( self::OPTION_DB_VERSION );
	}
}
