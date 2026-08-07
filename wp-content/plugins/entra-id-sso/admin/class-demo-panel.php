<?php
/**
 * Surfaces, inside wp-admin, what Entra ID said about a user and what the
 * plugin did with it.
 *
 * This exists so the SSO result is visible on screen -- during the demo
 * recording, and afterwards when someone asks why a user landed on a role.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Demo_Panel {

	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );
		add_filter( 'manage_users_columns', array( $this, 'add_users_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_users_column' ), 10, 3 );
		add_action( 'show_user_profile', array( $this, 'render_profile_section' ) );
		add_action( 'edit_user_profile', array( $this, 'render_profile_section' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_badge' ), 100 );
	}

	public function add_dashboard_widget() {
		wp_add_dashboard_widget(
			'entra_sso_identity',
			'Your sign-in',
			array( $this, 'render_dashboard_widget' )
		);
	}

	public function render_dashboard_widget() {
		$user = wp_get_current_user();
		$oid  = get_user_meta( $user->ID, User_Manager::META_OID, true );

		if ( ! $oid ) {
			echo '<p>You are signed in with a WordPress password, not through Entra ID.</p>';
			printf(
				'<p><strong>Role:</strong> %s</p>',
				esc_html( $this->role_names( $user ) )
			);
			return;
		}

		$claims = get_user_meta( $user->ID, User_Manager::META_LAST_CLAIMS, true );
		$reason = get_user_meta( $user->ID, User_Manager::META_ROLE_REASON, true );
		$when   = get_user_meta( $user->ID, User_Manager::META_LAST_LOGIN, true );

		$rows = array(
			'Signed in as'    => (string) get_user_meta( $user->ID, User_Manager::META_UPN, true ),
			'WordPress role'  => $this->role_names( $user ),
			'Entra object ID' => $oid,
			'Tenant'          => (string) get_user_meta( $user->ID, User_Manager::META_TID, true ),
		);

		if ( is_array( $claims ) && ! empty( $claims['roles'] ) ) {
			$rows['App roles in token'] = implode( ', ', (array) $claims['roles'] );
		}
		if ( is_array( $claims ) && ! empty( $claims['groups'] ) ) {
			$rows['Groups in token'] = implode( ', ', (array) $claims['groups'] );
		}
		if ( $reason ) {
			$rows['How the role was decided'] = $reason;
		}
		if ( $when ) {
			$rows['Last sign-in'] = wp_date( 'Y-m-d H:i:s', (int) $when );
		}

		echo '<table class="entra-sso-userinfo widefat striped"><tbody>';
		foreach ( $rows as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			printf(
				'<tr><th scope="row">%s</th><td>%s</td></tr>',
				esc_html( $label ),
				esc_html( (string) $value )
			);
		}
		echo '</tbody></table>';

		wp_enqueue_style( 'entra-sso-login', ENTRA_SSO_URL . 'assets/login.css', array(), ENTRA_SSO_VERSION );
	}

	/**
	 * @param array $columns
	 * @return array
	 */
	public function add_users_column( $columns ) {
		$columns['entra_sso'] = 'Entra SSO';
		return $columns;
	}

	/**
	 * @param string $output
	 * @param string $column
	 * @param int    $user_id
	 * @return string
	 */
	public function render_users_column( $output, $column, $user_id ) {
		if ( 'entra_sso' !== $column ) {
			return $output;
		}

		$upn = get_user_meta( $user_id, User_Manager::META_UPN, true );
		if ( ! $upn ) {
			return '<span style="color:#8c8f94">&mdash;</span>';
		}

		$when = get_user_meta( $user_id, User_Manager::META_LAST_LOGIN, true );

		return sprintf(
			'%s%s',
			esc_html( $upn ),
			$when ? '<br><span style="color:#8c8f94">' . esc_html( wp_date( 'Y-m-d H:i', (int) $when ) ) . '</span>' : ''
		);
	}

	/**
	 * @param \WP_User $user
	 */
	public function render_profile_section( $user ) {
		$oid = get_user_meta( $user->ID, User_Manager::META_OID, true );
		if ( ! $oid ) {
			return;
		}

		$claims = get_user_meta( $user->ID, User_Manager::META_LAST_CLAIMS, true );
		$reason = get_user_meta( $user->ID, User_Manager::META_ROLE_REASON, true );
		?>
		<h2>Entra ID single sign-on</h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">Object ID</th>
				<td><code><?php echo esc_html( $oid ); ?></code></td>
			</tr>
			<tr>
				<th scope="row">Tenant</th>
				<td><code><?php echo esc_html( (string) get_user_meta( $user->ID, User_Manager::META_TID, true ) ); ?></code></td>
			</tr>
			<tr>
				<th scope="row">Signed in as</th>
				<td><code><?php echo esc_html( (string) get_user_meta( $user->ID, User_Manager::META_UPN, true ) ); ?></code></td>
			</tr>
			<?php if ( $reason ) : ?>
			<tr>
				<th scope="row">Role decision</th>
				<td><?php echo esc_html( $reason ); ?></td>
			</tr>
			<?php endif; ?>
			<?php if ( is_array( $claims ) && ! empty( $claims ) ) : ?>
			<tr>
				<th scope="row">Claims from the last token</th>
				<td><pre style="margin:0;padding:10px;background:#f6f7f7;border:1px solid #dcdcde;overflow:auto"><?php
					echo esc_html( wp_json_encode( $claims, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				?></pre></td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * A small badge in the toolbar naming the current role, so the recording
	 * shows it without needing to open a settings screen.
	 *
	 * @param \WP_Admin_Bar $bar
	 */
	public function add_admin_bar_badge( $bar ) {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$user = wp_get_current_user();
		$oid  = get_user_meta( $user->ID, User_Manager::META_OID, true );

		$bar->add_node(
			array(
				'id'     => 'entra-sso-role',
				'parent' => 'top-secondary',
				'title'  => sprintf(
					'%s%s',
					$oid ? '&#128274; ' : '',
					esc_html( $this->role_names( $user ) )
				),
				'href'   => admin_url( 'profile.php' ),
				'meta'   => array(
					'title' => $oid
						? 'Signed in through Entra ID'
						: 'Signed in with a WordPress password',
				),
			)
		);
	}

	/**
	 * @param \WP_User $user
	 * @return string
	 */
	private function role_names( \WP_User $user ) {
		$all   = Role_Mapper::wp_roles();
		$names = array();
		foreach ( (array) $user->roles as $slug ) {
			$names[] = isset( $all[ $slug ] ) ? $all[ $slug ] : $slug;
		}
		return $names ? implode( ', ', $names ) : 'No role';
	}
}
