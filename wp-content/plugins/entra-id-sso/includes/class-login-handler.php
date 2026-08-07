<?php
/**
 * Drives the browser-facing half of the flow: the button, the redirect out to
 * Entra ID, the callback, and logout.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Login_Handler {

	const STATE_COOKIE  = 'entra_sso_state';
	const BYPASS_COOKIE = 'entra_sso_bypass';

	public function register() {
		// Start the flow. `login_form_{action}` fires early on wp-login.php.
		add_action( 'login_form_entra_sso_login', array( $this, 'start_login' ) );

		// Handle the redirect back from Entra. Runs on `init` rather than through
		// the rewrite system so it works even if rewrite rules were never flushed.
		add_action( 'init', array( $this, 'maybe_handle_callback' ), 1 );

		// Login screen UI.
		add_action( 'login_enqueue_scripts', array( $this, 'login_styles' ) );
		add_action( 'login_form', array( $this, 'render_login_button' ) );
		add_filter( 'login_message', array( $this, 'render_login_message' ) );

		// Force-SSO enforcement.
		add_action( 'login_init', array( $this, 'maybe_capture_bypass' ) );
		add_filter( 'authenticate', array( $this, 'maybe_block_password_login' ), 30, 3 );

		// Logout.
		add_action( 'wp_logout', array( $this, 'maybe_logout_from_entra' ), 10, 1 );

		// Front-end helpers.
		add_action( 'wp_enqueue_scripts', array( $this, 'front_styles' ) );
		add_shortcode( 'entra_sso_login_button', array( $this, 'shortcode_login_button' ) );
		add_shortcode( 'entra_sso_logout_button', array( $this, 'shortcode_logout_button' ) );
		add_shortcode( 'entra_sso_userinfo', array( $this, 'shortcode_userinfo' ) );
	}

	/**
	 * The shortcodes emit .entra-sso-* markup on the front end, where the login
	 * screen's stylesheet is not loaded. Register it always so a shortcode can
	 * enqueue it late, and enqueue it up front on pages that use one.
	 */
	public function front_styles() {
		wp_register_style( 'entra-sso-login', ENTRA_SSO_URL . 'assets/login.css', array(), ENTRA_SSO_VERSION );

		if ( ! is_singular() ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		foreach ( array( 'entra_sso_login_button', 'entra_sso_logout_button', 'entra_sso_userinfo' ) as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				wp_enqueue_style( 'entra-sso-login' );
				return;
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Step 1 -- leave for Entra ID
	 * ------------------------------------------------------------------ */

	public function start_login() {
		if ( ! Settings::is_active() ) {
			$this->fail_to_login( 'Entra ID SSO is not enabled or not fully configured.' );
		}

		$redirect_to = '';
		if ( isset( $_GET['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$redirect_to = esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$client  = new OIDC_Client();
		$request = $client->build_authorization_request( $redirect_to );

		if ( is_wp_error( $request ) ) {
			Logger::log( 'error', 'Could not build the authorization request: ' . $request->get_error_message() );
			$this->fail_to_login( $request->get_error_message() );
		}

		$this->set_cookie( self::STATE_COOKIE, $request['state'], time() + ( 15 * MINUTE_IN_SECONDS ) );

		Logger::log( 'info', 'Redirecting to Entra ID for authentication.', array( 'redirect_to' => $redirect_to ) );

		// Not wp_redirect(): the destination is an external IdP, and wp_redirect
		// would strip it unless login.microsoftonline.com were allow-listed.
		header( 'Location: ' . $request['url'], true, 302 );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Step 2 -- come back from Entra ID
	 * ------------------------------------------------------------------ */

	/**
	 * @return bool True when this request is the OIDC callback.
	 */
	private function is_callback_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['entra_sso'] ) && 'callback' === $_GET['entra_sso'] ) {
			return true;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		return is_string( $path ) && preg_match( '#/entra-sso/callback/?$#', $path );
	}

	public function maybe_handle_callback() {
		if ( ! $this->is_callback_request() ) {
			return;
		}

		nocache_headers();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		// Entra reported a problem instead of issuing a code.
		if ( isset( $_GET['error'] ) ) {
			$error       = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			$description = isset( $_GET['error_description'] )
				? sanitize_text_field( wp_unslash( $_GET['error_description'] ) )
				: '';
			$first_line  = trim( strtok( $description, "\r\n" ) );

			Logger::log( 'error', 'Entra ID returned an error: ' . $error, array( 'description' => $first_line ) );
			$this->fail_to_login( sprintf( 'Entra ID returned "%s". %s', $error, $first_line ) );
		}

		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $code || '' === $state ) {
			$this->fail_to_login( 'The response from Entra ID was missing its authorization code or state.' );
		}

		// CSRF check, browser side: the state must match the cookie we set when
		// this browser started the flow.
		$cookie_state = isset( $_COOKIE[ self::STATE_COOKIE ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ self::STATE_COOKIE ] ) )
			: '';
		$this->clear_cookie( self::STATE_COOKIE );

		if ( '' === $cookie_state || ! hash_equals( $cookie_state, $state ) ) {
			Logger::log( 'error', 'State cookie did not match the state returned by Entra ID.' );
			$this->fail_to_login( 'This sign-in could not be verified as originating from your browser. Please try again.' );
		}

		$client = new OIDC_Client();

		// CSRF check, server side. Also single-use: replaying the code fails here.
		$stored = $client->consume_state( $state );
		if ( is_wp_error( $stored ) ) {
			Logger::log( 'error', 'State lookup failed: ' . $stored->get_error_message() );
			$this->fail_to_login( $stored->get_error_message() );
		}

		$tokens = $client->exchange_code( $code, $stored['code_verifier'] );
		if ( is_wp_error( $tokens ) ) {
			Logger::log( 'error', 'Token exchange failed: ' . $tokens->get_error_message() );
			$this->fail_to_login( $tokens->get_error_message() );
		}

		$claims = $client->validate_id_token( $tokens['id_token'], $stored['nonce'] );
		if ( is_wp_error( $claims ) ) {
			Logger::log( 'error', 'ID token rejected: ' . $claims->get_error_message() );
			$this->fail_to_login( $claims->get_error_message() );
		}

		Logger::log(
			'info',
			sprintf( 'ID token validated for %s.', User_Manager::upn_from_claims( $claims ) ),
			array(
				'oid'    => isset( $claims['oid'] ) ? $claims['oid'] : '',
				'roles'  => isset( $claims['roles'] ) ? $claims['roles'] : array(),
				'groups' => isset( $claims['groups'] ) ? $claims['groups'] : array(),
			)
		);

		$manager = new User_Manager();
		$result  = $manager->provision( $claims );

		if ( is_wp_error( $result ) ) {
			Logger::log( 'error', 'Provisioning failed: ' . $result->get_error_message() );
			$this->fail_to_login( $result->get_error_message() );
		}

		$user = $result['user'];

		wp_set_current_user( $user->ID, $user->user_login );
		wp_set_auth_cookie( $user->ID, false );
		do_action( 'wp_login', $user->user_login, $user );

		Logger::log(
			'info',
			sprintf(
				'Signed in "%s" as %s. %s',
				$user->user_login,
				$result['role'],
				$result['reason']
			),
			array( 'user_id' => $user->ID )
		);

		$destination = $this->resolve_destination( $stored['redirect_to'], $user );

		wp_safe_redirect( $destination );
		exit;
	}

	/**
	 * Where to land the user after a successful sign-in.
	 *
	 * @param string    $requested
	 * @param \WP_User  $user
	 * @return string
	 */
	private function resolve_destination( $requested, \WP_User $user ) {
		$configured = (string) Settings::get( 'post_login_redirect', '' );

		if ( $requested ) {
			$destination = $requested;
		} elseif ( $configured ) {
			$destination = $configured;
		} elseif ( user_can( $user, 'edit_posts' ) ) {
			$destination = admin_url();
		} else {
			// Subscribers have nothing to do in wp-admin; send them to the site.
			$destination = home_url( '/' );
		}

		/** Filter the post-login destination. */
		$destination = apply_filters( 'entra_sso_login_redirect', $destination, $user );

		return $destination;
	}

	/* ---------------------------------------------------------------------
	 * Login screen presentation
	 * ------------------------------------------------------------------ */

	public function login_styles() {
		wp_enqueue_style( 'entra-sso-login', ENTRA_SSO_URL . 'assets/login.css', array(), ENTRA_SSO_VERSION );

		if ( Settings::is_active() && Settings::get( 'force_sso' ) && ! $this->bypass_active() ) {
			// Hiding rather than removing keeps wp-login.php's own markup intact;
			// the authenticate filter is what actually enforces this.
			echo '<style id="entra-sso-force">#loginform p:not(.entra-sso-wrap), #loginform .user-pass-wrap, #nav a[href*="lostpassword"], #loginform .forgetmenot, #loginform .submit { display: none !important; }</style>';
		}
	}

	public function render_login_button() {
		if ( ! Settings::is_active() ) {
			return;
		}

		$redirect_to = isset( $_REQUEST['redirect_to'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';

		echo '<p class="entra-sso-wrap">';
		echo $this->button_html( $redirect_to ); // phpcs:ignore WordPress.Security.EscapingOutput.OutputNotEscaped
		if ( ! Settings::get( 'force_sso' ) || $this->bypass_active() ) {
			echo '<span class="entra-sso-divider">or sign in with a WordPress account</span>';
		}
		echo '</p>';
	}

	/**
	 * @param string $redirect_to
	 * @return string
	 */
	private function button_html( $redirect_to = '' ) {
		$label = Settings::get( 'button_text' );
		if ( ! $label ) {
			$label = 'Sign in with Microsoft';
		}

		return sprintf(
			'<a class="entra-sso-button" href="%s">%s<span>%s</span></a>',
			esc_url( Settings::login_url( $redirect_to ) ),
			$this->microsoft_logo(),
			esc_html( $label )
		);
	}

	/**
	 * The four-square Microsoft mark, inline so it needs no external request.
	 *
	 * @return string
	 */
	private function microsoft_logo() {
		return '<svg class="entra-sso-logo" width="18" height="18" viewBox="0 0 21 21" aria-hidden="true" focusable="false">'
			. '<rect x="0" y="0" width="10" height="10" fill="#f25022"/>'
			. '<rect x="11" y="0" width="10" height="10" fill="#7fba00"/>'
			. '<rect x="0" y="11" width="10" height="10" fill="#00a4ef"/>'
			. '<rect x="11" y="11" width="10" height="10" fill="#ffb900"/>'
			. '</svg>';
	}

	/**
	 * Surface any error carried over from a failed callback.
	 *
	 * @param string $message
	 * @return string
	 */
	public function render_login_message( $message ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id = isset( $_GET['entra_sso_error'] ) ? sanitize_key( wp_unslash( $_GET['entra_sso_error'] ) ) : '';
		if ( ! $id ) {
			return $message;
		}

		$text = get_transient( 'entra_sso_error_' . $id );
		delete_transient( 'entra_sso_error_' . $id );

		if ( ! $text ) {
			return $message;
		}

		return $message . sprintf(
			'<div id="login_error" class="notice notice-error"><strong>Single sign-on failed.</strong><br>%s</div>',
			esc_html( $text )
		);
	}

	/**
	 * Abort the flow with a message shown on the login screen.
	 *
	 * @param string $message
	 */
	private function fail_to_login( $message ) {
		$id = strtolower( wp_generate_password( 12, false, false ) );
		set_transient( 'entra_sso_error_' . $id, $message, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( add_query_arg( 'entra_sso_error', $id, wp_login_url() ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Force SSO, with a break-glass escape hatch
	 * ------------------------------------------------------------------ */

	/**
	 * Accept `?entra_sso_bypass=<key>` on the login screen and remember it
	 * briefly, so a misconfigured tenant can never lock every admin out.
	 */
	public function maybe_capture_bypass() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['entra_sso_bypass'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provided = sanitize_text_field( wp_unslash( $_GET['entra_sso_bypass'] ) );
		$expected = (string) Settings::get( 'bypass_key' );

		if ( '' !== $expected && hash_equals( $expected, $provided ) ) {
			$this->set_cookie( self::BYPASS_COOKIE, $expected, time() + ( 30 * MINUTE_IN_SECONDS ) );
			Logger::log( 'warn', 'Password-login bypass key was used on the login screen.' );
		} else {
			Logger::log( 'error', 'An invalid password-login bypass key was presented.' );
		}
	}

	/**
	 * @return bool
	 */
	private function bypass_active() {
		$expected = (string) Settings::get( 'bypass_key' );
		if ( '' === $expected ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['entra_sso_bypass'] ) && hash_equals( $expected, sanitize_text_field( wp_unslash( $_GET['entra_sso_bypass'] ) ) ) ) {
			return true;
		}

		return isset( $_COOKIE[ self::BYPASS_COOKIE ] )
			&& hash_equals( $expected, sanitize_text_field( wp_unslash( $_COOKIE[ self::BYPASS_COOKIE ] ) ) );
	}

	/**
	 * @param \WP_User|\WP_Error|null $user
	 * @param string                  $username
	 * @param string                  $password
	 * @return \WP_User|\WP_Error|null
	 */
	public function maybe_block_password_login( $user, $username, $password ) {
		if ( ! Settings::is_active() || ! Settings::get( 'force_sso' ) ) {
			return $user;
		}
		if ( empty( $username ) && empty( $password ) ) {
			return $user; // Not a credential submission.
		}
		if ( $this->bypass_active() ) {
			return $user;
		}
		// Accounts explicitly held back from SSO keep their password login.
		if ( is_string( $username ) && in_array( strtolower( $username ), Settings::excluded_logins(), true ) ) {
			return $user;
		}

		return new \WP_Error(
			'entra_sso_password_disabled',
			'<strong>Password sign-in is disabled.</strong> Please use the Microsoft sign-in button above.'
		);
	}

	/* ---------------------------------------------------------------------
	 * Logout
	 * ------------------------------------------------------------------ */

	/**
	 * @param int $user_id
	 */
	public function maybe_logout_from_entra( $user_id = 0 ) {
		if ( ! Settings::is_active() || ! Settings::get( 'logout_from_entra' ) ) {
			return;
		}
		if ( ! $user_id || ! get_user_meta( $user_id, User_Manager::META_OID, true ) ) {
			return; // Not an SSO user; leave the normal logout alone.
		}

		$client = new OIDC_Client();
		$url    = $client->logout_url( home_url( '/' ) );

		if ( is_wp_error( $url ) ) {
			Logger::log( 'warn', 'Could not build the Entra logout URL: ' . $url->get_error_message() );
			return;
		}

		Logger::log( 'info', 'Signing the user out of Entra ID as well as WordPress.', array( 'user_id' => $user_id ) );

		header( 'Location: ' . $url, true, 302 );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Shortcodes
	 * ------------------------------------------------------------------ */

	/**
	 * @param array $atts
	 * @return string
	 */
	public function shortcode_login_button( $atts = array() ) {
		$atts = shortcode_atts( array( 'redirect_to' => '' ), $atts, 'entra_sso_login_button' );

		wp_enqueue_style( 'entra-sso-login' );

		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return sprintf(
				'<p class="entra-sso-status">Signed in as <strong>%s</strong> (%s)</p>%s',
				esc_html( $user->display_name ),
				esc_html( $this->role_names( $user ) ),
				$this->logout_html()
			);
		}

		if ( ! Settings::is_active() ) {
			return '<p class="entra-sso-status">Single sign-on is not configured yet.</p>';
		}

		return '<p class="entra-sso-wrap">' . $this->button_html( $atts['redirect_to'] ) . '</p>';
	}

	/**
	 * Standalone sign-out button. Renders nothing for logged-out visitors, so it
	 * is safe to drop onto any page or template.
	 *
	 * @param array $atts
	 * @return string
	 */
	public function shortcode_logout_button( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'redirect_to' => '',
				'label'       => 'Sign out',
			),
			$atts,
			'entra_sso_logout_button'
		);

		if ( ! is_user_logged_in() ) {
			return '';
		}

		wp_enqueue_style( 'entra-sso-login' );

		return $this->logout_html( $atts['redirect_to'], $atts['label'] );
	}

	/**
	 * @param string $redirect_to Where to land after logging out.
	 * @param string $label
	 * @return string
	 */
	private function logout_html( $redirect_to = '', $label = 'Sign out' ) {
		$destination = $redirect_to ? $redirect_to : home_url( '/' );

		$note = '';
		if ( Settings::is_active() && Settings::get( 'logout_from_entra' ) && get_user_meta( get_current_user_id(), User_Manager::META_OID, true ) ) {
			$note = '<span class="entra-sso-divider">You will also be signed out of your Microsoft account.</span>';
		}

		return sprintf(
			'<p class="entra-sso-wrap"><a class="entra-sso-button entra-sso-button--signout" href="%s">%s</a>%s</p>',
			esc_url( wp_logout_url( $destination ) ),
			esc_html( $label ),
			$note
		);
	}

	/**
	 * Renders what Entra actually said about the current user, and what the
	 * plugin did with it. This is the panel the demo recording points at.
	 *
	 * @return string
	 */
	public function shortcode_userinfo() {
		wp_enqueue_style( 'entra-sso-login' );

		if ( ! is_user_logged_in() ) {
			return '<p class="entra-sso-status">Not signed in.</p>';
		}

		$user   = wp_get_current_user();
		$claims = get_user_meta( $user->ID, User_Manager::META_LAST_CLAIMS, true );
		$reason = get_user_meta( $user->ID, User_Manager::META_ROLE_REASON, true );
		$oid    = get_user_meta( $user->ID, User_Manager::META_OID, true );

		$rows = array(
			'WordPress user'  => $user->user_login,
			'Display name'    => $user->display_name,
			'Email'           => $user->user_email,
			'WordPress role'  => $this->role_names( $user ),
		);

		if ( $oid ) {
			$rows['Entra object ID'] = $oid;
			$rows['Entra tenant']    = (string) get_user_meta( $user->ID, User_Manager::META_TID, true );
			$rows['Signed in as']    = (string) get_user_meta( $user->ID, User_Manager::META_UPN, true );
		}

		if ( is_array( $claims ) && ! empty( $claims['roles'] ) ) {
			$rows['Entra app roles'] = implode( ', ', (array) $claims['roles'] );
		}
		if ( is_array( $claims ) && ! empty( $claims['groups'] ) ) {
			$rows['Entra groups'] = implode( ', ', (array) $claims['groups'] );
		}
		if ( $reason ) {
			$rows['Role decision'] = $reason;
		}

		$html = '<table class="entra-sso-userinfo"><tbody>';
		foreach ( $rows as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			$html .= sprintf(
				'<tr><th scope="row">%s</th><td>%s</td></tr>',
				esc_html( $label ),
				esc_html( (string) $value )
			);
		}
		$html .= '</tbody></table>';

		return $html;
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

	/* ---------------------------------------------------------------------
	 * Cookies
	 * ------------------------------------------------------------------ */

	/**
	 * SameSite=Lax so the cookie survives the top-level GET redirect back from
	 * Entra ID while staying unavailable to cross-site subrequests.
	 *
	 * @param string $name
	 * @param string $value
	 * @param int    $expires
	 */
	private function set_cookie( $name, $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}

		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * @param string $name
	 */
	private function clear_cookie( $name ) {
		unset( $_COOKIE[ $name ] );
		$this->set_cookie( $name, '', time() - 3600 );
	}
}
