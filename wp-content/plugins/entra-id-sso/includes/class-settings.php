<?php
/**
 * Settings storage and accessors.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION = 'entra_sso_settings';

	/**
	 * Every setting the plugin understands, with its default.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Connection.
			'enabled'              => 0,
			'tenant_id'            => '',
			'client_id'            => '',
			'client_secret'        => '',
			'scopes'               => 'openid profile email',

			// Login UI.
			'button_text'          => 'Sign in with Microsoft',
			'force_sso'            => 0,
			'bypass_key'           => '',

			// Provisioning.
			'auto_create_users'    => 1,
			'link_by_email'        => 1,

			// Roles.
			'default_role'         => 'subscriber',
			'deny_if_no_match'     => 0,
			'sync_role_on_login'   => 1,
			'role_mappings'        => array(),
			'excluded_user_logins' => '',

			// Session.
			'logout_from_entra'    => 1,
			'post_login_redirect'  => '',

			// Directory sync (Microsoft Graph).
			'graph_base_url'       => 'https://graph.microsoft.com/v1.0',
			'login_base_url'       => 'https://login.microsoftonline.com',
			'sync_enabled'         => 0,
			'sync_interval'        => 'hourly',
			'sync_page_size'       => 999,
			'sync_remove_missing'  => 1,
			'directory_require_login' => 1,

			// Diagnostics.
			'debug_logging'        => 1,
			'log_retention_days'   => 90,
		);
	}

	/**
	 * All settings, merged over defaults, with wp-config.php constants taking
	 * precedence over anything stored in the database.
	 *
	 * Putting the secret in wp-config.php is the recommended deployment: it keeps
	 * the credential out of the database and out of any DB dump you share.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$settings = array_merge( self::defaults(), $saved );

		if ( defined( 'ENTRA_SSO_TENANT_ID' ) && ENTRA_SSO_TENANT_ID ) {
			$settings['tenant_id'] = ENTRA_SSO_TENANT_ID;
		}
		if ( defined( 'ENTRA_SSO_CLIENT_ID' ) && ENTRA_SSO_CLIENT_ID ) {
			$settings['client_id'] = ENTRA_SSO_CLIENT_ID;
		}
		if ( defined( 'ENTRA_SSO_CLIENT_SECRET' ) && ENTRA_SSO_CLIENT_SECRET ) {
			$settings['client_secret'] = ENTRA_SSO_CLIENT_SECRET;
		}

		// Endpoint overrides. Needed for the sovereign clouds, whose Graph and
		// login hosts differ from the commercial ones (graph.microsoft.us,
		// microsoftgraph.chinacloudapi.cn), and used by the local mock API that
		// makes the sync demonstrable without a tenant.
		if ( defined( 'ENTRA_SSO_GRAPH_BASE' ) && ENTRA_SSO_GRAPH_BASE ) {
			$settings['graph_base_url'] = untrailingslashit( ENTRA_SSO_GRAPH_BASE );
		}
		if ( defined( 'ENTRA_SSO_LOGIN_BASE' ) && ENTRA_SSO_LOGIN_BASE ) {
			$settings['login_base_url'] = untrailingslashit( ENTRA_SSO_LOGIN_BASE );
		}

		return $settings;
	}

	/**
	 * True when either endpoint has been pointed away from Microsoft's own
	 * hosts. The admin screen shows a warning when so, because a sync silently
	 * talking to somewhere unexpected would be a nasty thing to discover late.
	 *
	 * @return bool
	 */
	public static function uses_custom_endpoints() {
		$defaults = self::defaults();
		$current  = self::all();

		return $current['graph_base_url'] !== $defaults['graph_base_url']
			|| $current['login_base_url'] !== $defaults['login_base_url'];
	}

	/**
	 * @param string $key
	 * @param mixed  $fallback
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * True when a given value comes from a constant and therefore cannot be
	 * edited in the admin screen.
	 *
	 * @param string $key
	 * @return bool
	 */
	public static function is_locked_by_constant( $key ) {
		$map = array(
			'tenant_id'     => 'ENTRA_SSO_TENANT_ID',
			'client_id'     => 'ENTRA_SSO_CLIENT_ID',
			'client_secret' => 'ENTRA_SSO_CLIENT_SECRET',
		);
		return isset( $map[ $key ] ) && defined( $map[ $key ] ) && constant( $map[ $key ] );
	}

	/**
	 * @param array $values Partial set of values to merge in.
	 */
	public static function update( array $values ) {
		$current = get_option( self::OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		update_option( self::OPTION, array_merge( self::defaults(), $current, $values ) );
	}

	/**
	 * Whether we have enough to attempt a login.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$s = self::all();
		return ! empty( $s['tenant_id'] ) && ! empty( $s['client_id'] ) && ! empty( $s['client_secret'] );
	}

	/**
	 * @return bool
	 */
	public static function is_active() {
		return self::get( 'enabled' ) && self::is_configured();
	}

	/**
	 * The exact redirect URI that must be registered in Entra ID.
	 *
	 * Uses the pretty path when permalinks allow it and falls back to a query
	 * string otherwise. The admin screen displays whichever one is live so the
	 * value pasted into Entra always matches what we actually send.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( '/entra-sso/callback/' );
		}
		return home_url( '/?entra_sso=callback' );
	}

	/**
	 * URL that starts the login flow.
	 *
	 * @param string $redirect_to Where to send the user after a successful login.
	 * @return string
	 */
	public static function login_url( $redirect_to = '' ) {
		$args = array( 'action' => 'entra_sso_login' );
		if ( $redirect_to ) {
			// Raw, not pre-encoded: add_query_arg() encodes it, and encoding
			// twice here would leave the destination escaped after PHP decodes
			// $_GET once on the way back in.
			$args['redirect_to'] = $redirect_to;
		}
		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * Logins that SSO must never touch, so a break-glass local administrator
	 * always survives a bad role mapping.
	 *
	 * @return string[]
	 */
	public static function excluded_logins() {
		$raw = (string) self::get( 'excluded_user_logins', '' );
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = strtolower( $line );
			}
		}
		return $out;
	}
}
