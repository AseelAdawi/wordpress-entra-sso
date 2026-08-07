<?php
/**
 * Maps an Entra identity onto a WordPress user account.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_Manager {

	const META_OID         = 'entra_sso_oid';
	const META_TID         = 'entra_sso_tid';
	const META_UPN         = 'entra_sso_upn';
	const META_LAST_LOGIN  = 'entra_sso_last_login';
	const META_LAST_CLAIMS = 'entra_sso_last_claims';
	const META_ROLE_REASON = 'entra_sso_role_reason';

	/** @var array */
	private $settings;

	public function __construct( array $settings = null ) {
		$this->settings = null === $settings ? Settings::all() : $settings;
	}

	/**
	 * Find or create the WordPress user for a validated set of claims, then
	 * bring their role into line with the mapping rules.
	 *
	 * @param array $claims
	 * @return array|\WP_Error  [ 'user' => WP_User, 'role' => string, 'reason' => string, 'created' => bool ]
	 */
	public function provision( array $claims ) {
		$oid   = isset( $claims['oid'] ) ? (string) $claims['oid'] : (string) $claims['sub'];
		$email = self::email_from_claims( $claims );

		$mapper     = new Role_Mapper( $this->settings );
		$resolution = $mapper->resolve( $claims );

		if ( null === $resolution['role'] ) {
			return new \WP_Error( 'entra_sso_access_denied', $resolution['reason'] );
		}

		$user    = $this->find_user( $oid, $email );
		$created = false;

		if ( ! $user ) {
			if ( empty( $this->settings['auto_create_users'] ) ) {
				return new \WP_Error(
					'entra_sso_no_account',
					'No WordPress account exists for this Entra user and automatic account creation is turned off.'
				);
			}

			$user = $this->create_user( $claims, $email, $resolution['role'] );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
			$created = true;
		}

		// Never let SSO reshape a protected break-glass account.
		if ( in_array( strtolower( $user->user_login ), Settings::excluded_logins(), true ) ) {
			$resolution['reason'] = sprintf(
				'"%s" is on the SSO exclusion list; its existing role was left untouched.',
				$user->user_login
			);
			$resolution['role'] = implode( ', ', $user->roles );
		} elseif ( ! $created && ! empty( $this->settings['sync_role_on_login'] ) ) {
			$applied = $this->apply_role( $user, $resolution['role'] );
			if ( is_wp_error( $applied ) ) {
				$resolution['reason'] .= ' (not applied: ' . $applied->get_error_message() . ')';
				$resolution['role']    = implode( ', ', $user->roles );
			}
		}

		$this->store_profile( $user, $claims, $resolution );

		return array(
			'user'    => $user,
			'role'    => $resolution['role'],
			'reason'  => $resolution['reason'],
			'created' => $created,
		);
	}

	/**
	 * Look a user up by immutable Entra object ID first, falling back to email.
	 *
	 * @param string $oid
	 * @param string $email
	 * @return \WP_User|null
	 */
	private function find_user( $oid, $email ) {
		if ( $oid ) {
			$found = get_users(
				array(
					'meta_key'   => self::META_OID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $oid,           // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'number'     => 1,
					'fields'     => 'all',
				)
			);
			if ( ! empty( $found[0] ) ) {
				return $found[0];
			}
		}

		if ( $email && ! empty( $this->settings['link_by_email'] ) ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				return $user;
			}
		}

		return null;
	}

	/**
	 * @param array  $claims
	 * @param string $email
	 * @param string $role
	 * @return \WP_User|\WP_Error
	 */
	private function create_user( array $claims, $email, $role ) {
		if ( '' === $email ) {
			return new \WP_Error(
				'entra_sso_no_email',
				'Entra ID did not return an email address for this user, so an account cannot be created. Add the "email" optional claim to the app registration.'
			);
		}

		$login = $this->unique_login( $claims, $email );

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 48, true, true ),
				'display_name' => isset( $claims['name'] ) ? (string) $claims['name'] : $login,
				'first_name'   => isset( $claims['given_name'] ) ? (string) $claims['given_name'] : '',
				'last_name'    => isset( $claims['family_name'] ) ? (string) $claims['family_name'] : '',
				'role'         => $role,
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		Logger::log(
			'info',
			sprintf( 'Provisioned new WordPress account "%s" with role "%s".', $login, $role ),
			array( 'user_id' => $user_id )
		);

		return get_user_by( 'id', $user_id );
	}

	/**
	 * Derive a unique, valid WordPress login from the claims.
	 *
	 * @param array  $claims
	 * @param string $email
	 * @return string
	 */
	private function unique_login( array $claims, $email ) {
		$candidates = array();

		foreach ( array( 'preferred_username', 'upn', 'email' ) as $claim ) {
			if ( ! empty( $claims[ $claim ] ) ) {
				$candidates[] = (string) $claims[ $claim ];
			}
		}
		$candidates[] = $email;

		$base = '';
		foreach ( $candidates as $candidate ) {
			$base = sanitize_user( $candidate, true );
			if ( '' !== $base ) {
				break;
			}
		}

		if ( '' === $base ) {
			$base = 'entra-user';
		}

		$base  = substr( $base, 0, 60 );
		$login = $base;
		$n     = 2;

		while ( username_exists( $login ) ) {
			$login = substr( $base, 0, 55 ) . '-' . $n;
			++$n;
		}

		return $login;
	}

	/**
	 * Set the user's role, refusing any change that would leave the site with
	 * no administrator at all.
	 *
	 * @param \WP_User $user
	 * @param string   $role
	 * @return true|\WP_Error
	 */
	private function apply_role( \WP_User $user, $role ) {
		$current = (array) $user->roles;

		if ( in_array( $role, $current, true ) && 1 === count( $current ) ) {
			return true; // Already correct.
		}

		$is_demoting_admin = in_array( 'administrator', $current, true ) && 'administrator' !== $role;

		if ( $is_demoting_admin && $this->administrator_count() <= 1 ) {
			return new \WP_Error(
				'entra_sso_last_admin',
				'refusing to demote the only remaining administrator'
			);
		}

		$user->set_role( $role );

		Logger::log(
			'info',
			sprintf(
				'Role for "%s" changed from [%s] to [%s].',
				$user->user_login,
				implode( ', ', $current ),
				$role
			),
			array( 'user_id' => $user->ID )
		);

		return true;
	}

	/**
	 * @return int
	 */
	private function administrator_count() {
		$counts = count_users();
		return isset( $counts['avail_roles']['administrator'] ) ? (int) $counts['avail_roles']['administrator'] : 0;
	}

	/**
	 * Persist identity and the audit trail the demo panel renders.
	 *
	 * @param \WP_User $user
	 * @param array    $claims
	 * @param array    $resolution
	 */
	private function store_profile( \WP_User $user, array $claims, array $resolution ) {
		$oid = isset( $claims['oid'] ) ? (string) $claims['oid'] : (string) $claims['sub'];

		update_user_meta( $user->ID, self::META_OID, $oid );
		update_user_meta( $user->ID, self::META_TID, isset( $claims['tid'] ) ? (string) $claims['tid'] : '' );
		update_user_meta( $user->ID, self::META_UPN, self::upn_from_claims( $claims ) );
		update_user_meta( $user->ID, self::META_LAST_LOGIN, time() );
		update_user_meta( $user->ID, self::META_ROLE_REASON, $resolution['reason'] );

		// Only the claims worth showing -- not the raw token.
		$interesting = array( 'oid', 'tid', 'name', 'preferred_username', 'email', 'upn', 'roles', 'groups', 'given_name', 'family_name' );
		$snapshot    = array();
		foreach ( $interesting as $key ) {
			if ( isset( $claims[ $key ] ) ) {
				$snapshot[ $key ] = $claims[ $key ];
			}
		}
		update_user_meta( $user->ID, self::META_LAST_CLAIMS, $snapshot );

		// Point the synced directory row at this WordPress account, so the admin
		// can see which synced people have actually signed in. Guarded because
		// sign-in must keep working whether or not a sync has ever run.
		if ( $oid && Schema::tables_exist() ) {
			$directory = new Directory_Repository();
			$directory->link_wp_user( $oid, $user->ID );
		}
	}

	/**
	 * @param array $claims
	 * @return string
	 */
	public static function email_from_claims( array $claims ) {
		foreach ( array( 'email', 'preferred_username', 'upn' ) as $key ) {
			if ( ! empty( $claims[ $key ] ) && is_email( $claims[ $key ] ) ) {
				return sanitize_email( (string) $claims[ $key ] );
			}
		}
		return '';
	}

	/**
	 * @param array $claims
	 * @return string
	 */
	public static function upn_from_claims( array $claims ) {
		foreach ( array( 'upn', 'preferred_username', 'email' ) as $key ) {
			if ( ! empty( $claims[ $key ] ) ) {
				return sanitize_text_field( (string) $claims[ $key ] );
			}
		}
		return '';
	}
}
