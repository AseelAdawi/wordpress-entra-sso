<?php
/**
 * Directory sync admin screen.
 *
 * Shows the last run, the number of synced records, the run log, and a
 * "Run Sync Now" button. Every state-changing action is a POST guarded by both
 * a nonce (proves the request came from our form) and a capability check
 * (proves this user is allowed to do it) -- neither substitutes for the other.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sync_Admin {

	const PAGE_SLUG  = 'entra-id-sso-sync';
	const NONCE      = 'entra_sso_sync_action';
	const CAPABILITY = 'manage_options';

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_entra_sso_run_sync', array( $this, 'handle_run_sync' ) );
		add_action( 'admin_post_entra_sso_save_sync', array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add_menu() {
		add_submenu_page(
			'options-general.php',
			'Directory Sync',
			'Directory Sync',
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * @param string $hook
	 */
	public function enqueue( $hook ) {
		if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'entra-sso-admin', ENTRA_SSO_URL . 'assets/admin.css', array(), ENTRA_SSO_VERSION );
	}

	/* ------------------------------------------------------------------
	 * Actions
	 * --------------------------------------------------------------- */

	/**
	 * "Run Sync Now".
	 *
	 * Runs synchronously so the administrator sees the outcome immediately.
	 * A large directory can take a while, hence the raised time limit.
	 */
	public function handle_run_sync() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to run a directory sync.', 'entra-id-sso' ), 403 );
		}

		check_admin_referer( self::NONCE );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$service = new Sync_Service();
		$result  = $service->run( 'manual', get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			set_transient(
				'entra_sso_sync_notice',
				array(
					'ok'      => false,
					'message' => $result->get_error_message(),
				),
				60
			);
		} else {
			set_transient(
				'entra_sso_sync_notice',
				array(
					'ok'      => true,
					'message' => sprintf(
						'Sync complete: %d records processed (%d new, %d updated, %d removed) in %d API request(s).',
						$result['records_processed'],
						$result['records_created'],
						$result['records_updated'],
						$result['records_removed'],
						$result['api_requests']
					),
				),
				60
			);
		}

		wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'sync' ) ) );
		exit;
	}

	/**
	 * Save the sync settings.
	 */
	public function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'entra-id-sso' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$interval = isset( $raw['sync_interval'] ) ? sanitize_key( $raw['sync_interval'] ) : 'hourly';
		if ( ! array_key_exists( $interval, Scheduler::available_intervals() ) ) {
			$interval = 'hourly';
		}

		$page_size = isset( $raw['sync_page_size'] ) ? absint( $raw['sync_page_size'] ) : 999;
		$page_size = max( 1, min( 999, $page_size ) );

		$retention = isset( $raw['log_retention_days'] ) ? absint( $raw['log_retention_days'] ) : 90;
		$retention = max( 1, min( 3650, $retention ) );

		Settings::update(
			array(
				'sync_enabled'            => empty( $raw['sync_enabled'] ) ? 0 : 1,
				'sync_interval'           => $interval,
				'sync_page_size'          => $page_size,
				'sync_remove_missing'     => empty( $raw['sync_remove_missing'] ) ? 0 : 1,
				'directory_require_login' => empty( $raw['directory_require_login'] ) ? 0 : 1,
				'log_retention_days'      => $retention,
			)
		);

		Scheduler::sync_schedule_with_settings();

		wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * @param array $args
	 * @return string
	 */
	private function page_url( array $args = array() ) {
		return add_query_arg(
			array_merge( array( 'page' => self::PAGE_SLUG ), $args ),
			admin_url( 'options-general.php' )
		);
	}

	/* ------------------------------------------------------------------
	 * View
	 * --------------------------------------------------------------- */

	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = Settings::all();
		$service  = new Sync_Service( $settings );
		$status   = $service->status();
		$log_repo = new Sync_Log_Repository();
		$runs     = $log_repo->recent( 20 );

		?>
		<div class="wrap entra-sso-admin">
			<h1>Directory Sync</h1>
			<p class="description">Pulls your Microsoft Entra ID user directory into a WordPress database table on a schedule, so it can be displayed on the intranet without calling Microsoft Graph on every page view.</p>

			<?php $this->render_notices(); ?>

			<?php if ( ! Schema::tables_exist() ) : ?>
				<div class="notice notice-error"><p><strong>The plugin database tables are missing.</strong> Deactivate and reactivate the plugin to create them.</p></div>
			<?php endif; ?>

			<?php if ( ! Settings::is_configured() ) : ?>
				<div class="notice notice-warning"><p>The tenant ID, client ID or client secret is missing. Sync cannot authenticate until those are set on the <a href="<?php echo esc_url( admin_url( 'options-general.php?page=entra-id-sso' ) ); ?>">Entra ID SSO</a> screen.</p></div>
			<?php endif; ?>

			<?php if ( Settings::uses_custom_endpoints() ) : ?>
				<div class="notice notice-warning">
					<p>
						<strong>This site is not syncing from Microsoft Graph.</strong>
						Requests go to <code><?php echo esc_html( $settings['graph_base_url'] ); ?></code>
						(tokens: <code><?php echo esc_html( $settings['login_base_url'] ); ?></code>).
					</p>
					<p>
						That is expected when using the bundled mock API for a demo, or when targeting a sovereign cloud.
						Otherwise, clear <code>ENTRA_SSO_GRAPH_BASE</code> and <code>ENTRA_SSO_LOGIN_BASE</code> from your environment.
					</p>
				</div>
			<?php endif; ?>

			<h2 class="title">Status</h2>
			<div class="entra-sso-cards">
				<?php
				$this->card( 'Records in directory', number_format_i18n( $status['total_records'] ) );
				$this->card( 'Last successful sync', $this->format_time( $status['last_synced_at'] ) );
				$this->card( 'Next scheduled run', $status['next_run'] ? $this->format_timestamp( $status['next_run'] ) : 'Not scheduled' );
				$this->card( 'Schedule', Settings::get( 'sync_enabled' ) ? $this->interval_label( $settings['sync_interval'] ) : 'Disabled' );
				?>
			</div>

			<?php if ( $status['is_running'] ) : ?>
				<div class="notice notice-info"><p>A sync is currently running.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:18px 0">
				<input type="hidden" name="action" value="entra_sso_run_sync">
				<?php wp_nonce_field( self::NONCE ); ?>
				<button type="submit" class="button button-primary button-hero" <?php disabled( ! Settings::is_configured() || $status['is_running'] ); ?>>
					Run Sync Now
				</button>
				<span class="description" style="margin-left:10px">Runs immediately in this request. A large directory may take a minute.</span>
			</form>

			<h2 class="title">Settings</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="entra_sso_save_sync">
				<?php wp_nonce_field( self::NONCE ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Scheduled sync</th>
						<td>
							<label><input type="checkbox" name="sync_enabled" value="1" <?php checked( $settings['sync_enabled'] ); ?>> Keep the directory up to date automatically</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sync_interval">Frequency</label></th>
						<td>
							<select id="sync_interval" name="sync_interval">
								<?php foreach ( Scheduler::available_intervals() as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['sync_interval'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">WP-Cron only fires when the site receives traffic. On a quiet intranet, drive <code>wp-cron.php</code> from a real system cron instead &mdash; see <code>docs/05-graph-sync.md</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sync_page_size">Records per API request</label></th>
						<td>
							<input type="number" id="sync_page_size" name="sync_page_size" min="1" max="999" value="<?php echo esc_attr( $settings['sync_page_size'] ); ?>" class="small-text">
							<p class="description">Graph allows up to 999. Lower it only if the sync is exhausting PHP's memory limit.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Departed users</th>
						<td>
							<label><input type="checkbox" name="sync_remove_missing" value="1" <?php checked( $settings['sync_remove_missing'] ); ?>> Remove records that no longer exist in Entra ID</label>
							<p class="description">Only ever applied after a completely successful fetch, so an outage cannot empty the directory.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Directory visibility</th>
						<td>
							<label><input type="checkbox" name="directory_require_login" value="1" <?php checked( $settings['directory_require_login'] ); ?>> Only show the directory to signed-in users</label>
							<p class="description">Staff names, job titles and email addresses are personal data. Leave this on unless the site is genuinely internal-only at the network level.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="log_retention_days">Keep logs for</label></th>
						<td>
							<input type="number" id="log_retention_days" name="log_retention_days" min="1" max="3650" value="<?php echo esc_attr( $settings['log_retention_days'] ); ?>" class="small-text"> days
							<p class="description">Older sync and authentication log rows are deleted at the end of each successful run.</p>
						</td>
					</tr>
				</table>

				<?php submit_button( 'Save sync settings' ); ?>
			</form>

			<h2 class="title">Sync history</h2>
			<?php $this->render_runs( $runs ); ?>
		</div>
		<?php
	}

	/**
	 * @param string $label
	 * @param string $value
	 */
	private function card( $label, $value ) {
		printf(
			'<div class="entra-sso-card"><span class="entra-sso-card__label">%s</span><strong class="entra-sso-card__value">%s</strong></div>',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	/**
	 * @param array $runs
	 */
	private function render_runs( array $runs ) {
		if ( empty( $runs ) ) {
			echo '<p class="description">No sync has run yet.</p>';
			return;
		}
		?>
		<table class="widefat striped entra-sso-log">
			<thead>
				<tr>
					<th>Started</th>
					<th>Status</th>
					<th>Trigger</th>
					<th>Duration</th>
					<th>Processed</th>
					<th>New</th>
					<th>Updated</th>
					<th>Removed</th>
					<th>Requests</th>
					<th>Retries</th>
					<th>Error</th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $runs as $run ) : ?>
				<tr class="entra-sso-log--<?php echo esc_attr( $this->row_class( $run['status'] ) ); ?>">
					<td><?php echo esc_html( $this->format_time( $run['started_at'] ) ); ?></td>
					<td><strong><?php echo esc_html( ucfirst( $run['status'] ) ); ?></strong></td>
					<td><?php echo esc_html( $run['trigger_type'] ); ?></td>
					<td><?php echo $run['duration_ms'] ? esc_html( number_format_i18n( $run['duration_ms'] / 1000, 1 ) . 's' ) : '&mdash;'; ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['records_processed'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['records_created'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['records_updated'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['records_removed'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['api_requests'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $run['retry_count'] ) ); ?></td>
					<td>
						<?php if ( ! empty( $run['error_message'] ) ) : ?>
							<code><?php echo esc_html( $run['error_code'] ); ?></code><br>
							<?php echo esc_html( $run['error_message'] ); ?>
						<?php else : ?>
							&mdash;
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param string $status
	 * @return string
	 */
	private function row_class( $status ) {
		if ( Sync_Log_Repository::STATUS_FAILED === $status ) {
			return 'error';
		}
		if ( Sync_Log_Repository::STATUS_PARTIAL === $status ) {
			return 'warn';
		}
		return 'info';
	}

	/**
	 * @param string $key
	 * @return string
	 */
	private function interval_label( $key ) {
		$intervals = Scheduler::available_intervals();
		return isset( $intervals[ $key ] ) ? $intervals[ $key ] : $key;
	}

	/**
	 * Stored datetimes are UTC; render them in the site's timezone.
	 *
	 * @param string|null $mysql_datetime
	 * @return string
	 */
	private function format_time( $mysql_datetime ) {
		if ( ! $mysql_datetime || '0000-00-00 00:00:00' === $mysql_datetime ) {
			return 'Never';
		}

		return $this->format_timestamp( strtotime( $mysql_datetime . ' UTC' ) );
	}

	/**
	 * @param int $timestamp
	 * @return string
	 */
	private function format_timestamp( $timestamp ) {
		if ( ! $timestamp ) {
			return 'Never';
		}

		return wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	private function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['entra_notice'] ) ? sanitize_key( wp_unslash( $_GET['entra_notice'] ) ) : '';

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Sync settings saved.</p></div>';
		}

		if ( 'sync' === $notice ) {
			$result = get_transient( 'entra_sso_sync_notice' );
			delete_transient( 'entra_sso_sync_notice' );

			if ( is_array( $result ) ) {
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
					$result['ok'] ? 'success' : 'error',
					esc_html( $result['message'] )
				);
			}
		}
	}
}
