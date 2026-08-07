<?php
/**
 * Orchestrates a directory sync run.
 *
 * Fetch-then-commit: the entire directory is retrieved into memory and only
 * written once every page has succeeded. If Graph is unavailable, throttled
 * past the retry budget, or returns a partial result, nothing is written and
 * the previously synced data stays exactly as it was. The alternative --
 * streaming rows in as they arrive -- would leave the directory half-updated
 * after an outage, and the reconciliation pass would then delete everyone who
 * happened to be on an unfetched page.
 *
 * The memory cost is roughly 2 KB per user, so a 20,000-person directory needs
 * about 40 MB during the run. Raise the PHP memory limit or lower the page size
 * for directories substantially larger than that.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sync_Service {

	/**
	 * A run still open after this long is treated as dead.
	 */
	const STALE_RUN_SECONDS = 900;

	/** @var array */
	private $settings;

	/** @var Directory_Repository */
	private $directory;

	/** @var Sync_Log_Repository */
	private $log;

	public function __construct( array $settings = null ) {
		$this->settings  = null === $settings ? Settings::all() : $settings;
		$this->directory = new Directory_Repository();
		$this->log       = new Sync_Log_Repository();
	}

	/**
	 * Execute a sync.
	 *
	 * @param string $trigger 'cron' or 'manual'.
	 * @param int    $user_id Who initiated it, for manual runs.
	 * @return array|\WP_Error Summary on success.
	 */
	public function run( $trigger = 'cron', $user_id = 0 ) {
		if ( empty( $this->settings['sync_enabled'] ) ) {
			return new \WP_Error( 'entra_sso_sync_disabled', 'Directory sync is turned off in the plugin settings.' );
		}

		if ( ! Schema::tables_exist() ) {
			return new \WP_Error( 'entra_sso_sync_no_tables', 'The plugin database tables are missing. Deactivate and reactivate the plugin to create them.' );
		}

		// Tidy up anything a previous crash left open, then refuse to start if a
		// genuine run is still in flight. Two concurrent syncs would each think
		// the other's records were stale and fight over the reconciliation pass.
		$this->log->close_stale_runs( self::STALE_RUN_SECONDS );

		if ( $this->log->is_running( self::STALE_RUN_SECONDS ) ) {
			return new \WP_Error( 'entra_sso_sync_in_progress', 'A sync is already running. Wait for it to finish before starting another.' );
		}

		$run_id = $this->log->start( $trigger, $user_id );

		if ( ! $run_id ) {
			return new \WP_Error( 'entra_sso_sync_log_failed', 'Could not open a sync log entry, so the run was abandoned.' );
		}

		Logger::log( 'info', sprintf( 'Directory sync started (%s).', $trigger ), array( 'run_id' => $run_id ), 'sync.started' );

		$graph = new Graph_Client( $this->settings );

		// --- Fetch phase. Nothing is written to the directory table here. ---
		$records = $graph->fetch_all_users( isset( $this->settings['sync_page_size'] ) ? (int) $this->settings['sync_page_size'] : 999 );

		if ( is_wp_error( $records ) ) {
			$this->log->finish(
				$run_id,
				array(
					'status'        => Sync_Log_Repository::STATUS_FAILED,
					'api_requests'  => $graph->request_count(),
					'retry_count'   => $graph->retry_count(),
					'error_code'    => $records->get_error_code(),
					'error_message' => $records->get_error_message(),
				)
			);

			Logger::log(
				'error',
				'Directory sync failed; the previously synced data has been left untouched. ' . $records->get_error_message(),
				array(
					'run_id' => $run_id,
					'code'   => $records->get_error_code(),
				),
				'sync.failed'
			);

			return $records;
		}

		if ( empty( $records ) ) {
			// An empty directory is almost always a permissions problem rather
			// than a genuinely empty tenant, so treat it as a failure instead of
			// deleting every stored record.
			$this->log->finish(
				$run_id,
				array(
					'status'        => Sync_Log_Repository::STATUS_FAILED,
					'api_requests'  => $graph->request_count(),
					'retry_count'   => $graph->retry_count(),
					'error_code'    => 'empty_result',
					'error_message' => 'Graph returned no users. Existing data was kept. Check that the app registration has the User.Read.All application permission with admin consent granted.',
				)
			);

			Logger::log( 'error', 'Directory sync returned zero users; existing data kept.', array( 'run_id' => $run_id ), 'sync.failed' );

			return new \WP_Error( 'entra_sso_sync_empty', 'Graph returned no users. Existing data was kept.' );
		}

		// --- Commit phase. The fetch succeeded in full, so it is safe to write. ---
		$created = 0;
		$updated = 0;
		$failed  = 0;

		foreach ( $records as $record ) {
			$result = $this->directory->upsert( $record, $run_id );

			if ( 'created' === $result ) {
				++$created;
			} elseif ( 'updated' === $result ) {
				++$updated;
			} else {
				++$failed;
			}
		}

		// Anyone not stamped with this run's ID is no longer in the directory.
		$removed = 0;
		if ( ! empty( $this->settings['sync_remove_missing'] ) ) {
			$removed = $this->directory->remove_not_in_run( $run_id );
		}

		$status = $failed > 0 ? Sync_Log_Repository::STATUS_PARTIAL : Sync_Log_Repository::STATUS_SUCCESS;

		$summary = array(
			'status'            => $status,
			'records_processed' => count( $records ),
			'records_created'   => $created,
			'records_updated'   => $updated,
			'records_removed'   => $removed,
			'api_requests'      => $graph->request_count(),
			'retry_count'       => $graph->retry_count(),
			'error_code'        => $failed > 0 ? 'partial_write' : '',
			'error_message'     => $failed > 0 ? sprintf( '%d record(s) could not be written to the database.', $failed ) : '',
		);

		$this->log->finish( $run_id, $summary );

		Logger::log(
			$failed > 0 ? 'warn' : 'info',
			sprintf(
				'Directory sync finished: %d processed, %d created, %d updated, %d removed.',
				count( $records ),
				$created,
				$updated,
				$removed
			),
			array( 'run_id' => $run_id ),
			'sync.finished'
		);

		// Housekeeping, so the log tables cannot grow without bound.
		$keep_days = isset( $this->settings['log_retention_days'] ) ? (int) $this->settings['log_retention_days'] : 90;
		$this->log->purge_older_than( $keep_days );
		Logger::purge_older_than( $keep_days );

		$summary['run_id'] = $run_id;

		return $summary;
	}

	/**
	 * Figures for the admin dashboard.
	 *
	 * @return array
	 */
	public function status() {
		$latest     = $this->log->latest();
		$successful = $this->log->last_successful();

		return array(
			'total_records'  => $this->directory->total(),
			'last_synced_at' => $this->directory->last_synced_at(),
			'latest_run'     => $latest,
			'last_success'   => $successful,
			'next_run'       => wp_next_scheduled( Scheduler::HOOK ),
			'is_running'     => $this->log->is_running( self::STALE_RUN_SECONDS ),
		);
	}
}
