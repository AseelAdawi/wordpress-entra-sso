<?php
/**
 * Event log, backed by a custom table.
 *
 * Superseded the option-backed ring buffer used in 1.0.0: an option is loaded
 * in full on every request that touches it, cannot be queried by level or date,
 * and is capped at whatever the buffer size happens to be. Schema::upgrade()
 * migrates any surviving entries across.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Logger {

	/**
	 * Context keys whose values must never be written to the log.
	 */
	const REDACT = array( 'client_secret', 'code', 'code_verifier', 'id_token', 'access_token', 'refresh_token', 'authorization' );

	/**
	 * Cached result of the table-exists check, so a missing table does not cost
	 * a SHOW TABLES on every log call.
	 *
	 * @var bool|null
	 */
	private static $table_ready = null;

	/**
	 * Record an event.
	 *
	 * Errors are always stored. Everything else is stored only when diagnostics
	 * are switched on, so a busy site is not writing a row per page view.
	 *
	 * @param string $level   info|warn|error
	 * @param string $message Human-readable summary.
	 * @param array  $context Structured detail. Credentials are redacted.
	 * @param string $event   Machine-readable event name, e.g. 'sync.finished'.
	 */
	public static function log( $level, $message, array $context = array(), $event = '' ) {
		if ( 'error' !== $level && ! Settings::get( 'debug_logging' ) ) {
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && 'error' === $level ) {
			error_log( '[entra-id-sso] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		if ( ! self::table_ready() ) {
			return;
		}

		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::auth_log_table(),
			array(
				'logged_at'  => current_time( 'mysql', true ),
				'level'      => substr( (string) $level, 0, 10 ),
				'event'      => substr( (string) $event, 0, 100 ),
				'message'    => (string) $message,
				'context'    => $context ? wp_json_encode( self::redact( $context ) ) : null,
				'wp_user_id' => get_current_user_id() ? get_current_user_id() : null,
				'object_id'  => isset( $context['oid'] ) ? substr( (string) $context['oid'], 0, 36 ) : '',
				'ip_address' => self::client_ip(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * @return bool
	 */
	private static function table_ready() {
		if ( null !== self::$table_ready ) {
			return self::$table_ready;
		}

		global $wpdb;

		$table = Schema::auth_log_table();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		self::$table_ready = ( $found === $table );

		return self::$table_ready;
	}

	/**
	 * Strip credential-shaped values out of a context array, at any depth.
	 *
	 * @param array $context
	 * @return array
	 */
	private static function redact( array $context ) {
		foreach ( $context as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), self::REDACT, true ) ) {
				$context[ $key ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$context[ $key ] = self::redact( $value );
			}
		}

		return $context;
	}

	/**
	 * Best-effort client IP.
	 *
	 * REMOTE_ADDR only. Forwarded-for headers are attacker-controlled unless a
	 * known proxy is validated first, and a spoofable value in an audit log is
	 * worse than no value.
	 *
	 * @return string
	 */
	private static function client_ip() {
		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		$ip = filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return $ip ? substr( $ip, 0, 45 ) : '';
	}

	/**
	 * Recent entries, newest first.
	 *
	 * @param array $args {
	 *     @type int    $limit
	 *     @type string $level Filter to one level.
	 *     @type string $event Filter by event prefix, e.g. 'sync.'.
	 * }
	 * @return array
	 */
	public static function entries( array $args = array() ) {
		if ( ! self::table_ready() ) {
			return array();
		}

		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'limit' => 50,
				'level' => '',
				'event' => '',
			)
		);

		$table   = Schema::auth_log_table();
		$clauses = array();
		$params  = array();

		if ( $args['level'] ) {
			$clauses[] = 'level = %s';
			$params[]  = (string) $args['level'];
		}

		if ( $args['event'] ) {
			$clauses[] = 'event LIKE %s';
			$params[]  = $wpdb->esc_like( (string) $args['event'] ) . '%';
		}

		$where    = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';
		$params[] = max( 1, min( 500, (int) $args['limit'] ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY logged_at DESC, id DESC LIMIT %d", $params ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * @return int
	 */
	public static function clear() {
		if ( ! self::table_ready() ) {
			return 0;
		}

		global $wpdb;

		$table = Schema::auth_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( "DELETE FROM {$table}" );
	}

	/**
	 * Drop entries older than the retention window.
	 *
	 * @param int $keep_days
	 * @return int
	 */
	public static function purge_older_than( $keep_days = 90 ) {
		if ( ! self::table_ready() ) {
			return 0;
		}

		global $wpdb;

		$table  = Schema::auth_log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $keep_days * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE logged_at < %s", $cutoff ) );
	}
}
