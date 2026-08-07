<?php
/**
 * Settings screen.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	const PAGE_SLUG = 'entra-id-sso';
	const NONCE     = 'entra_sso_save_settings';

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_entra_sso_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_entra_sso_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_entra_sso_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ENTRA_SSO_FILE ), array( $this, 'action_links' ) );
	}

	public function add_menu() {
		add_options_page(
			'Entra ID SSO',
			'Entra ID SSO',
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * @param array $links
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">Settings</a>', esc_url( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ) )
		);
		return $links;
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

	/* ------------------------------------------------------------------ */

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to change these settings.' );
		}
		check_admin_referer( self::NONCE );

		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$out = array();

		$checkboxes = array(
			'enabled',
			'auto_create_users',
			'link_by_email',
			'deny_if_no_match',
			'sync_role_on_login',
			'force_sso',
			'logout_from_entra',
			'debug_logging',
		);
		foreach ( $checkboxes as $key ) {
			$out[ $key ] = empty( $raw[ $key ] ) ? 0 : 1;
		}

		$text = array( 'tenant_id', 'client_id', 'scopes', 'button_text', 'default_role' );
		foreach ( $text as $key ) {
			$out[ $key ] = isset( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
		}

		// Its own case, so the newlines separating one login per line survive.
		$out['excluded_user_logins'] = isset( $raw['excluded_user_logins'] )
			? sanitize_textarea_field( $raw['excluded_user_logins'] )
			: '';

		$out['post_login_redirect'] = isset( $raw['post_login_redirect'] )
			? esc_url_raw( trim( $raw['post_login_redirect'] ) )
			: '';

		// Only overwrite the stored secret when a new one was typed, so the
		// masked placeholder in the form cannot blank it out.
		if ( ! empty( $raw['client_secret'] ) && '________' !== $raw['client_secret'] ) {
			$out['client_secret'] = trim( sanitize_text_field( $raw['client_secret'] ) );
		}

		// Default role must be a real role on this site.
		if ( ! array_key_exists( $out['default_role'], Role_Mapper::wp_roles() ) ) {
			$out['default_role'] = 'subscriber';
		}

		$out['role_mappings'] = $this->sanitize_mappings( $raw );

		Settings::update( $out );

		// A changed tenant invalidates the cached discovery + key documents.
		$client = new OIDC_Client();
		$client->flush_cache();

		Logger::log( 'info', 'Settings saved.' );

		wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * @param array $raw
	 * @return array
	 */
	private function sanitize_mappings( array $raw ) {
		$sources = isset( $raw['mapping_source'] ) ? (array) $raw['mapping_source'] : array();
		$values  = isset( $raw['mapping_value'] ) ? (array) $raw['mapping_value'] : array();
		$roles   = isset( $raw['mapping_role'] ) ? (array) $raw['mapping_role'] : array();

		$valid_sources = array_keys( Role_Mapper::sources() );
		$valid_roles   = array_keys( Role_Mapper::wp_roles() );
		$out           = array();

		foreach ( $values as $i => $value ) {
			$value = sanitize_text_field( trim( (string) $value ) );
			if ( '' === $value ) {
				continue;
			}

			$source = isset( $sources[ $i ] ) ? sanitize_text_field( $sources[ $i ] ) : '';
			$role   = isset( $roles[ $i ] ) ? sanitize_text_field( $roles[ $i ] ) : '';

			if ( ! in_array( $source, $valid_sources, true ) || ! in_array( $role, $valid_roles, true ) ) {
				continue;
			}

			$out[] = array(
				'source' => $source,
				'value'  => $value,
				'role'   => $role,
			);
		}

		return $out;
	}

	public function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.' );
		}
		check_admin_referer( self::NONCE );

		$client = new OIDC_Client();
		$client->flush_cache();

		$discovery = $client->discovery( true );
		if ( is_wp_error( $discovery ) ) {
			set_transient( 'entra_sso_test_result', array( 'ok' => false, 'message' => $discovery->get_error_message() ), 60 );
			wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'tested' ) ) );
			exit;
		}

		$jwks = $client->jwks( true );
		if ( is_wp_error( $jwks ) ) {
			set_transient( 'entra_sso_test_result', array( 'ok' => false, 'message' => $jwks->get_error_message() ), 60 );
			wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'tested' ) ) );
			exit;
		}

		$message = sprintf(
			'Reached the tenant. Issuer: %s. Signing keys available: %d.',
			$discovery['issuer'],
			isset( $jwks['keys'] ) ? count( $jwks['keys'] ) : 0
		);

		set_transient( 'entra_sso_test_result', array( 'ok' => true, 'message' => $message ), 60 );

		wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'tested' ) ) );
		exit;
	}

	public function handle_clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.' );
		}
		check_admin_referer( self::NONCE );

		Logger::clear();

		wp_safe_redirect( $this->page_url( array( 'entra_notice' => 'log_cleared' ) ) );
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

	/* ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s        = Settings::all();
		$roles    = Role_Mapper::wp_roles();
		$sources  = Role_Mapper::sources();
		$mappings = ( new Role_Mapper( $s ) )->rules();

		if ( empty( $mappings ) ) {
			$mappings = array( array( 'source' => Role_Mapper::SOURCE_APP_ROLE, 'value' => '', 'role' => 'subscriber' ) );
		}

		?>
		<div class="wrap entra-sso-admin">
			<h1>Entra ID Single Sign-On</h1>

			<?php $this->render_notices(); ?>

			<div class="entra-sso-callout">
				<h2>Redirect URI</h2>
				<p>Register this exact value in your Entra app registration under <strong>Authentication &rarr; Web &rarr; Redirect URIs</strong>. It must match character for character.</p>
				<p><input type="text" class="entra-sso-copy" readonly value="<?php echo esc_attr( Settings::redirect_uri() ); ?>" onclick="this.select();"></p>
				<?php if ( ! get_option( 'permalink_structure' ) ) : ?>
					<p class="description">Your site uses plain permalinks, so the query-string form above is what the plugin sends. Switching to pretty permalinks changes this URI &mdash; update Entra if you do.</p>
				<?php endif; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="entra_sso_save">
				<?php wp_nonce_field( self::NONCE ); ?>

				<h2 class="title">Connection</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="enabled">Enable SSO</label></th>
						<td>
							<label><input type="checkbox" id="enabled" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> Show the Microsoft sign-in button and accept SSO logins</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tenant_id">Directory (tenant) ID</label></th>
						<td>
							<input type="text" id="tenant_id" name="tenant_id" class="regular-text code"
								value="<?php echo esc_attr( $s['tenant_id'] ); ?>"
								<?php disabled( Settings::is_locked_by_constant( 'tenant_id' ) ); ?>>
							<?php $this->constant_note( 'tenant_id', 'ENTRA_SSO_TENANT_ID' ); ?>
							<p class="description">The GUID from the app registration's Overview page. <code>common</code> and <code>organizations</code> also work for multi-tenant apps.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="client_id">Application (client) ID</label></th>
						<td>
							<input type="text" id="client_id" name="client_id" class="regular-text code"
								value="<?php echo esc_attr( $s['client_id'] ); ?>"
								<?php disabled( Settings::is_locked_by_constant( 'client_id' ) ); ?>>
							<?php $this->constant_note( 'client_id', 'ENTRA_SSO_CLIENT_ID' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="client_secret">Client secret</label></th>
						<td>
							<input type="password" id="client_secret" name="client_secret" class="regular-text code"
								autocomplete="new-password"
								placeholder="<?php echo $s['client_secret'] ? '________' : 'Paste the secret value'; ?>"
								<?php disabled( Settings::is_locked_by_constant( 'client_secret' ) ); ?>>
							<?php $this->constant_note( 'client_secret', 'ENTRA_SSO_CLIENT_SECRET' ); ?>
							<p class="description">
								Paste the secret <em>Value</em>, not the Secret ID. Leave blank to keep the stored one.
								For production, define <code>ENTRA_SSO_CLIENT_SECRET</code> in <code>wp-config.php</code> instead so the credential never reaches the database.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="scopes">Scopes</label></th>
						<td>
							<input type="text" id="scopes" name="scopes" class="regular-text code" value="<?php echo esc_attr( $s['scopes'] ); ?>">
							<p class="description"><code>openid profile email</code> is enough for sign-in and role mapping.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Connection test</th>
						<td>
							<?php
							// A link rather than a second submit button: two inputs
							// named "action" in one form is decided by document
							// order, which is too fragile to rely on.
							$test_url = wp_nonce_url(
								add_query_arg( 'action', 'entra_sso_test', admin_url( 'admin-post.php' ) ),
								self::NONCE
							);
							?>
							<a class="button <?php echo Settings::is_configured() ? '' : 'disabled'; ?>"
								href="<?php echo esc_url( $test_url ); ?>">
								Test tenant connection
							</a>
							<p class="description">Fetches the tenant's discovery document and signing keys. Does not test the client secret &mdash; only a real sign-in does that.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Role mapping</h2>
				<p>Rules are evaluated top to bottom and <strong>the first match wins</strong>, so put the most privileged rule first.</p>

				<table class="widefat striped entra-sso-mappings" id="entra-sso-mappings">
					<thead>
						<tr>
							<th style="width:28%">Match on</th>
							<th style="width:44%">Value</th>
							<th style="width:20%">WordPress role</th>
							<th style="width:8%"></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $mappings as $rule ) : ?>
						<tr>
							<td>
								<select name="mapping_source[]">
									<?php foreach ( $sources as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['source'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="text" name="mapping_value[]" class="large-text code" value="<?php echo esc_attr( $rule['value'] ); ?>" placeholder="WordPress.Admin  /  a1b2c3d4-...  /  contoso.com"></td>
							<td>
								<select name="mapping_role[]">
									<?php foreach ( $roles as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $rule['role'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><button type="button" class="button-link entra-sso-remove" aria-label="Remove rule">Remove</button></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" id="entra-sso-add-mapping">Add rule</button></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="default_role">Fallback role</label></th>
						<td>
							<select id="default_role" name="default_role">
								<?php foreach ( $roles as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s['default_role'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Given to authenticated users that no rule matched.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Unmatched users</th>
						<td>
							<label><input type="checkbox" name="deny_if_no_match" value="1" <?php checked( $s['deny_if_no_match'] ); ?>> Refuse sign-in instead of applying the fallback role</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Role sync</th>
						<td>
							<label><input type="checkbox" name="sync_role_on_login" value="1" <?php checked( $s['sync_role_on_login'] ); ?>> Re-apply the mapped role on every sign-in</label>
							<p class="description">Keeps WordPress in step with Entra. Turn off to let roles be managed by hand after the account exists. The plugin will never demote the last remaining administrator.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="excluded_user_logins">Never touch these logins</label></th>
						<td>
							<textarea id="excluded_user_logins" name="excluded_user_logins" rows="3" class="large-text code" placeholder="admin"><?php echo esc_textarea( $s['excluded_user_logins'] ); ?></textarea>
							<p class="description">One username per line. These keep password sign-in and are never re-roled by SSO &mdash; put your break-glass administrator here.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Accounts</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Provisioning</th>
						<td>
							<label><input type="checkbox" name="auto_create_users" value="1" <?php checked( $s['auto_create_users'] ); ?>> Create a WordPress account the first time someone signs in</label><br>
							<label><input type="checkbox" name="link_by_email" value="1" <?php checked( $s['link_by_email'] ); ?>> Link to an existing account when the email address matches</label>
							<p class="description">Matching by email is convenient but trusts the tenant's email claim. Turn it off if unverified addresses can exist in your directory.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Login experience</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="button_text">Button label</label></th>
						<td><input type="text" id="button_text" name="button_text" class="regular-text" value="<?php echo esc_attr( $s['button_text'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row">Password sign-in</th>
						<td>
							<label><input type="checkbox" name="force_sso" value="1" <?php checked( $s['force_sso'] ); ?>> Disable it &mdash; SSO only</label>
							<?php if ( $s['bypass_key'] ) : ?>
								<div class="entra-sso-callout entra-sso-callout--warn">
									<p><strong>Keep this emergency URL somewhere safe before you enable SSO-only.</strong> It re-enables the password form for 30 minutes in the browser that opens it.</p>
									<p><input type="text" class="entra-sso-copy" readonly value="<?php echo esc_attr( add_query_arg( 'entra_sso_bypass', $s['bypass_key'], wp_login_url() ) ); ?>" onclick="this.select();"></p>
								</div>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="post_login_redirect">After sign-in, go to</label></th>
						<td>
							<input type="url" id="post_login_redirect" name="post_login_redirect" class="regular-text code" value="<?php echo esc_attr( $s['post_login_redirect'] ); ?>" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>">
							<p class="description">Leave blank to send users who can edit content to the dashboard, and everyone else to the home page.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Logout</th>
						<td>
							<label><input type="checkbox" name="logout_from_entra" value="1" <?php checked( $s['logout_from_entra'] ); ?>> Also end the Entra ID session when logging out of WordPress</label>
							<p class="description">With this off, logging out then clicking sign-in again returns instantly without a prompt, because the Entra session is still live.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Diagnostics</th>
						<td>
							<label><input type="checkbox" name="debug_logging" value="1" <?php checked( $s['debug_logging'] ); ?>> Record each step of the sign-in flow in the log below</label>
						</td>
					</tr>
				</table>

				<?php submit_button( 'Save settings' ); ?>
			</form>

			<?php $this->render_log(); ?>
		</div>

		<script>
		( function () {
			var table = document.getElementById( 'entra-sso-mappings' );
			var add   = document.getElementById( 'entra-sso-add-mapping' );
			if ( ! table || ! add ) { return; }

			var body = table.querySelector( 'tbody' );

			add.addEventListener( 'click', function () {
				var row = body.rows[ body.rows.length - 1 ].cloneNode( true );
				row.querySelectorAll( 'input' ).forEach( function ( input ) { input.value = ''; } );
				body.appendChild( row );
			} );

			body.addEventListener( 'click', function ( event ) {
				if ( ! event.target.classList.contains( 'entra-sso-remove' ) ) { return; }
				if ( body.rows.length === 1 ) {
					// Keep one blank row so the table never disappears.
					event.target.closest( 'tr' ).querySelectorAll( 'input' ).forEach( function ( i ) { i.value = ''; } );
					return;
				}
				event.target.closest( 'tr' ).remove();
			} );
		}() );
		</script>
		<?php
	}

	/**
	 * @param string $key
	 * @param string $constant
	 */
	private function constant_note( $key, $constant ) {
		if ( ! Settings::is_locked_by_constant( $key ) ) {
			return;
		}
		printf(
			'<p class="description"><strong>Set by the %s constant in wp-config.php.</strong> Edit it there to change this value.</p>',
			esc_html( $constant )
		);
	}

	private function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['entra_notice'] ) ? sanitize_key( wp_unslash( $_GET['entra_notice'] ) ) : '';

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
		}

		if ( 'log_cleared' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>Log cleared.</p></div>';
		}

		if ( 'tested' === $notice ) {
			$result = get_transient( 'entra_sso_test_result' );
			delete_transient( 'entra_sso_test_result' );
			if ( is_array( $result ) ) {
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
					$result['ok'] ? 'success' : 'error',
					esc_html( $result['message'] )
				);
			}
		}

		if ( Settings::get( 'enabled' ) && ! Settings::is_configured() ) {
			echo '<div class="notice notice-warning"><p>SSO is switched on but the tenant ID, client ID or client secret is still missing, so the sign-in button stays hidden.</p></div>';
		}
	}

	private function render_log() {
		$entries = Logger::entries( array( 'limit' => 50 ) );
		?>
		<h2 class="title">Sign-in log</h2>
		<?php if ( empty( $entries ) ) : ?>
			<p class="description">Nothing logged yet. Attempt a sign-in and the steps will appear here.</p>
		<?php else : ?>
			<table class="widefat striped entra-sso-log">
				<thead>
					<tr><th style="width:150px">Time</th><th style="width:70px">Level</th><th style="width:120px">Event</th><th>Detail</th></tr>
				</thead>
				<tbody>
				<?php
				foreach ( $entries as $entry ) :
					// Stored as UTC; render in the site's timezone.
					$timestamp = strtotime( $entry['logged_at'] . ' UTC' );
					$context   = $entry['context'] ? json_decode( $entry['context'], true ) : null;
					?>
					<tr class="entra-sso-log--<?php echo esc_attr( $entry['level'] ); ?>">
						<td><?php echo esc_html( $timestamp ? wp_date( 'Y-m-d H:i:s', $timestamp ) : $entry['logged_at'] ); ?></td>
						<td><?php echo esc_html( strtoupper( $entry['level'] ) ); ?></td>
						<td><code><?php echo esc_html( $entry['event'] ); ?></code></td>
						<td>
							<?php echo esc_html( $entry['message'] ); ?>
							<?php if ( $context ) : ?>
								<pre><?php echo esc_html( wp_json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
				<input type="hidden" name="action" value="entra_sso_clear_log">
				<?php wp_nonce_field( self::NONCE ); ?>
				<button type="submit" class="button">Clear log</button>
			</form>
		<?php endif;
	}
}
