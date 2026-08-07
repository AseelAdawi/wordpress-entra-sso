<?php
/**
 * Data access for the sync run log.
 *
 * A run is recorded in two steps: a row is opened with status "running" before
 * the first API call, and closed when the run ends. A row still marked
 * "running" long after its start time therefore means the process died
 * mid-sync -- a fatal error or a killed worker -- which is exactly the failure
 * an end-of-run-only log would hide.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sync_Log_Repository {

	const STATUS_RUNNING = 'running';
	const STATUS_SUCCESS = 'success';
	const STATUS_PARTIAL = 'partial';
	const STATUS_FAILED  = 'failed';

	/**
	 * Open a run.
	 *
	 * @param string $trigger 'cron' or 'manual'.
	 * @param int    $user_id Who pressed the button, for manual runs.
	 * @return int Row ID, or 0 on failure.
	 */
	public function start( $trigger = 'cron', $user_id = 0 ) {
		global $wpdb;

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::sync_log_table(),
			array(
				'status'       => self::STATUS_RUNNING,
				'trigger_type' => in_array( $trigger, array( 'cron', 'manual' ), true ) ? $trigger : 'cron',
				'started_at'   => current_time( 'mysql', true ),
				'initiated_by' => $user_id ? (int) $user_id : null,
			),
			array( '%s', '%s', '%s', '%d' )
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Close a run.
	 *
	 * @param int   $id
	 * @param array $data {
	 *     @type string $status
	 *     @type int    $records_processed
	 *     @type int    $records_created
	 *     @type int    $records_updated
	 *     @type int    $records_removed
	 *     @type int    $api_requests
	 *     @type int    $retry_count
	 *     @type string $error_code
	 *     @type string $error_message
	 * }
	 * @return bool
	 */
	public function finish( $id, array $data ) {
		global $wpdb;

		$id = (int) $id;
		if ( $id <= 0 ) {
			return false;
		}

		$started = $this->started_timestamp( $id );

		$row = array(
			'status'            => isset( $data['status'] ) ? $data['status'] : self::STATUS_SUCCESS,
			'finished_at'       => current_time( 'mysql', true ),
			'duration_ms'       => $started ? max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ) : 0,
			'records_processed' => isset( $data['records_processed'] ) ? (int) $data['records_processed'] : 0,
			'records_created'   => isset( $data['records_created'] ) ? (int) $data['records_created'] : 0,
			'records_updated'   => isset( $data['records_updated'] ) ? (int) $data['records_updated'] : 0,
			'records_removed'   => isset( $data['records_removed'] ) ? (int) $data['records_removed'] : 0,
			'api_requests'      => isset( $data['api_requests'] ) ? (int) $data['api_requests'] : 0,
			'retry_count'       => isset( $data['retry_count'] ) ? (int) $data['retry_count'] : 0,
			'error_code'        => isset( $data['error_code'] ) ? substr( (string) $data['error_code'], 0, 100 ) : '',
			'error_message'     => isset( $data['error_message'] ) ? (string) $data['error_message'] : null,
		);

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::sync_log_table(),
			$row,
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Duration is measured against the stored start time rather than a value
	 * carried in memory, so it stays correct if the caller retries.
	 *
	 * @param int $id
	 * @return float|null Unix timestamp as a float.
	 */
	private function started_timestamp( $id ) {
		global $wpdb;

		$table = Schema::sync_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$started = $wpdb->get_var( $wpdb->prepare( "SELECT started_at FROM {$table} WHERE id = %d", (int) $id ) );

		if ( ! $started || '0000-00-00 00:00:00' === $started ) {
			return null;
		}

		return (float) strtotime( $started . ' UTC' );
	}

	/**
	 * @param int $limit
	 * @return array
	 */
	public function recent( $limit = 20 ) {
		global $wpdb;

		$table = Schema::sync_log_table();
		$limit = max( 1, min( 200, (int) $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY started_at DESC, id DESC LIMIT %d", $limit ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), (array) $rows );
	}

	/**
	 * @return array|null
	 */
	public function last_successful() {
		global $wpdb;

		$table = Schema::sync_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status IN ( %s, %s ) ORDER BY finished_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_SUCCESS,
				self::STATUS_PARTIAL
			),
			ARRAY_A
		);

		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * @return array|null
	 */
	public function latest() {
		$rows = $this->recent( 1 );
		return $rows ? $rows[0] : null;
	}

	/**
	 * True when a run is currently open, used to stop overlapping syncs.
	 *
	 * @param int $stale_after Seconds after which a "running" row is assumed dead.
	 * @return bool
	 */
	public function is_running( $stale_after = 900 ) {
		global $wpdb;

		$table  = Schema::sync_log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $stale_after );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE status = %s AND started_at > %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_RUNNING,
				$cutoff
			)
		);

		return $count > 0;
	}

	/**
	 * Close out rows abandoned by a crashed process.
	 *
	 * @param int $stale_after Seconds.
	 * @return int Rows closed.
	 */
	public function close_stale_runs( $stale_after = 900 ) {
		global $wpdb;

		$table  = Schema::sync_log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $stale_after );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, error_code = %s, error_message = %s, finished_at = %s
				 WHERE status = %s AND started_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_FAILED,
				'abandoned',
				'The sync process stopped without finishing. It was most likely killed by a PHP timeout or a fatal error.',
				current_time( 'mysql', true ),
				self::STATUS_RUNNING,
				$cutoff
			)
		);
	}

	/**
	 * Trim the log so it cannot grow without bound.
	 *
	 * @param int $keep_days
	 * @return int Rows removed.
	 */
	public function purge_older_than( $keep_days = 90 ) {
		global $wpdb;

		$table  = Schema::sync_log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $keep_days * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE started_at < %s AND status <> %s", $cutoff, self::STATUS_RUNNING ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * @param array $row
	 * @return array
	 */
	private function hydrate( array $row ) {
		foreach ( array( 'id', 'duration_ms', 'records_processed', 'records_created', 'records_updated', 'records_removed', 'api_requests', 'retry_count' ) as $int ) {
			$row[ $int ] = isset( $row[ $int ] ) ? (int) $row[ $int ] : 0;
		}

		$row['initiated_by'] = $row['initiated_by'] ? (int) $row['initiated_by'] : 0;

		return $row;
	}
}
