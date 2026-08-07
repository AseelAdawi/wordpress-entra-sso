<?php
/**
 * WP-Cron scheduling for the directory sync.
 *
 * WP-Cron is request-triggered, not a real daemon: with no traffic, nothing
 * runs. For an intranet that can be quiet overnight, wire a real system cron to
 * wp-cron.php and set DISABLE_WP_CRON -- see docs/05-graph-sync.md.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Scheduler {

	/**
	 * Action fired on each scheduled run.
	 */
	const HOOK = 'entra_sso_run_directory_sync';

	/**
	 * Custom interval names this plugin adds to WordPress.
	 */
	const INTERVAL_15MIN = 'entra_sso_15min';
	const INTERVAL_30MIN = 'entra_sso_30min';

	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_intervals' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( self::HOOK, array( $this, 'run_scheduled_sync' ) );
	}

	/**
	 * WordPress ships hourly, twicedaily and daily. Add the shorter ones an
	 * intranet directory tends to want.
	 *
	 * @param array $schedules
	 * @return array
	 */
	public function add_intervals( $schedules ) {
		$schedules[ self::INTERVAL_15MIN ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (Entra ID SSO)',
		);

		$schedules[ self::INTERVAL_30MIN ] = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => 'Every 30 minutes (Entra ID SSO)',
		);

		return $schedules;
	}

	/**
	 * Intervals offered in the settings UI.
	 *
	 * @return array Recurrence key => label.
	 */
	public static function available_intervals() {
		return array(
			self::INTERVAL_15MIN => 'Every 15 minutes',
			self::INTERVAL_30MIN => 'Every 30 minutes',
			'hourly'             => 'Hourly',
			'twicedaily'         => 'Twice daily',
			'daily'              => 'Daily',
		);
	}

	/**
	 * Cron callback.
	 */
	public function run_scheduled_sync() {
		$service = new Sync_Service();
		$result  = $service->run( 'cron' );

		if ( is_wp_error( $result ) ) {
			// Already recorded in the sync log by Sync_Service; nothing further
			// to do here beyond not throwing inside cron.
			return;
		}
	}

	/**
	 * Put the event on the schedule, replacing any existing one whose
	 * recurrence no longer matches the settings.
	 *
	 * @param string $recurrence Optional override.
	 */
	public static function schedule( $recurrence = '' ) {
		if ( ! $recurrence ) {
			$recurrence = (string) Settings::get( 'sync_interval', 'hourly' );
		}

		if ( ! array_key_exists( $recurrence, self::available_intervals() ) ) {
			$recurrence = 'hourly';
		}

		$existing = wp_get_scheduled_event( self::HOOK );

		if ( $existing ) {
			if ( $existing->schedule === $recurrence ) {
				return; // Already correct.
			}
			self::unschedule();
		}

		// First run one interval from now rather than immediately, so saving
		// settings does not kick off a sync the administrator did not ask for.
		wp_schedule_event( time() + MINUTE_IN_SECONDS, $recurrence, self::HOOK );

		Logger::log( 'info', sprintf( 'Directory sync scheduled (%s).', $recurrence ), array(), 'sync.scheduled' );
	}

	/**
	 * Remove every instance of the event.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Bring the schedule in line with the current settings. Called after the
	 * settings screen saves.
	 */
	public static function sync_schedule_with_settings() {
		if ( Settings::get( 'sync_enabled' ) ) {
			self::schedule();
			return;
		}

		self::unschedule();
		Logger::log( 'info', 'Directory sync unscheduled (sync disabled).', array(), 'sync.unscheduled' );
	}

	/**
	 * @return int|false Unix timestamp of the next run.
	 */
	public static function next_run() {
		return wp_next_scheduled( self::HOOK );
	}
}
